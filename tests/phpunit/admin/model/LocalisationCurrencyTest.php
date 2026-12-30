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

namespace model;

use ADB;
use ALoader;
use ModelLocalisationCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use phpunit\AbanteCartTestBootstrap;
use Registry;

/**
 * Admin model of currencies: auto update of currency rates.
 * Alpha Vantage is asked first; when it gives no rate, ECB reference rates are used.
 * Network calls are replaced by stubs, no request leaves the test.
 *
 * @property ADB $db
 * @property ALoader $load
 */
class LocalisationCurrencyTest extends AbanteCartTestBootstrap
{
    /** ISO 4217 code reserved for testing, ECB never has it */
    private const TEST_CODE = 'XTS';

    /** rates per 1 EUR, same format as https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml */
    private const ECB_XML = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
    <gesmes:subject>Reference rates</gesmes:subject>
    <gesmes:Sender>
        <gesmes:name>European Central Bank</gesmes:name>
    </gesmes:Sender>
    <Cube>
        <Cube time="2026-12-21">
            <Cube currency="USD" rate="1.25"/>
            <Cube currency="JPY" rate="160.00"/>
            <Cube currency="GBP" rate="0.80"/>
        </Cube>
    </Cube>
</gesmes:Envelope>
XML;

    private $baseCurrency;
    private $origCurrencies = [];
    private $origCurrencyAuto;

    protected function setUp(): void
    {
        // constants can be defined only once per process
        if (!defined('ABC_TEST_ROOT_PATH')) {
            parent::bootstrap();
        } else {
            $this->registry = Registry::getInstance();
        }
        // defines the model class
        $this->load->model('localisation/currency');
        $this->load->model('setting/setting');
        $this->baseCurrency = $this->model_setting_setting->getSetting('details', 0)['config_currency'];

        $this->origCurrencyAuto = $this->config->get('config_currency_auto');

        $this->deleteTestData();
        $result = $this->db->query("SELECT * FROM " . $this->db->table('currencies'));
        foreach ($result->rows as $row) {
            $this->origCurrencies[$row['code']] = $row;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->origCurrencies as $code => $row) {
            $this->db->query(
                "UPDATE " . $this->db->table('currencies') . "
                SET value = '" . $this->db->escape($row['value']) . "',
                    date_modified = '" . $this->db->escape($row['date_modified']) . "'
                WHERE code = '" . $this->db->escape($code) . "'"
            );
        }
        $this->deleteTestData();
        $this->cache->remove('localization');
        $this->config->set('config_currency_auto', $this->origCurrencyAuto);
    }

    private function deleteTestData(): void
    {
        $this->db->query(
            "DELETE FROM " . $this->db->table('currencies') . "
            WHERE code = '" . self::TEST_CODE . "'"
        );
        $this->db->query(
            "DELETE FROM " . $this->db->table('messages') . "
            WHERE message LIKE 'Currency Auto Updater Warning: Currency rate code " . self::TEST_CODE . " %'"
        );
    }

    /**
     * Model with network calls replaced by given responses.
     *
     * @param array $alphaVantage [currency code => decoded response]; code not listed gets false (no answer)
     * @param string|false $ecbXml
     */
    private function stubModel(array $alphaVantage, $ecbXml)
    {
        return new class($this->registry, $alphaVantage, $ecbXml) extends ModelLocalisationCurrency {
            public $alphaVantage;
            public $ecbXml;
            public $alphaVantageCalls = [];
            /** @var array of [base currency, api key] for each call */
            public $alphaVantageArgs = [];
            public $ecbCalls = 0;

            public function __construct($registry, $alphaVantage, $ecbXml)
            {
                parent::__construct($registry);
                $this->alphaVantage = $alphaVantage;
                $this->ecbXml = $ecbXml;
            }

            protected function fetchAlphaVantageRate($baseCurrencyCode, $currencyCode, $apiKey)
            {
                $this->alphaVantageCalls[] = $currencyCode;
                $this->alphaVantageArgs[] = [$baseCurrencyCode, $apiKey];
                return $this->alphaVantage[$currencyCode] ?? false;
            }

            protected function fetchEcbXml()
            {
                $this->ecbCalls++;
                return $this->ecbXml;
            }
        };
    }

    private static function alphaVantageRate(float $rate): array
    {
        return ['Realtime Currency Exchange Rate' => ['5. Exchange Rate' => (string)$rate]];
    }

    private static function alphaVantageLimit(): array
    {
        return ['Information' => 'We have detected your API key as P6WGY9G9LB22GMBJ and our standard API rate limit is 25 requests per day.'];
    }

    /**
     * Sets the currencies to be updated (only the ones not modified for more than a day are taken)
     * and adds the test currency that no source knows.
     * date_modified is always set explicitly: the column has "ON UPDATE CURRENT_TIMESTAMP".
     *
     * @param array $values [currency code => value]
     */
    private function prepareCurrencies(array $values): void
    {
        $longAgo = date('Y-m-d H:i:s', strtotime('-1 year'));
        // all others are fresh and must be skipped
        $this->db->query(
            "UPDATE " . $this->db->table('currencies') . "
            SET date_modified = NOW()"
        );
        foreach ($values as $code => $value) {
            $this->db->query(
                "UPDATE " . $this->db->table('currencies') . "
                SET value = '" . (float)$value . "', date_modified = '" . $longAgo . "'
                WHERE code = '" . $this->db->escape($code) . "'"
            );
        }
        $this->db->query(
            "INSERT INTO " . $this->db->table('currencies') . "
            (title, code, symbol_left, symbol_right, decimal_place, value, status, date_modified)
            VALUES ('PHPUnit test currency', '" . self::TEST_CODE . "', '', '', '2', '0.5', 0, '" . $longAgo . "')"
        );
    }

    private function currencyValue(string $code): float
    {
        $result = $this->db->query(
            "SELECT value FROM " . $this->db->table('currencies') . "
            WHERE code = '" . $this->db->escape($code) . "'"
        );
        return (float)$result->row['value'];
    }

    /**
     * the other existing currency besides the base one and EUR
     */
    private function otherCurrency(string $exclude = ''): string
    {
        foreach (array_keys($this->origCurrencies) as $code) {
            if (!in_array($code, [$this->baseCurrency, 'EUR', $exclude, self::TEST_CODE])) {
                return $code;
            }
        }
        $this->markTestSkipped('Test needs one more currency besides the base currency and EUR.');
    }

    public function testParseEcbRatesForEuroBase()
    {
        $rates = $this->stubModel([], false)->parseEcbRates(self::ECB_XML, 'EUR');

        $this->assertEqualsWithDelta(
            ['EUR' => 1.0, 'USD' => 1.25, 'JPY' => 160.0, 'GBP' => 0.8],
            $rates,
            0.000001
        );
    }

    public function testParseEcbRatesRecalculatesToOtherBase()
    {
        $rates = $this->stubModel([], false)->parseEcbRates(self::ECB_XML, 'usd');

        $this->assertEqualsWithDelta(1.0, $rates['USD'], 0.000001);
        $this->assertEqualsWithDelta(0.8, $rates['EUR'], 0.000001);
        $this->assertEqualsWithDelta(128.0, $rates['JPY'], 0.000001);
        $this->assertEqualsWithDelta(0.64, $rates['GBP'], 0.000001);
    }

    public function testParseEcbRatesIgnoresZeroAndBrokenRates()
    {
        $xml = str_replace(
            ['rate="160.00"', 'rate="0.80"'],
            ['rate="0"', 'rate="abc"'],
            self::ECB_XML
        );
        $rates = $this->stubModel([], false)->parseEcbRates($xml, 'EUR');

        $this->assertSame(['EUR', 'USD'], array_keys($rates));
    }

    public static function unusableEcbAnswers(): array
    {
        return [
            'base currency not in ECB list' => [self::ECB_XML, 'XTS'],
            'empty answer'                  => ['', 'USD'],
            'not xml'                       => ['<html><body>Service unavailable', 'USD'],
            'xml without rates'             => ['<?xml version="1.0"?><root/>', 'EUR'],
        ];
    }

    #[DataProvider('unusableEcbAnswers')]
    public function testParseEcbRatesReturnsEmptyArrayOnUnusableAnswer($xml, $base)
    {
        $this->assertSame([], $this->stubModel([], false)->parseEcbRates($xml, $base));
    }

    public function testAlphaVantageRateIsUsedWithoutAskingEcb()
    {
        $other = $this->otherCurrency();
        $this->prepareCurrencies(['EUR' => 0.1, $other => 0.1]);
        $model = $this->stubModel(
            [
                'EUR'           => self::alphaVantageRate(0.91),
                $other          => self::alphaVantageRate(0.77),
                self::TEST_CODE => self::alphaVantageRate(0.66),
            ],
            self::ECB_XML
        );

        $model->updateCurrencies();

        $this->assertEqualsWithDelta(0.91, $this->currencyValue('EUR'), 0.000001);
        $this->assertEqualsWithDelta(0.77, $this->currencyValue($other), 0.000001);
        $this->assertEqualsWithDelta(0.66, $this->currencyValue(self::TEST_CODE), 0.000001);
        $this->assertSame(0, $model->ecbCalls);
        $this->assertEqualsWithDelta(1.0, $this->currencyValue($this->baseCurrency), 0.000001);
    }

    public function testEcbRateIsUsedWhenAlphaVantageHasNoRate()
    {
        if (!in_array($this->baseCurrency, ['USD', 'EUR', 'GBP', 'JPY'])) {
            $this->markTestSkipped('Test xml has no rate for base currency ' . $this->baseCurrency);
        }
        $other = $this->otherCurrency();
        $this->prepareCurrencies(['EUR' => 0.1, $other => 0.1]);
        // EUR: over the limit, other currency: no answer at all, test currency: unknown everywhere
        $model = $this->stubModel(['EUR' => self::alphaVantageLimit()], self::ECB_XML);

        $model->updateCurrencies();

        $expected = $model->parseEcbRates(self::ECB_XML, $this->baseCurrency);
        $this->assertEqualsWithDelta($expected['EUR'], $this->currencyValue('EUR'), 0.000001);
        if (isset($expected[$other])) {
            $this->assertEqualsWithDelta($expected[$other], $this->currencyValue($other), 0.000001);
        }
        // test currency is left as it was
        $this->assertEqualsWithDelta(0.5, $this->currencyValue(self::TEST_CODE), 0.000001);
        // ECB is asked only once per run
        $this->assertSame(1, $model->ecbCalls);
    }

    public function testCurrenciesAreKeptWhenNoSourceHasRate()
    {
        $other = $this->otherCurrency();
        $this->prepareCurrencies(['EUR' => 0.1, $other => 0.2]);
        $model = $this->stubModel(['EUR' => self::alphaVantageLimit()], false);

        $model->updateCurrencies();

        $this->assertEqualsWithDelta(0.1, $this->currencyValue('EUR'), 0.000001);
        $this->assertEqualsWithDelta(0.2, $this->currencyValue($other), 0.000001);
        $this->assertEqualsWithDelta(0.5, $this->currencyValue(self::TEST_CODE), 0.000001);
        $this->assertSame(1, $model->ecbCalls);
    }

    public function testCurrenciesModifiedInLastDayAreSkipped()
    {
        $other = $this->otherCurrency();
        // EUR and test currency are outdated, other currency was modified just now
        $this->prepareCurrencies(['EUR' => 0.1]);
        $this->db->query(
            "UPDATE " . $this->db->table('currencies') . "
            SET value = '0.3', date_modified = NOW()
            WHERE code = '" . $this->db->escape($other) . "'"
        );
        $model = $this->stubModel(
            [
                'EUR'           => self::alphaVantageRate(0.91),
                $other          => self::alphaVantageRate(0.77),
                self::TEST_CODE => self::alphaVantageRate(0.66),
            ],
            false
        );

        $model->updateCurrencies();

        $this->assertSame(['EUR', self::TEST_CODE], $this->sorted($model->alphaVantageCalls));
        $this->assertEqualsWithDelta(0.91, $this->currencyValue('EUR'), 0.000001);
        $this->assertEqualsWithDelta(0.3, $this->currencyValue($other), 0.000001);
    }

    public function testSecondRunWithinDayDoesNotAskAgain()
    {
        $other = $this->otherCurrency();
        $this->prepareCurrencies(['EUR' => 0.1, $other => 0.1]);
        $model = $this->stubModel(
            [
                'EUR'           => self::alphaVantageRate(0.91),
                $other          => self::alphaVantageRate(0.77),
                self::TEST_CODE => self::alphaVantageRate(0.66),
            ],
            false
        );

        $model->updateCurrencies();
        $this->assertCount(3, $model->alphaVantageCalls);

        $model->alphaVantageCalls = [];
        $model->updateCurrencies();
        $this->assertSame([], $model->alphaVantageCalls);
    }

    /**
     * Settings keep the old base currency while switchConfigCurrency() runs:
     * controllers save them after it. Rates must be asked for the new base currency anyway.
     */
    public function testSwitchConfigCurrencyAsksRatesForNewBase()
    {
        $newBase = $this->newBaseCurrency();
        $other = $this->otherCurrency($newBase);
        $this->config->set('config_currency_auto', 1);
        $this->prepareCurrencies([$newBase => 0.8, $other => 0.6]);
        $model = $this->stubModel(
            [
                $this->baseCurrency => self::alphaVantageRate(1.11),
                $other              => self::alphaVantageRate(0.77),
                self::TEST_CODE     => self::alphaVantageRate(0.66),
            ],
            false
        );

        $this->assertTrue($model->switchConfigCurrency(strtolower($newBase)));

        $this->assertSame(
            $this->sorted([$this->baseCurrency, $other, self::TEST_CODE]),
            $this->sorted($model->alphaVantageCalls)
        );
        $this->assertSame([$newBase], array_unique(array_column($model->alphaVantageArgs, 0)));
        $this->assertSame([$this->expectedApiKey()], array_unique(array_column($model->alphaVantageArgs, 1)));
        $this->assertEqualsWithDelta(1.0, $this->currencyValue($newBase), 0.000001);
        $this->assertEqualsWithDelta(1.11, $this->currencyValue($this->baseCurrency), 0.000001);
        $this->assertEqualsWithDelta(0.77, $this->currencyValue($other), 0.000001);
        $this->assertEqualsWithDelta(0.66, $this->currencyValue(self::TEST_CODE), 0.000001);
    }

    public function testSwitchConfigCurrencyWithoutAutoUpdateOnlyRecalculates()
    {
        $newBase = $this->newBaseCurrency();
        $other = $this->otherCurrency($newBase);
        $this->config->set('config_currency_auto', 0);
        $this->prepareCurrencies([$newBase => 0.8, $other => 0.6]);
        $model = $this->stubModel([], self::ECB_XML);

        $this->assertTrue($model->switchConfigCurrency($newBase));

        $this->assertSame([], $model->alphaVantageCalls);
        $this->assertSame(0, $model->ecbCalls);
        $this->assertEqualsWithDelta(1.0, $this->currencyValue($newBase), 0.000001);
        $this->assertEqualsWithDelta(1.25, $this->currencyValue($this->baseCurrency), 0.000001);
        $this->assertEqualsWithDelta(0.75, $this->currencyValue($other), 0.000001);
    }

    public function testUpdateCurrenciesWithExplicitBaseUsesStoreApiKey()
    {
        $newBase = $this->newBaseCurrency();
        $this->prepareCurrencies([$newBase => 0.8]);
        $model = $this->stubModel([], false);

        $model->updateCurrencies(true, $newBase);

        $this->assertNotEmpty($model->alphaVantageArgs);
        $this->assertNotContains($newBase, $model->alphaVantageCalls);
        $this->assertSame([[$newBase, $this->expectedApiKey()]], array_values(array_unique($model->alphaVantageArgs, SORT_REGULAR)));
    }

    private function expectedApiKey(): string
    {
        $key = $this->model_setting_setting->getSetting('details', 0)['alphavantage_api_key'] ?? '';
        return $key ?: 'P6WGY9G9LB22GMBJ';
    }

    /**
     * currency to switch the base to
     */
    private function newBaseCurrency(): string
    {
        $code = $this->baseCurrency == 'EUR' ? $this->otherCurrency() : 'EUR';
        if (!isset($this->origCurrencies[$code])) {
            $this->markTestSkipped('Test needs currency ' . $code);
        }
        return $code;
    }

    private function sorted(array $list): array
    {
        sort($list);
        return $list;
    }
}
