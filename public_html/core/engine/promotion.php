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

/** @noinspection PhpMultipleClassDeclarationsInspection */
/** @noinspection PhpUndefinedClassInspection */

if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

/**
 * Class APromotion
 *
 * @property ACustomer $customer
 * @property ACart $cart
 * @property AConfig $config
 * @property ACache $cache
 * @property ADB $db
 * @property ALoader $load
 * @property ModelCatalogCategory $model_catalog_category
 */
class APromotion
{
    /**
     * @var Registry
     */
    protected $registry;
    /**
     * @var int
     */
    protected $customer_group_id;
    /**
     * @var array
     */
    public $condition_objects = [];
    /**
     * @var array
     */
    public $bonus_objects = [];

    /**
     * @param null|int $customer_group_id
     */
    public function __construct($customer_group_id = null)
    {
        $this->registry = Registry::getInstance();

        if ($customer_group_id) {
            $this->customer_group_id = $customer_group_id;
        } else {
            if (!is_null($this->customer)) {
                //set customer group
                if ($this->customer->isLogged()) {
                    $this->customer_group_id = $this->customer->getCustomerGroupId();
                } else {
                    $this->customer_group_id = $this->config->get('config_customer_group_id');
                }
            }
        }

        $this->condition_objects = [
            'product_price',
            'categories',
            'brands',
            'products',
            'customers',
            'customer_groups',
            'customer_country',
            'customer_postcode',
            'order_subtotal',
            'order_product_count',
            'order_product_weight',
            'payment_method',
            'shipping_method',
            'coupon_code',
        ];
        $this->bonus_objects = [
            'order_discount',
            'free_shipping',
            'discount_products',
            'free_products',

        ];
    }

    public function __get($key)
    {
        return $this->registry->get($key);
    }

    /**
     * @param $key
     * @param $value
     */
    public function __set($key, $value)
    {
        $this->registry->set($key, $value);
    }

    /**
     * @return array
     */
    public function getConditionObjects()
    {
        return $this->condition_objects;
    }

    /**
     * @return array
     */
    public function getBonusObjects()
    {
        return $this->bonus_objects;
    }

    /**
     * @param int $product_id
     * @param int $discount_quantity
     *
     * @return float
     * @throws AException
     */
    public function getProductQtyDiscount($product_id, $discount_quantity)
    {
        $product_id = (int) $product_id;
        $discount_quantity = (int) $discount_quantity;
        $customer_group_id = (int) $this->customer_group_id;

        if (!$product_id && !$discount_quantity) {
            return 0.00;
        }

        $cache_key = 'product.discount.qty.' . $discount_quantity . '.' . (int) $product_id . '.' . $customer_group_id;
        $output = $this->cache->pull($cache_key);
        if ($output !== false) {
            return $output;
        }

        $sql = "SELECT CASE WHEN rd.price_prefix='%' 
                            THEN p.price - (rd.price * (p.price/100))
                        WHEN rd.price_prefix='Δ' 
                            THEN p.price - rd.price
                        ELSE rd.price END AS discount_price
                FROM " . $this->db->table("product_discounts") . " rd
                LEFT JOIN " . $this->db->table("products") . " p
                    ON p.product_id = rd.product_id
                WHERE rd.product_id = '" . (int) $product_id . "'
                    AND rd.customer_group_id = '" . $customer_group_id . "'
                    AND rd.quantity <= '" . (int) $discount_quantity . "'
                    AND ( COALESCE(rd.date_start,'1970-01-01') < NOW() )
                    AND ( COALESCE(rd.date_end,'2200-01-01') > NOW() )
                ORDER BY rd.quantity DESC, rd.priority ASC, discount_price ASC
                LIMIT 1";
        $product_discount_query = $this->db->query($sql);
        $output = (float) $product_discount_query->row['discount_price'];
        $this->cache->push($cache_key, $output);

        return $output;
    }

    /**
     * @param int $product_id
     *
     * @return bool|float
     * @throws AException
     */
    public function getProductDiscount($product_id)
    {
        $product_id = (int) $product_id;
        $customer_group_id = (int) $this->customer_group_id;
        $cache_key = 'product.discount.' . (int) $product_id . '.' . $customer_group_id;
        $output = $this->cache->pull($cache_key);

        if ($output !== false) {
            return $output;
        }

        $query = $this->db->query(
            "SELECT CASE WHEN rd.price_prefix = '%' 
                        THEN p.price - (rd.price * (p.price/100))
                    WHEN rd.price_prefix = 'Δ' 
                        THEN p.price - rd.price
                    ELSE rd.price END AS discount_price
            FROM " . $this->db->table("product_discounts") . " rd
            LEFT JOIN " . $this->db->table("products") . " p
                ON p.product_id = rd.product_id
            WHERE rd.product_id = '" . (int) $product_id . "'
                AND rd.customer_group_id = '" . $customer_group_id . "'
                AND rd.quantity = '1'
                AND COALESCE(rd.date_start, '1970-01-01') < NOW()
                AND COALESCE(rd.date_end, '2200-01-01') > NOW()
            ORDER BY rd.priority ASC, discount_price ASC
            LIMIT 1"
        );
        if ($query->num_rows) {
            $output = $query->row['discount_price'];
        } else {
            $output = '';
        }

        $this->cache->push($cache_key, $output);

        return $output;
    }

    /**
     * @param int $product_id
     *
     * @return array
     * @throws AException
     */
    public function getProductDiscounts($product_id)
    {
        $product_id = (int) $product_id;
        $customer_group_id = (int) $this->customer_group_id;
        $cache_key = 'product.discounts.' . (int) $product_id . '.' . $customer_group_id;
        $output = $this->cache->pull($cache_key);
        if ($output !== false) {
            return $output;
        }
        $query = $this->db->query(
            "SELECT rd.*, 
                CASE WHEN rd.price_prefix='%' 
                        THEN p.price - (rd.price * (p.price/100))
                     WHEN rd.price_prefix='Δ' 
                        THEN p.price - rd.price
                     ELSE rd.price END AS price
            FROM " . $this->db->table("product_discounts") . " rd
            LEFT JOIN " . $this->db->table("products") . " p
                ON p.product_id = rd.product_id
            WHERE rd.product_id = '" . (int) $product_id . "'
                AND rd.customer_group_id = '" . (int) $customer_group_id . "'
                AND rd.quantity > 1
                AND (COALESCE(rd.date_start, '1970-01-01') < NOW())
                AND (COALESCE(rd.date_end, '2200-01-01') > NOW())
            ORDER BY rd.quantity ASC, rd.priority ASC"
        );
        $output = $query->rows;
        $this->cache->push($cache_key, $output);

        return $output;
    }

    /**
     * @param int $product_id
     *
     * @return null|float
     * @throws AException
     */
    public function getProductSpecial($product_id)
    {
        $product_id = (int) $product_id;
        $customer_group_id = (int) $this->customer_group_id;
        $cache_key = 'product.special.' . (int) $product_id . '.' . $customer_group_id;
        $output = $this->cache->pull($cache_key);
        if ($output !== false) {
            return $output;
        }

        $output = '';
        $query = $this->db->query(
            "SELECT CASE WHEN ps.price_prefix='%' 
                        THEN p.price - (ps.price * (p.price/100))
                    WHEN ps.price_prefix='Δ' 
                        THEN p.price - ps.price
                    ELSE ps.price END AS special_price
            FROM " . $this->db->table("product_specials") . " ps
            LEFT JOIN " . $this->db->table("products") . " p
                            ON p.product_id = ps.product_id
            WHERE ps.product_id = '" . (int) $product_id . "'
                AND ps.customer_group_id = '" . $customer_group_id . "'
                AND ( COALESCE(ps.date_start,'1970-01-01') < NOW() )
                AND ( COALESCE(ps.date_end,'2200-01-01') > NOW() )
            ORDER BY ps.priority ASC, special_price ASC 
            LIMIT 1"
        );
        if ($query->num_rows) {
            $output = (float) $query->row['special_price'];
        }
        $this->cache->push($cache_key, $output);

        return $output;
    }

    /**
     * @param string $sort
     * @param string $order
     * @param int $start
     * @param int $limit
     *
     * @return array
     * @throws AException
     * @deprecated since 1.2.7
     * @see ModelCatalogProduct::getSpecialProducts
     *
     */
    public function getProductSpecials($sort = 'sort_order', $order = 'ASC', $start = 0, $limit = 20)
    {
        $start = abs((int) $start);
        $limit = abs((int) $limit) ? : 20;
        /** @var ModelCatalogProduct $mdl */
        $mdl = Registry::getInstance()->get('load')->model('catalog/product','storefront');
        return $mdl->getProducts(
            [
                'sort'   => $sort,
                'order'  => $order,
                'start'  => $start,
                'limit'  => $limit,
                'filter' => [
                    'only_specials' => 1
                ],
            ]
        );
    }

    /**
     * @return int
     * @throws AException
     */
    public function getTotalProductSpecials()
    {
        $customer_group_id = (int) $this->customer_group_id;
        $store_id = (int) $this->config->get('config_store_id');

        $cache_key = 'product.special.total.' . $customer_group_id . '.store_' . $store_id;
        $output = $this->cache->pull($cache_key);
        if ($output !== false) {
            return $output;
        }

        $query = $this->db->query(
            "SELECT COUNT(DISTINCT ps.product_id) AS total
            FROM " . $this->db->table("product_specials") . " ps
            LEFT JOIN " . $this->db->table("products") . " p
                ON (ps.product_id = p.product_id)
            LEFT JOIN " . $this->db->table("products_to_stores") . " p2s
                ON (p.product_id = p2s.product_id)
            WHERE p.status = '1'
                AND p.date_available <= NOW()
                AND p2s.store_id = '" . (int) $store_id . "'
                AND ps.customer_group_id = '" . (int) $customer_group_id . "'
                AND ( COALESCE(ps.date_start,'1970-01-01') < NOW() )
                AND ( COALESCE(ps.date_end,'2200-01-01') > NOW() )"
        );

        $output = (int) $query->row['total'];
        $this->cache->push($cache_key, $output);
        return $output;
    }

    /**
     * @param string $coupon_code
     *
     * @return array
     * @throws AException
     */
    public function getCouponData($coupon_code)
    {
        if (empty ($coupon_code)) {
            return [];
        }

        $result = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("coupons") . " c
            LEFT JOIN " . $this->db->table("coupon_descriptions") . " cd
                ON (c.coupon_id = cd.coupon_id 
                    AND cd.language_id = '" . (int) $this->config->get('storefront_language_id') . "' )
            WHERE c.code = '" . $this->db->escape($coupon_code) . "'
                AND ((date_start = '0000-00-00' OR date_start < NOW())
                AND (date_end = '0000-00-00' OR date_end > NOW()))
                AND c.status = '1'"
        );
        $couponInfo = $result->row;
        if (!$couponInfo) {
            return [];
        }

        if ($couponInfo['logged'] && !is_null($this->customer) && !$this->customer->getId()) {
            return [];
        }

        if ($couponInfo['total'] > $this->cart->getSubTotal()) {
            return [];
        }
        $coupon_redeem_query = $this->db->query(
            "SELECT COUNT(*) AS total
                 FROM `" . $this->db->table("orders") . "`
                 WHERE order_status_id > '0' 
                    AND coupon_id = '" . (int) $couponInfo['coupon_id'] . "'"
        );

        if ($coupon_redeem_query->row['total'] >= $couponInfo['uses_total']
            && $couponInfo['uses_total'] > 0) {
            return [];
        }

        if (!is_null($this->customer) && $this->customer->getId()) {
            $coupon_redeem_query = $this->db->query(
                "SELECT COUNT(*) AS total
                 FROM `" . $this->db->table("orders") . "`
                 WHERE order_status_id > '0'
                        AND coupon_id = '" . (int) $couponInfo['coupon_id'] . "'
                        AND customer_id = '" . (int) $this->customer->getId() . "'"
            );

            if ($coupon_redeem_query->row['total'] >= $couponInfo['uses_customer']
                && $couponInfo['uses_customer'] > 0) {
                return [];
            }
        }

        $result = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("coupons_products") . "
            WHERE coupon_id = '" . (int) $couponInfo['coupon_id'] . "'"
        );
        $couponProductIds = array_column($result->rows, 'product_id');
        $couponProductIds = array_map('intval', $couponProductIds);

        $result = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("coupons_categories") . "
            WHERE coupon_id = '" . (int) $couponInfo['coupon_id'] . "'"
        );

        $couponCategoryIds = $result->num_rows ? array_column($result->rows, 'category_id') : [];
        $couponCategoryIds = array_map('intval', $couponCategoryIds);

        /** @var ModelCatalogCategory $mdl */
        $mdl = $this->load->model('catalog/category');
        foreach ($result->rows as $category) {
            $couponCategoryIds = array_merge(
                $couponCategoryIds,
                (array) $mdl->getChildrenIDs($category['category_id'])
            );
        }

        //if apply coupon for selected products of categories
        if ($couponProductIds || $couponCategoryIds) {
            $productFound = $categoryFound = false;
            $cartProductIds = $cartProductCategories = [];
            foreach ($this->cart->getProducts() as $product) {
                $cartProductIds[] = (int) $product['product_id'];
                $cartProductCategories = array_merge($cartProductCategories, $product['categories']);
            }

            if (array_intersect($cartProductIds, $couponProductIds)) {
                $productFound = true;
            }
            if (array_intersect($cartProductCategories, $couponCategoryIds)) {
                $categoryFound = true;
            }
            //if product in the one of coupon categories OR in the coupon's product list
            if ($couponInfo['condition_rule'] === 'OR' && ($productFound || $categoryFound)) {
                $status = true;
            } //if product in the one of coupon categories AND in the coupon's product list
            elseif ($couponInfo['condition_rule'] === 'AND' && $productFound && $categoryFound) {
                $status = true;
            } else {
                return [];
            }
        }

        return [
            'coupon_id'     => $couponInfo['coupon_id'],
            'code'          => $couponInfo['code'],
            'name'          => $couponInfo['name'],
            'type'          => $couponInfo['type'],
            'discount'      => $couponInfo['discount'],
            'shipping'      => $couponInfo['shipping'],
            'total'         => $couponInfo['total'],
            'product'       => $couponProductIds,
            'category'      => $couponCategoryIds,
            'date_start'    => $couponInfo['date_start'],
            'date_end'      => $couponInfo['date_end'],
            'uses_total'    => $couponInfo['uses_total'],
            'uses_customer' => $couponInfo['uses_customer'],
            'status'        => $couponInfo['status'],
            'date_added'    => $couponInfo['date_added'],
        ];
    }

    /**
     * @param array $total_data
     * @param array $total
     *
     * @return array
     */
    public function apply_promotions($total_data, $total)
    {
        $registry = Registry::getInstance();
        if ($registry->has('extensions')) {
            $result = $registry->get('extensions')->hk_apply_promotions($this, $total_data, $total);
        } else {
            $result = $this->_apply_promotions($total_data, $total);
        }
        return $result;
    }

    //adding native promotions

    /**
     * @param array $total_data
     * @param array $total
     *
     * @return array
     */
    public function _apply_promotions($total_data, $total)
    {
        return [];
    }

}
