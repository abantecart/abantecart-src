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

class ModelExtensionDefaultFlatRateShipping extends Model
{
    const string EXT_TXT_ID = 'default_flat_rate_shipping';

    function getQuote($address)
    {
        //create new instance of language for case when model called from admin-side
        $language = new ALanguage($this->registry, $this->language->getLanguageCode(), 0);
        $language->load($language->language_details['directory']);
        $language->load(self::EXT_TXT_ID . '/' . self::EXT_TXT_ID);
        $status = false;
        $taxClassId = null;
        $cost = 0.0;
        $methodData = [];
        if ($this->config->get(self::EXT_TXT_ID . '_status')) {
            $defaultCost = $this->config->get(self::EXT_TXT_ID . '_default_cost');
            $defaultTaxClassId = (int) $this->config->get(self::EXT_TXT_ID . '_default_tax_class_id');
            $defaultStatus = $this->config->get(self::EXT_TXT_ID . '_default_status');
            //get location_id
            $sql = "SELECT location_id
                    FROM " . $this->db->table('zones_to_locations') . "
                    WHERE country_id = '" . (int) $address['country_id'] . "'
                        AND (zone_id = '" . (int) $address['zone_id'] . "')";
            $result = $this->db->query($sql);
            $customerLocationId = (int) $result->row['location_id'];

            if ($customerLocationId) {
                $cost = $this->config->get(self::EXT_TXT_ID . '_cost_' . $customerLocationId);
                $locationStatus = $this->config->get(self::EXT_TXT_ID . '_status_' . $customerLocationId);
                if (!$locationStatus && !$defaultStatus) {
                    $status = false;
                } elseif ($locationStatus && $cost) {
                    $taxClassId = $this->config->get(self::EXT_TXT_ID . '_tax_class_id_' . $customerLocationId);
                    $status = true;
                } else {
                    $status = $defaultStatus;
                    $cost = $defaultCost;
                    $taxClassId = $defaultTaxClassId;
                }
            } //if cost not set or unknown location - try to use default settings
            else {
                if (empty($defaultCost) || !$defaultStatus) {
                    $status = false;
                } //use default settings for other locations
                else {
                    $status = true;
                    $cost = $defaultCost;
                    $taxClassId = $defaultTaxClassId;
                }
            }
        }

        if (!$status) {
            return $methodData;
        }

        $quoteData = [];
        //Process all products shipped together with not special shipping settings on a product level
        if (count($this->cart->basicShippingProducts()) > 0) {
            $quoteData[self::EXT_TXT_ID] = [
                'id'    => self::EXT_TXT_ID . '.' . self::EXT_TXT_ID,
                'title' => $language->get('text_description'),
                'cost'  => $cost,
            ];
        }

        $specialShipProducts = $this->cart->specialShippingProducts();
        foreach ($specialShipProducts as $product) {
            //check if free or fixed shipping
            if ($product['free_shipping']) {
                $fixedCost = 0;
            } else {
                if ($product['shipping_price'] > 0) {
                    $fixedCost = $product['shipping_price'];
                    //If ship individually count every quantity
                    if ($product['ship_individually']) {
                        $fixedCost = $fixedCost * $product['quantity'];
                    }
                } else {
                    $fixedCost = $cost;
                }
            }
            //merge data and accumulate shipping cost
            if (isset($quoteData[self::EXT_TXT_ID])) {
                $quoteData[self::EXT_TXT_ID]['cost'] = $quoteData[self::EXT_TXT_ID]['cost'] + $fixedCost;
            } else {
                $quoteData[self::EXT_TXT_ID] = [
                    'id'    => self::EXT_TXT_ID . '.' . self::EXT_TXT_ID,
                    'title' => $language->get('text_description'),
                    'cost'  => $fixedCost,
                ];
            }
        }

        if ($quoteData) {
            $cost = $quoteData[self::EXT_TXT_ID]['cost'] ?: 0.0;
            $quoteData[self::EXT_TXT_ID]['cost'] = $cost;
            $quoteData[self::EXT_TXT_ID]['tax_class_id'] = $taxClassId;
            $quoteData[self::EXT_TXT_ID]['text'] = $cost ? $this->currency->format($cost) : $language->get('text_free');
            $methodData = [
                'id'         => self::EXT_TXT_ID,
                'title'      => $language->get('text_title'),
                'quote'      => $quoteData,
                'sort_order' => $this->config->get(self::EXT_TXT_ID . '_sort_order'),
                'error'      => false,
            ];
        }

        return $methodData;
    }
}
