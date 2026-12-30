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
if (!defined('DIR_CORE') || !IS_ADMIN) {
    header('Location: static_pages/');
}

class ModelLocalisationCurrency extends Model
{
    /**
     * @param array $data
     *
     * @return int
     * @throws AException
     */
    public function addCurrency(array $data)
    {
        $this->db->query(
            "INSERT INTO " . $this->db->table("currencies") . " 
                (`title`,
                 `code`,
                 `symbol_left`,
                 `symbol_right`,
                 `decimal_place`,
                 `value`,
                 `status`,
                 `date_modified`)
              VALUES ('" . $this->db->escape($data['title']) . "',
                      '" . $this->db->escape($data['code']) . "',
                      '" . $this->db->escape($data['symbol_left']) . "',
                      '" . $this->db->escape($data['symbol_right']) . "',
                      '" . (int) $data['decimal_place'] . "',
                      '" . $this->db->escape($data['value']) . "',
                      '" . (int) $data['status'] . "',
                      NOW())"
        );

        $this->cache->remove('localization');
        return $this->db->getLastId();
    }

    /**
     * @param int $currencyId
     * @param array $data
     *
     * @return bool
     * @throws AException
     */
    public function editCurrency($currencyId, array $data)
    {
        $currencyId = (int) $currencyId;
        if (!$data || !$currencyId) {
            return false;
        }
        // prevent disabling the only enabled currency in cart
        if (isset($data['status']) && !$data['status']) {
            $enabled = [];
            $all = $this->getCurrencies();
            foreach ($all as $c) {
                if ($c['status'] && $c['currency_id'] != $currencyId) {
                    $enabled[] = $c;
                }
            }
            if (!$enabled) {
                return false;
            }
        }

        $priorData = $this->getCurrency($currencyId);

        $fields = ['title', 'code', 'symbol_left', 'symbol_right', 'decimal_place', 'value', 'status'];
        $update = ['date_modified = NOW()'];
        $updateSettings = false;
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[] = $f . " = '" . $this->db->escape($data[$f]) . "'";
                //check default currency in settings
                if ($f == 'code') {
                    $res = $this->db->query(
                        "SELECT DISTINCT `value`
                        FROM " . $this->db->table("settings") . " 
                        WHERE `group` = 'details' AND `key` = 'config_currency'"
                    );
                    $priorDefaultCode = $res->row['value'];
                    if ($priorDefaultCode != $data['code'] && $priorDefaultCode == $priorData['code']) {
                        $updateSettings = true;
                    }
                }
            }
        }
        if (!empty($update)) {
            $this->db->query(
                "UPDATE " . $this->db->table("currencies") . " 
                SET " . implode(',', $update) . "
                WHERE currency_id = '" . (int) $currencyId . "'"
            );
            $this->cache->remove('localization');
            if ($updateSettings) {
                $this->db->query(
                    "UPDATE " . $this->db->table("settings") . " 
                    SET `value` = '" . $this->db->escape($data['code']) . "'
                    WHERE `group` = 'details' AND `key` = 'config_currency'"
                );
                $this->cache->remove('settings');
            }
        }

        return true;
    }

    /**
     * @param int $currencyId
     *
     * @return bool
     * @throws AException
     */
    public function deleteCurrency($currencyId)
    {
        // prevent deleting all currencies
        if ($this->getTotalCurrencies() < 2) {
            return false;
        }
        $this->db->query(
            "DELETE FROM " . $this->db->table("currencies") . " 
             WHERE currency_id = " . (int) $currencyId
        );
        $this->cache->remove('localization');
        return true;
    }

    /**
     * @param int $currencyId
     *
     * @return array
     * @throws AException
     */
    public function getCurrency($currencyId)
    {
        $query = $this->db->query(
            "SELECT DISTINCT *
           FROM " . $this->db->table("currencies") . " 
           WHERE currency_id = " . (int) $currencyId
        );
        return $query->row;
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function getCurrencies($data = [])
    {
        if ($data) {
            $sql = "SELECT * FROM " . $this->db->table("currencies") . " ";

            $sort_data = [
                'title',
                'code',
                'value',
                'status',
                'date_modified',
            ];

            if (isset($data['sort']) && in_array($data['sort'], $sort_data)) {
                $sql .= " ORDER BY " . $data['sort'];
            } else {
                $sql .= " ORDER BY title";
            }

            if (isset($data['order']) && ($data['order'] == 'DESC')) {
                $sql .= " DESC";
            } else {
                $sql .= " ASC";
            }

            if (isset($data['start']) || isset($data['limit'])) {
                if ($data['start'] < 0) {
                    $data['start'] = 0;
                }

                if ($data['limit'] < 1) {
                    $data['limit'] = 20;
                }

                $sql .= " LIMIT " . (int) $data['start'] . "," . (int) $data['limit'];
            }
            $query = $this->db->query($sql);
            return $query->rows;
        } else {
            $output = $this->cache->pull('localization.currency');
            if ($output === false) {
                $query = $this->db->query(
                    "SELECT *
                    FROM " . $this->db->table("currencies") . " 
                    ORDER BY title ASC"
                );
                $output = array_column($query->rows, null, 'code');
                $this->cache->push('localization.currency', $output);
            }

            return $output;
        }
    }

    /**
     * NOTE: Update of currency values works only for default store!
     *
     * @param bool $force update all currencies, not only the ones not updated for more than a day
     * @param string $baseCurrencyCode base currency to ask rates for; base currency from settings if empty
     *
     * @throws AException
     */
    public function updateCurrencies(bool $force = false, string $baseCurrencyCode = '')
    {
        /** @var ModelSettingSetting $mdl */
        $mdl = $this->load->model('setting/setting');
        $settings = $mdl->getSetting('details', 0);
        // base currency can be given explicitly when it is switched but not saved in settings yet
        $baseCurrencyCode = mb_strtoupper(trim($baseCurrencyCode)) ? : $settings['config_currency'];

        $apiKey = isset($settings['alphavantage_api_key']) && $settings['alphavantage_api_key']
            ? $settings['alphavantage_api_key']
            : 'P6WGY9G9LB22GMBJ';

        $sql = "SELECT *
                FROM " . $this->db->table("currencies") . " 
                WHERE code != '" . $this->db->escape($baseCurrencyCode) . "'";
        if (!$force) {
            $sql .= " AND date_modified < '" . date("Y-m-d H:i:s", strtotime('-1 day')) . "'";
        }
        $query = $this->db->query($sql);

        $ecbRates = null;
        foreach ($query->rows as $result) {
            $json = $this->fetchAlphaVantageRate($baseCurrencyCode, $result['code'], $apiKey);

            if (isset($json["Realtime Currency Exchange Rate"]["5. Exchange Rate"])) {
                $value = (float) $json["Realtime Currency Exchange Rate"]["5. Exchange Rate"];
            } else {
                // Alpha Vantage gives a notice instead of a rate when the key is over its limit
                $notice = $json['Information'] ?? $json['Note'] ?? $json['Error Message'] ?? '';
                if ($notice) {
                    $error = new AError('Currency Auto Updater Info: ' . $notice);
                    $error->toLog();
                }
                // fallback: ECB reference rates, loaded once per run
                if ($ecbRates === null) {
                    $ecbRates = $this->getEcbRates($baseCurrencyCode);
                }
                $value = (float) ($ecbRates[$result['code']] ?? 0);
            }

            if ($value <= 0) {
                $msg = 'Currency Auto Updater Warning: Currency rate code ' . $result['code'] . ' not updated.';
                $error = new AError($msg);
                $error->toLog()->toMessages();
                continue;
            }

            $this->db->query(
                "UPDATE " . $this->db->table("currencies") . "
                SET value = '" . $value . "',
                    date_modified = NOW()
                WHERE code = '" . $this->db->escape($result['code']) . "'"
            );
            usleep(300);
        }

        $sql = "UPDATE " . $this->db->table("currencies") . " 
              SET value = '1.00000',
                  date_modified = NOW()
              WHERE code = '" . $this->db->escape($baseCurrencyCode) . "'";
        $this->db->query($sql);
        $this->cache->remove('localization');
    }

    /**
     * @param string $baseCurrencyCode
     * @param string $currencyCode
     * @param string $apiKey
     *
     * @return array|false|string decoded response of Alpha Vantage
     * @throws AException
     */
    protected function fetchAlphaVantageRate($baseCurrencyCode, $currencyCode, $apiKey)
    {
        $url = 'https://www.alphavantage.co/query?function=CURRENCY_EXCHANGE_RATE'
            . '&from_currency=' . urlencode($baseCurrencyCode)
            . '&to_currency=' . urlencode($currencyCode)
            . '&apikey=' . urlencode($apiKey);
        $connect = new AConnect(true);
        return $connect->getData($url);
    }

    /**
     * Daily reference rates of the European Central Bank, recalculated to the given base currency.
     * Covers about 30 currencies.
     *
     * @param string $baseCurrencyCode
     *
     * @return array [currency code => rate against base currency]; empty array on failure
     */
    protected function getEcbRates($baseCurrencyCode)
    {
        try {
            return $this->parseEcbRates((string) $this->fetchEcbXml(), $baseCurrencyCode);
        } catch (Exception|Error $e) {
            $this->log->write('Currency Auto Updater: ECB rates load failed. ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return string|false raw xml of ECB daily reference rates
     * @throws AException
     */
    protected function fetchEcbXml()
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'ecb');
        if (!$tmpFile) {
            return false;
        }
        try {
            // save to file to get the raw xml, not the array AConnect builds from xml responses
            $connect = new AConnect(true);
            if (!$connect->getData(
                'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml',
                null,
                false,
                $tmpFile
            )) {
                return false;
            }
            return file_get_contents($tmpFile);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * @param string $xmlString ECB eurofxref xml, rates are given per 1 EUR
     * @param string $baseCurrencyCode
     *
     * @return array [currency code => rate against base currency]; empty array if xml is invalid
     *               or has no rate for base currency
     */
    public function parseEcbRates($xmlString, $baseCurrencyCode)
    {
        if (!$xmlString) {
            return [];
        }
        $prevErrorMode = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrorMode);
        if (!$xml) {
            return [];
        }

        $eurRates = ['EUR' => 1.0];
        $xml->registerXPathNamespace('ecb', 'http://www.ecb.int/vocabulary/2002-08-01/eurofxref');
        foreach ((array) $xml->xpath('//ecb:Cube[@currency][@rate]') as $node) {
            $rate = (float) $node['rate'];
            if ($rate > 0) {
                $eurRates[strtoupper((string) $node['currency'])] = $rate;
            }
        }

        $baseRate = $eurRates[strtoupper((string) $baseCurrencyCode)] ?? 0;
        if (count($eurRates) < 2 || $baseRate <= 0) {
            return [];
        }

        $output = [];
        foreach ($eurRates as $code => $rate) {
            $output[$code] = $rate / $baseRate;
        }
        return $output;
    }

    /**
     * @param string $newBaseCurrencyCode
     *
     * @return bool
     * @throws AException
     */
    public function switchConfigCurrency(string $newBaseCurrencyCode)
    {
        $newBaseCurrencyCode = mb_strtoupper(trim($newBaseCurrencyCode));
        $allCurrencies = $this->getCurrencies();
        $newCurrencyData = $allCurrencies[$newBaseCurrencyCode];
        if (!$newBaseCurrencyCode || !$newCurrencyData) {
            return false;
        }
        $scale = 1 / $newCurrencyData['value'];
        foreach ($allCurrencies as $code => $currency) {
            if ($code == $newBaseCurrencyCode) {
                $newValue = 1.00000;
            } else {
                $newValue = $currency['value'] * $scale;
            }
            $this->editCurrency(
                (int) $currency['currency_id'],
                ['value' => $newValue]
            );
        }
        // settings are not saved yet, so give the new base currency explicitly
        if ($this->config->get('config_currency_auto')) {
            $this->updateCurrencies(true, $newBaseCurrencyCode);
        }
        return true;
    }

    /**
     * @return int
     * @throws AException
     */
    public function getTotalCurrencies()
    {
        $query = $this->db->query(
            "SELECT COUNT(*) AS total 
             FROM " . $this->db->table("currencies") . ";"
        );
        return (int) $query->row['total'];
    }
}
