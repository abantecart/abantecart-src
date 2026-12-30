<?php

/*
 *   $Id$
 *
 *   AbanteCart, Ideal OpenSource Ecommerce Solution
 *   http://www.AbanteCart.com
 *
 *   Copyright © 2011-2026 Belavier Commerce LLC
 *
 *   This source file is subject to Open Software License (OSL 3.0)
 *   License details are bundled with this package in the file LICENSE.txt.
 *   It is also available at this URL:
 *   <http://www.opensource.org/licenses/OSL-3.0>
 *
 *  UPGRADE NOTE:
 *    Do not edit or add to this file if you wish to upgrade AbanteCart to newer
 *    versions in the future. If you wish to customize AbanteCart for your
 *    needs, please refer to http://www.AbanteCart.com for more information.
 */
if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

/**
 * @property AWeight $weight
 */
class ModelExtensionFedex extends Model
{
    /**
     * FedEx serviceType => [quote key, title, settings checkbox suffix]
     */
    const array SERVICES = [
        'FIRST_OVERNIGHT'      => ['FEDEX_FIRST_OVERNIGHT', 'Fedex First Overnight', '01'],
        'PRIORITY_OVERNIGHT'   => ['FEDEX_PRIORITY_OVERNIGHT', 'Fedex Priority Overnight', '02'],
        'STANDARD_OVERNIGHT'   => ['FEDEX_STANDARD_OVERNIGHT', 'Fedex Standard Overnight', '03'],
        'FEDEX_2_DAY'          => ['FEDEX_2_DAY', 'Fedex 2 Day', '04'],
        'FEDEX_EXPRESS_SAVER'  => ['FEDEX_EXPRESS_SAVER', 'Fedex Express Saver', '05'],
        'FEDEX_GROUND'         => ['FEDEX_GROUND', 'Fedex Ground', '06'],
        'GROUND_HOME_DELIVERY' => ['FEDEX_GROUND_HOME_DELIVERY', 'Fedex Home Delivery', '06'],
    ];

    public function getQuote($address)
    {
        $language = new ALanguage($this->registry, $this->language->getLanguageCode(), 0);
        $language->load($language->language_details['directory']);
        $language->load('fedex/fedex');

        if (!$this->config->get('fedex_status')) {
            return [];
        }
        if ($this->config->get('fedex_location_id')) {
            $query = $this->db->query(
                "SELECT * 
                FROM " . $this->db->table('zones_to_locations')
                . " WHERE location_id = '" . (int) $this->config->get('fedex_location_id')
                . "' AND country_id = '" . (int) $address['country_id']
                . "' AND (zone_id = '" . (int) $address['zone_id'] . "' OR zone_id = '0')"
            );
            if (!$query->num_rows) {
                return [];
            }
        }
        if (empty($address['postcode'])) {
            return [
                'id'         => 'fedex',
                'title'      => $language->get('text_title'),
                'quote'      => null,
                'sort_order' => $this->config->get('fedex_sort_order'),
                'error'      => $language->get('fedex_error_empty_postcode'),
            ];
        }

        $products = $this->cart->basicShippingProducts();
        $special = $this->cart->specialShippingProducts();

        // weights of packages in pounds: all basic products go in one package,
        // every unit of an individually shipped product goes in its own package
        $packages = [];
        $fixed = 0.0;
        if ($products) {
            $packages[] = $this->getWeight($products);
        }
        foreach ($special as $product) {
            if (!empty($product['free_shipping'])) {
                continue;
            }
            if ($product['shipping_price'] > 0) {
                $fixed += (float) $product['shipping_price']
                    * (!empty($product['ship_individually']) ? $product['quantity'] : 1);
            } else {
                $unit = $product;
                $unit['quantity'] = 1;
                $weight = $this->getWeight([$unit]);
                for ($i = 0; $i < (int) $product['quantity']; $i++) {
                    $packages[] = $weight;
                }
            }
        }

        $quotes = [];
        $error = '';
        if ($packages) {
            $quotes = $this->processRequest($address, $packages);
            if (!$quotes) {
                $error = $language->get('fedex_error_no_service');
            }
        } elseif ($special) {
            // everything ships free or for fixed price
            $quotes['fedex'] = [
                'id'           => 'fedex.fedex',
                'title'        => $language->get('text_title'),
                'cost'         => 0.0,
                'tax_class_id' => (int) $this->config->get('fedex_tax_class_id'),
            ];
        }

        $surcharge = (float) $this->config->get('fedex_add_chrg');
        foreach ($quotes as &$quote) {
            $quote['cost'] += $fixed;
            if ($packages) {
                $quote['cost'] += $surcharge;
            }
            $quote['text'] = $quote['cost']
                ? $this->currency->format(
                    $this->tax->calculate(
                        $quote['cost'],
                        $quote['tax_class_id'],
                        $this->config->get('config_tax')
                    )
                )
                : $language->get('text_free');
        }
        unset($quote);

        if (!$quotes && !$error) {
            return [];
        }
        return [
            'id'         => 'fedex',
            'title'      => $language->get('text_title'),
            'quote'      => $quotes,
            'sort_order' => $this->config->get('fedex_sort_order'),
            'error'      => $error,
        ];
    }

    /**
     * @return float weight in pounds
     */
    protected function getWeight(array $products)
    {
        $weight = 0.0;
        foreach ($products as $product) {
            $weight += max(0.1, (float) $this->weight->convert($product['weight'], $product['weight_class'], 'lb'))
                * $product['quantity'];
        }
        return max(0.1, $weight);
    }

    protected function processRequest($address, array $packages)
    {
        $settings = [];
        foreach (
            ['key', 'password', 'account', 'test', 'address', 'city', 'state', 'zip', 'country', 'quote_type']
            as $name
        ) {
            $settings['fedex_' . $name] = $this->config->get('fedex_' . $name);
        }

        try {
            require_once DIR_EXT . 'fedex' . DS . 'core' . DS . 'lib' . DS . 'client.php';
            $client = new FedexRestClient($settings);
            $rates = $client->rates($address, $packages);
        } catch (\Throwable $exception) {
            $this->log->write('Fedex REST error: ' . $exception->getMessage());
            return [];
        }

        $quotes = [];
        $base = $this->config->get('config_currency');
        $taxClassId = (int) $this->config->get('fedex_tax_class_id');
        foreach ($rates as $serviceType => $rate) {
            $service = self::SERVICES[$serviceType] ?? null;
            if (!$service || !$this->config->get('fedex_fedex_us_' . $service[2])) {
                continue;
            }
            $cost = $rate['currency'] == $base
                ? $rate['amount']
                : $this->currency->convert($rate['amount'], $rate['currency'], $base);
            if ($cost === false) {
                continue;
            }
            $quotes[$service[0]] = [
                'id'           => 'fedex.' . $service[0],
                'title'        => $service[1],
                'cost'         => (float) $cost,
                'tax_class_id' => $taxClassId,
            ];
        }
        return $quotes;
    }
}
