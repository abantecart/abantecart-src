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

namespace storefront\model\catalog;

use ACache;
use AConfig;
use ADB;
use ModelCatalogProduct;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use phpunit\AbanteCartTestBootstrap;

/**
 * Storefront list of special products:
 * ModelCatalogProduct::getProductSpecials(), getSpecialProducts() and getProducts() with "only_specials" filter.
 *
 * Fixtures live in a fake store, language and customer groups, so real catalog data does not affect results.
 *
 * @property ADB $db
 * @property AConfig $config
 * @property ACache $cache
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ModelCatalogProductSpecialsTest extends AbanteCartTestBootstrap
{
    private const STORE = 9001;
    private const LANG = 9001;
    private const GROUP = 9001;
    private const OTHER_GROUP = 9002;

    /** active special for current group, price 100 -> 80 */
    private const P_ACTIVE = 990001;
    /** two active specials for current group, price 200 -> 50 (best priority) */
    private const P_TWO_SPECIALS = 990002;
    /** expired special */
    private const P_EXPIRED = 990003;
    /** special of the other customer group only, price 400 -> 300 */
    private const P_OTHER_GROUP = 990004;
    /** no specials at all */
    private const P_NO_SPECIAL = 990005;

    private const ALL_IDS = [
        self::P_ACTIVE,
        self::P_TWO_SPECIALS,
        self::P_EXPIRED,
        self::P_OTHER_GROUP,
        self::P_NO_SPECIAL,
    ];

    private array $origConfig = [];

    protected function setUp(): void
    {
        parent::bootstrap();
        require_once ABC_TEST_ROOT_PATH . '/storefront/model/catalog/product.php';

        foreach (
            ['config_store_id', 'storefront_language_id', 'config_customer_group_id', 'config_cache_enable'] as $key
        ) {
            $this->origConfig[$key] = $this->config->get($key);
        }
        $this->config->set('config_store_id', self::STORE);
        $this->config->set('storefront_language_id', self::LANG);
        $this->config->set('config_customer_group_id', self::GROUP);
        $this->config->set('config_cache_enable', 0);

        $this->cleanup();

        // name, price, sort_order
        $this->product(self::P_ACTIVE, 'phpunit-spec-b', 100, 3);
        $this->product(self::P_TWO_SPECIALS, 'phpunit-spec-a', 200, 1);
        $this->product(self::P_EXPIRED, 'phpunit-spec-c', 300, 2);
        $this->product(self::P_OTHER_GROUP, 'phpunit-spec-d', 400, 4);
        $this->product(self::P_NO_SPECIAL, 'phpunit-spec-e', 500, 5);

        $this->special(self::P_ACTIVE, self::GROUP, 80);
        $this->special(self::P_TWO_SPECIALS, self::GROUP, 150, 2);
        $this->special(self::P_TWO_SPECIALS, self::GROUP, 50, 1);
        $this->special(self::P_EXPIRED, self::GROUP, 10, 1, '2000-01-01', '2000-02-01');
        $this->special(self::P_OTHER_GROUP, self::OTHER_GROUP, 300);
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        foreach ($this->origConfig as $key => $value) {
            $this->config->set($key, $value);
        }
        parent::tearDown();
    }

    private function model(): ModelCatalogProduct
    {
        return new ModelCatalogProduct($this->registry);
    }

    private function product(int $id, string $name, float $price, int $sortOrder): void
    {
        $this->db->query(
            "INSERT INTO " . $this->db->table('products') . "
             SET product_id = " . $id . ", model = 'phpunit', sku = 'phpunit-" . $id . "', location = '',
                 stock_status_id = 0, manufacturer_id = 0, tax_class_id = 0,
                 date_available = '2000-01-01', price = " . $price . ", status = 1,
                 sort_order = " . $sortOrder
        );
        $this->db->query(
            "INSERT INTO " . $this->db->table('product_descriptions') . "
             SET product_id = " . $id . ", language_id = " . self::LANG . ", name = '" . $name . "',
                 meta_keywords = '', meta_description = '', description = '', blurb = ''"
        );
        $this->db->query(
            "INSERT INTO " . $this->db->table('products_to_stores') . "
             SET product_id = " . $id . ", store_id = " . self::STORE
        );
    }

    private function special(
        int $productId,
        int $groupId,
        float $price,
        int $priority = 1,
        ?string $dateStart = null,
        ?string $dateEnd = null
    ): void {
        $this->db->query(
            "INSERT INTO " . $this->db->table('product_specials') . "
             SET product_id = " . $productId . ", customer_group_id = " . $groupId . ",
                 priority = " . $priority . ", price = " . $price . ",
                 date_start = " . ($dateStart ? "'" . $dateStart . "'" : "NULL") . ",
                 date_end = " . ($dateEnd ? "'" . $dateEnd . "'" : "NULL")
        );
    }

    private function cleanup(): void
    {
        $ids = implode(',', self::ALL_IDS);
        foreach (['products', 'product_descriptions', 'products_to_stores', 'product_specials', 'product_discounts']
                 as $table) {
            $this->db->query("DELETE FROM " . $this->db->table($table) . " WHERE product_id IN (" . $ids . ")");
        }
        $this->cache->remove('product');
    }

    private function ids(array $rows): array
    {
        return array_map('intval', array_column($rows, 'product_id'));
    }

    public function testOnlyActiveSpecialsOfCurrentGroupWithoutDuplicates(): void
    {
        $rows = $this->model()->getProductSpecials('sort_order', 'ASC', 0, 20);

        $this->assertSame([self::P_TWO_SPECIALS, self::P_ACTIVE], $this->ids($rows));
        $this->assertSame(2, (int) $rows[0]['total_num_rows']);
    }

    public function testPriceIsProductPriceAndFinalPriceIsSpecial(): void
    {
        $rows = array_column($this->model()->getProductSpecials('sort_order', 'ASC', 0, 20), null, 'product_id');

        $this->assertEquals(100, (float) $rows[self::P_ACTIVE]['price']);
        $this->assertEquals(80, (float) $rows[self::P_ACTIVE]['final_price']);
        $this->assertEquals(200, (float) $rows[self::P_TWO_SPECIALS]['price']);
        $this->assertEquals(50, (float) $rows[self::P_TWO_SPECIALS]['final_price']);
        $this->assertEquals(3, (int) $rows[self::P_ACTIVE]['sort_order']);
    }

    public function testSorting(): void
    {
        $m = $this->model();
        // final prices: P_TWO_SPECIALS = 50, P_ACTIVE = 80
        $this->assertSame([self::P_TWO_SPECIALS, self::P_ACTIVE], $this->ids($m->getProductSpecials('price', 'ASC')));
        $this->assertSame([self::P_ACTIVE, self::P_TWO_SPECIALS], $this->ids($m->getProductSpecials('price', 'DESC')));
        $this->assertSame([self::P_ACTIVE, self::P_TWO_SPECIALS], $this->ids($m->getProductSpecials('p.price', 'DESC')));
        // names: P_TWO_SPECIALS = "a", P_ACTIVE = "b"
        $this->assertSame([self::P_ACTIVE, self::P_TWO_SPECIALS], $this->ids($m->getProductSpecials('pd.name', 'DESC')));
        $this->assertSame([self::P_ACTIVE, self::P_TWO_SPECIALS], $this->ids($m->getProductSpecials('name', 'DESC')));
        // sort_order: P_TWO_SPECIALS = 1, P_ACTIVE = 3
        $this->assertSame(
            [self::P_ACTIVE, self::P_TWO_SPECIALS],
            $this->ids($m->getProductSpecials('p.sort_order', 'DESC'))
        );
        $this->assertSame(
            [self::P_ACTIVE, self::P_TWO_SPECIALS],
            $this->ids($m->getProductSpecials('sort_order', 'DESC'))
        );
    }

    public function testPagination(): void
    {
        $m = $this->model();
        $page1 = $m->getProductSpecials('sort_order', 'ASC', 0, 1);
        $page2 = $m->getProductSpecials('sort_order', 'ASC', 1, 1);

        $this->assertSame([self::P_TWO_SPECIALS], $this->ids($page1));
        $this->assertSame([self::P_ACTIVE], $this->ids($page2));
        $this->assertSame(2, (int) $page1[0]['total_num_rows']);
        $this->assertSame(2, (int) $page2[0]['total_num_rows']);
    }

    public function testGetSpecialProductsReturnsSameList(): void
    {
        $m = $this->model();
        $rows = $m->getSpecialProducts(['sort' => 'pd.name', 'order' => 'ASC', 'start' => 0, 'limit' => 20]);

        $this->assertSame([self::P_TWO_SPECIALS, self::P_ACTIVE], $this->ids($rows));
        $this->assertSame(2, (int) $rows[0]['total_num_rows']);
    }

    public function testOtherCustomerGroup(): void
    {
        $this->config->set('config_customer_group_id', self::OTHER_GROUP);
        $rows = $this->model()->getProductSpecials('sort_order', 'ASC', 0, 20);

        $this->assertSame([self::P_OTHER_GROUP], $this->ids($rows));
        $this->assertEquals(300, (float) $rows[0]['final_price']);
    }

    public function testCacheIsSeparatedByCustomerGroup(): void
    {
        $this->config->set('config_cache_enable', 1);
        $this->assertSame(
            [self::P_TWO_SPECIALS, self::P_ACTIVE],
            $this->ids($this->model()->getProductSpecials('sort_order', 'ASC', 0, 20))
        );

        $this->config->set('config_customer_group_id', self::OTHER_GROUP);
        $this->assertSame(
            [self::P_OTHER_GROUP],
            $this->ids($this->model()->getProductSpecials('sort_order', 'ASC', 0, 20))
        );
    }

    public function testGetProductsWithoutSpecialsFilterReturnsAll(): void
    {
        $rows = $this->model()->getProducts(
            [
                'filter' => ['keyword' => 'phpunit-spec-'],
                'sort'   => 'sort_order',
                'start'  => 0,
                'limit'  => 20,
            ]
        );
        $this->assertSame(
            [self::P_TWO_SPECIALS, self::P_EXPIRED, self::P_ACTIVE, self::P_OTHER_GROUP, self::P_NO_SPECIAL],
            $this->ids($rows)
        );
        $this->assertSame(5, (int) $rows[0]['total_num_rows']);
    }

    /**
     * blocks/special.php and pages/product/special.php take discount from APromotion::getProductDiscount().
     * Discount without dates (NULL date_start/date_end) must be applied.
     */
    public function testPromotionDiscountWithoutDates(): void
    {
        $this->db->query(
            "INSERT INTO " . $this->db->table('product_discounts') . "
             SET product_id = " . self::P_ACTIVE . ", customer_group_id = " . self::GROUP . ",
                 quantity = 1, priority = 1, price = 70, date_start = NULL, date_end = NULL"
        );
        $promotion = new \APromotion(self::GROUP);
        $this->assertEquals(70, (float) $promotion->getProductDiscount(self::P_ACTIVE));
    }
}
