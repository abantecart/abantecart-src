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

use Saloon\Http\Auth\AccessTokenAuthenticator;
use ShipStream\FedEx\Auth\TokenSerializer;
use ShipStream\FedEx\Contracts\TokenCache;

/**
 * Keeps FedEx OAuth tokens between storefront requests,
 * so a token is not requested from FedEx on every page load.
 */
class FedexFileTokenCache implements TokenCache
{
    /** @var array<string, AccessTokenAuthenticator> */
    private static array $memory = [];

    private static function file(string $key): ?string
    {
        if (!defined('DIR_CACHE')) {
            return null;
        }
        $dir = DIR_CACHE.'fedex'.DIRECTORY_SEPARATOR;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        return $dir.hash('sha256', $key).'.token';
    }

    public static function get(string $key): AccessTokenAuthenticator|false
    {
        $auth = self::$memory[$key] ?? null;
        if (!$auth) {
            $file = self::file($key);
            if ($file && is_file($file)) {
                $auth = TokenSerializer::unserialize((string)@file_get_contents($file));
            }
        }
        // treat tokens that expire within a minute as already expired
        if (!$auth || $auth->hasExpired()
            || ($auth->getExpiresAt() && $auth->getExpiresAt()->getTimestamp() < time() + 60)
        ) {
            unset(self::$memory[$key]);
            return false;
        }
        return self::$memory[$key] = $auth;
    }

    public static function set(string $key, AccessTokenAuthenticator $authenticator): void
    {
        self::$memory[$key] = $authenticator;
        $file = self::file($key);
        if ($file) {
            $tmp = $file.'.'.bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, TokenSerializer::serialize($authenticator), LOCK_EX) !== false) {
                @chmod($tmp, 0600);
                @rename($tmp, $file);
            }
        }
    }
}

class FedexRestClient
{
    /** FedEx accepts a limited number of package line items per rate request */
    const MAX_PACKAGES_PER_REQUEST = 99;

    /** rate types in order of preference */
    const RATE_TYPES = ['ACCOUNT', 'LIST'];

    private $settings;

    public function __construct($settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param array $address standard AbanteCart address (postcode and iso_code_2 are required)
     * @param float[] $packages weights of packages in pounds
     *
     * @return array<string, array{amount: float, currency: string}> serviceType => total charge
     * @throws Exception
     */
    public function rates($address, array $packages)
    {
        foreach (['fedex_key', 'fedex_password', 'fedex_account', 'fedex_zip', 'fedex_country'] as $key) {
            if (empty($this->settings[$key])) {
                throw new Exception('FedEx: missing setting '.$key);
            }
        }
        foreach (['postcode', 'iso_code_2'] as $key) {
            if (empty($address[$key])) {
                throw new Exception('FedEx: missing destination field '.$key);
            }
        }
        if (!$packages) {
            throw new Exception('FedEx: no packages to rate');
        }
        foreach ($packages as $weight) {
            if (!is_numeric($weight) || !is_finite((float)$weight) || (float)$weight <= 0) {
                throw new Exception('FedEx: package weight must be a positive number in pounds');
            }
        }

        $shipper = $this->buildAddress(
            [
                'address_1'  => $this->settings['fedex_address'] ?? '',
                'city'       => $this->settings['fedex_city'] ?? '',
                'zone_code'  => $this->settings['fedex_state'] ?? '',
                'postcode'   => $this->settings['fedex_zip'],
                'iso_code_2' => $this->settings['fedex_country'],
            ]
        );
        $recipient = $this->buildAddress($address);
        $recipient['residential'] = ($this->settings['fedex_quote_type'] ?? '') === 'residential';

        $totals = null;
        foreach (array_chunk(array_values($packages), self::MAX_PACKAGES_PER_REQUEST) as $chunk) {
            $payload = [
                'accountNumber'     => ['value' => (string)$this->settings['fedex_account']],
                'requestedShipment' => [
                    'shipper'                   => ['address' => $shipper],
                    'recipient'                 => ['address' => $recipient],
                    'pickupType'                => 'USE_SCHEDULED_PICKUP',
                    'packagingType'             => 'YOUR_PACKAGING',
                    'rateRequestType'           => self::RATE_TYPES,
                    'totalPackageCount'         => count($chunk),
                    'requestedPackageLineItems' => array_map(
                        function ($weight) {
                            return ['weight' => ['units' => 'LB', 'value' => round((float)$weight, 2)]];
                        },
                        $chunk
                    ),
                ],
            ];
            $result = $this->request($payload);
            if (!isset($result['output']['rateReplyDetails']) || !is_array($result['output']['rateReplyDetails'])) {
                throw new Exception('FedEx: rate response does not contain rateReplyDetails');
            }
            $rates = $this->parseRates($result['output']['rateReplyDetails']);

            if ($totals === null) {
                $totals = $rates;
                continue;
            }
            // keep only services available for every chunk
            foreach ($totals as $service => &$total) {
                if (!isset($rates[$service]) || $rates[$service]['currency'] !== $total['currency']) {
                    unset($totals[$service]);
                } else {
                    $total['amount'] += $rates[$service]['amount'];
                }
            }
            unset($total);
        }
        return (array)$totals;
    }

    protected function buildAddress(array $address)
    {
        $country = strtoupper(trim((string)$address['iso_code_2']));
        $output = [
            'postalCode'  => trim((string)$address['postcode']),
            'countryCode' => $country,
        ];
        $streets = array_values(
            array_filter(
                [trim((string)($address['address_1'] ?? '')), trim((string)($address['address_2'] ?? ''))],
                'strlen'
            )
        );
        if ($streets) {
            $output['streetLines'] = $streets;
        }
        if (!empty($address['city'])) {
            $output['city'] = trim((string)$address['city']);
        }
        // state code is meaningful (and limited to 2 chars) only for US and Canada
        $state = strtoupper(trim((string)($address['zone_code'] ?? '')));
        if ($state !== '' && strlen($state) <= 2 && in_array($country, ['US', 'CA', 'PR'])) {
            $output['stateOrProvinceCode'] = $state;
        }
        return $output;
    }

    /**
     * @return array<string, array{amount: float, currency: string}>
     */
    protected function parseRates(array $details)
    {
        $output = [];
        foreach ($details as $detail) {
            $service = $detail['serviceType'] ?? '';
            if (!$service || empty($detail['ratedShipmentDetails']) || !is_array($detail['ratedShipmentDetails'])) {
                continue;
            }
            $byType = [];
            foreach ($detail['ratedShipmentDetails'] as $rated) {
                $amount = $rated['totalNetCharge'] ?? null;
                $currency = $rated['currency'] ?? ($rated['shipmentRateDetail']['currency'] ?? null);
                if (is_array($amount)) {
                    $currency = $amount['currency'] ?? $currency;
                    $amount = $amount['amount'] ?? null;
                }
                if (!is_numeric($amount) || (float)$amount < 0 || !$currency) {
                    continue;
                }
                $type = strtoupper((string)($rated['rateType'] ?? ''));
                if (!isset($byType[$type])) {
                    $byType[$type] = ['amount' => (float)$amount, 'currency' => (string)$currency];
                }
            }
            if (!$byType) {
                continue;
            }
            $selected = null;
            foreach (self::RATE_TYPES as $type) {
                if (isset($byType[$type])) {
                    $selected = $byType[$type];
                    break;
                }
            }
            $output[$service] = $selected ?: reset($byType);
        }
        return $output;
    }

    protected function request($payload)
    {
        $endpoint = !empty($this->settings['fedex_test'])
            ? \ShipStream\FedEx\Enums\Endpoint::SANDBOX
            : \ShipStream\FedEx\Enums\Endpoint::PROD;
        try {
            $connector = new \ShipStream\FedEx\FedEx(
                (string)$this->settings['fedex_key'],
                (string)$this->settings['fedex_password'],
                $endpoint,
                tokenCache: new FedexFileTokenCache()
            );
            $connector->config()->add('timeout', 30);
            $connector->config()->add('connect_timeout', 10);
            $connector->config()->add('verify', true);
            $dto = \ShipStream\FedEx\Api\RatesAndTransitTimesV1\Dto\FullSchemaQuoteRate::deserialize($payload);
            $response = $connector->send(
                new \ShipStream\FedEx\Api\RatesAndTransitTimesV1\Requests\RateAndTransitTimes($dto)
            );
            $data = $response->json();
        } catch (\Saloon\Exceptions\Request\RequestException $e) {
            $response = $e->getResponse();
            throw new Exception(
                'FedEx: API request failed (HTTP '.$response->status().')'
                .$this->formatErrors($this->decode($response->body()))
            );
        } catch (\Throwable $e) {
            throw new Exception('FedEx: SDK request failed ('.get_class($e).': '.$e->getMessage().')');
        }

        if (!is_array($data)) {
            throw new Exception('FedEx: invalid response');
        }
        if (!empty($data['errors'])) {
            throw new Exception('FedEx: error response'.$this->formatErrors($data));
        }
        return $data;
    }

    protected function decode($body)
    {
        $data = json_decode((string)$body, true);
        return is_array($data) ? $data : [];
    }

    protected function formatErrors(array $data)
    {
        $messages = [];
        foreach ((array)($data['errors'] ?? []) as $error) {
            if (!is_array($error)) {
                continue;
            }
            $messages[] = trim(($error['code'] ?? '').': '.($error['message'] ?? ''), ': ');
        }
        return $messages ? ' '.implode('; ', $messages) : '';
    }
}
