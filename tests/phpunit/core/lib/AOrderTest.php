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

namespace lib;

use AOrder;
use phpunit\AbanteCartTestBootstrap;
use Registry;
use stdClass;

/**
 * AOrder without database: all collaborators (cart, models, config, hooks...) are replaced by fakes
 * placed into the Registry. Original registry values are restored after every test.
 */
class AOrderTest extends AbanteCartTestBootstrap
{
    private const KEYS = [
        'customer', 'session', 'load', 'extensions', 'cart', 'config', 'tax', 'currency', 'request', 'im',
        'model_account_order', 'model_checkout_order', 'model_account_address', 'model_checkout_extension',
    ];

    /** @var array original registry values */
    private array $backup = [];
    /** @var array models returned by the fake loader. route => object */
    private array $models = [];
    /** @var stdClass fake extensions. ->hook is callable(AOrder, string) */
    private stdClass $extensions;

    protected function setUp(): void
    {
        if (!defined('ABC_TEST_ROOT_PATH')) {
            parent::bootstrap();
        }
        $this->registry = Registry::getInstance();
        foreach (self::KEYS as $key) {
            $this->backup[$key] = $this->registry->get($key);
        }
        $this->models = [];

        $models = &$this->models;
        $this->registry->set('load', new class($models) {
            public function __construct(private array &$models)
            {
            }

            public function model($route, $section = '')
            {
                return $this->models[$route] ?? null;
            }
        });

        $this->extensions = new class extends stdClass {
            public $hook = null;

            public function hk_ProcessData($object, $name = '', $args = [])
            {
                if ($this->hook) {
                    ($this->hook)($object, $name);
                }
            }
        };
        $this->registry->set('extensions', $this->extensions);
        $this->registry->set('session', (object)['data' => ['order_id' => 77]]);
        $this->registry->set('customer', self::customer());
    }

    protected function tearDown(): void
    {
        foreach ($this->backup as $key => $value) {
            $this->registry->set($key, $value);
        }
    }

    private static function customer(int $id = 0, array $props = []): object
    {
        return new class($id, $props) {
            public function __construct(private int $id, private array $props)
            {
            }

            public function getId()
            {
                return $this->id;
            }

            public function getCustomerGroupId()
            {
                return 3;
            }

            public function getFirstName()
            {
                return 'John';
            }

            public function getLastName()
            {
                return 'Doe';
            }

            public function getEmail()
            {
                return 'john@doe.test';
            }

            public function getTelephone()
            {
                return '555-0100';
            }

            public function getFax()
            {
                return '555-0199';
            }
        };
    }

    /**
     * @param array $orderRow row returned by ModelAccountOrder::getOrder
     */
    private function fakeAccountOrderModel(array $orderRow): void
    {
        $this->registry->set('model_account_order', new class($orderRow) {
            public array $calls = [];

            public function __construct(private array $row)
            {
            }

            public function getOrder($orderId, $statusId = '', $mode = '')
            {
                $this->calls[] = [$orderId, $statusId, $mode];
                return $this->row;
            }
        });
    }

    private function fakeEnvironment(
        array $products = [],
        bool $hasShipping = true,
        array $totalModels = [],
        array $protocols = []
    ): void {
        $this->registry->set('cart', new class($products, $hasShipping) {
            public function __construct(private array $products, private bool $shipping)
            {
            }

            public function hasShipping()
            {
                return $this->shipping;
            }

            public function getTaxes()
            {
                return [];
            }

            public function getProducts()
            {
                return $this->products;
            }

            public function getVirtualProducts()
            {
                return [];
            }
        });
        $this->registry->set('config', new class {
            private array $values = [
                'current_store_id'         => 0,
                'store_name'               => 'Test Store',
                'config_url'               => 'https://shop.test/',
                'seo_prefix'               => '',
                'config_customer_group_id' => 1,
                'storefront_language_id'   => 1,
            ];

            public function get($key)
            {
                return $this->values[$key] ?? null;
            }
        });
        $this->registry->set('tax', new class {
            public function calcTotalTaxAmount($total, $taxClassId)
            {
                return $total * 0.1;
            }
        });
        $this->registry->set('currency', new class {
            public function getId()
            {
                return 5;
            }

            public function getCode()
            {
                return 'EUR';
            }

            public function getValue($code)
            {
                return 0.5;
            }
        });
        $this->registry->set('request', new class {
            public function getRemoteIP()
            {
                return '10.0.0.1';
            }
        });
        $this->registry->set('im', new class($protocols) {
            public function __construct(private array $protocols)
            {
            }

            public function getProtocols()
            {
                return $this->protocols;
            }
        });

        $extensionList = [];
        foreach (array_keys($totalModels) as $key) {
            $extensionList[] = ['key' => $key];
            $this->models['total/' . $key] = $totalModels[$key];
        }
        $this->models['checkout/extension'] = new class($extensionList) {
            public function __construct(private array $list)
            {
            }

            public function getExtensions($type)
            {
                return $this->list;
            }
        };
        $this->registry->set('model_checkout_extension', $this->models['checkout/extension']);
    }

    /**
     * @param array $rows address rows by address_id
     */
    private function fakeAddressModel(array $rows): void
    {
        $this->models['account/address'] = new class($rows) {
            public function __construct(private array $rows)
            {
            }

            public function getAddress($id)
            {
                return $this->rows[$id] ?? [];
            }
        };
    }

    private function newOrder(string $orderId = ''): AOrder
    {
        return new AOrder($this->registry, $orderId);
    }

    private static function inData(array $override = []): array
    {
        return array_merge(
            [
                'telephone'           => '',
                'comment'             => 'leave at door',
                'shipping_address_id' => 11,
                'payment_address_id'  => 12,
            ],
            $override
        );
    }

    // ---------------------------------------------------------------- constructor / getters

    public function testConstructorUsesPassedOrderId(): void
    {
        $order = $this->newOrder('15');
        $this->assertSame(15, $order->getOrderId());
    }

    public function testConstructorFallsBackToSessionOrderId(): void
    {
        $order = $this->newOrder();
        $this->assertSame(77, $order->getOrderId());
    }

    public function testConstructorTakesCustomerIdFromRegistry(): void
    {
        $this->registry->set('customer', self::customer(42));
        $this->assertSame(42, $this->newOrder('1')->getCustomerId());
    }

    public function testMagicAccessorsProxyRegistry(): void
    {
        $order = $this->newOrder('1');
        $marker = new stdClass();
        $order->aorder_test_marker = $marker;
        $this->assertSame($marker, $this->registry->get('aorder_test_marker'));
        $this->assertSame($marker, $order->aorder_test_marker);
    }

    // ---------------------------------------------------------------- loadOrderData

    public function testLoadOrderDataPassesArgumentsToModel(): void
    {
        $this->fakeAccountOrderModel([]);
        $order = $this->newOrder('1');
        $result = $order->loadOrderData(9, '2', 'mode');

        $this->assertSame([], $result);
        $this->assertSame(9, $order->getOrderId() ?: 0);
        $this->assertSame([[9, '2', 'mode']], $this->registry->get('model_account_order')->calls);
    }

    public function testLoadOrderDataRestoresGuestOrder(): void
    {
        $row = [
            'order_id'            => 9,
            'customer_id'         => 0,
            'payment_firstname'   => 'Ann',
            'payment_city'        => 'Paris',
            'payment_method'      => 'Credit Card',
            'payment_method_key'  => 'cc',
            'shipping_firstname'  => 'Bob',
            'shipping_method'     => 'Flat Rate',
            'shipping_method_key' => 'flat.flat',
        ];
        $this->fakeAccountOrderModel($row);
        $result = $this->newOrder('9')->loadOrderData(9);

        $this->assertSame('Ann', $result['guest']['payment']['firstname']);
        $this->assertSame('Paris', $result['guest']['payment']['city']);
        $this->assertSame('Bob', $result['guest']['shipping']['firstname']);
        // *_method* columns must not leak into guest address sections
        $this->assertArrayNotHasKey('method', $result['guest']['payment']);
        $this->assertArrayNotHasKey('method_key', $result['guest']['shipping']);
        $this->assertSame(['id' => 'flat.flat', 'title' => 'Flat Rate'], $result['shipping_method']);
        $this->assertSame(['id' => 'cc', 'title' => 'Credit Card'], $result['payment_method']);
    }

    public function testLoadOrderDataDoesNotRestoreOrderOfAnotherCustomer(): void
    {
        $this->registry->set('customer', self::customer(1));
        $row = ['order_id' => 9, 'customer_id' => 2, 'firstname' => 'Eve'];
        $this->fakeAccountOrderModel($row);
        $result = $this->newOrder('9')->loadOrderData(9);

        $this->assertArrayNotHasKey('shipping_method', $result);
        $this->assertArrayNotHasKey('payment_method', $result);
        $this->assertSame($row, $result);
    }

    public function testLoadOrderDataRestoresOwnCustomerOrder(): void
    {
        $this->registry->set('customer', self::customer(5));
        $row = [
            'order_id'            => 9,
            'customer_id'         => 5,
            'payment_method'      => 'PayPal',
            'payment_method_key'  => 'paypal',
            'shipping_method'     => 'Pickup',
            'shipping_method_key' => 'pickup.pickup',
        ];
        $this->fakeAccountOrderModel($row);
        $order = $this->newOrder('9');
        $result = $order->loadOrderData(9);

        $this->assertSame(5, $order->getCustomerId());
        $this->assertSame(['id' => 'paypal', 'title' => 'PayPal'], $result['payment_method']);
        $this->assertArrayNotHasKey('guest', $result);
    }

    public function testLoadOrderDataEmptyOrderIsNotRestored(): void
    {
        $this->fakeAccountOrderModel([]);
        $this->assertSame([], $this->newOrder('9')->loadOrderData(9));
    }

    public function testLoadOrderDataHookDataTakesPrecedence(): void
    {
        $this->fakeAccountOrderModel(['order_id' => 9, 'customer_id' => 0, 'comment' => 'db']);
        $this->extensions->hook = function (AOrder $order, string $name) {
            if ($name == 'load_order_data') {
                $order->data = ['comment' => 'hook'];
            }
        };
        $result = $this->newOrder('9')->loadOrderData(9);

        $this->assertSame('hook', $result['comment']);
        $this->assertSame(9, $result['order_id']);
        $this->assertArrayNotHasKey('payment_method', $result);
    }

    // ---------------------------------------------------------------- buildOrderData

    public function testBuildOrderDataEmptyInput(): void
    {
        $this->assertSame([], $this->newOrder('1')->buildOrderData([]));
    }

    public function testBuildOrderDataWithoutCustomerAndGuestReturnsEmpty(): void
    {
        $this->fakeEnvironment();
        $this->assertSame([], $this->newOrder('1')->buildOrderData(self::inData()));
    }

    public function testBuildOrderDataGuestOrder(): void
    {
        $this->fakeEnvironment([
            [
                'weight' => '1.5', 'weight_class' => 'kg', 'width' => '2', 'height' => '3', 'length' => '4',
                'length_class' => 'cm', 'amount' => 0, 'price' => 10.0, 'quantity' => 2, 'total' => 20.0,
                'tax_class_id' => 1,
            ],
        ], true, [], ['telegram']);
        $inData = self::inData([
            'guest'           => [
                'firstname' => 'Ann',
                'email'     => 'ann@test.dev',
                'shipping'  => ['city' => 'Rome'],
                'telegram'  => '@ann',
            ],
            'shipping_method' => ['id' => 'flat.flat', 'title' => 'Flat Rate'],
            'payment_method'  => ['id' => 'cod.cod_1', 'title' => 'Cash'],
        ]);
        $info = $this->newOrder('1')->buildOrderData($inData);

        $this->assertSame(0, $info['customer_id']);
        $this->assertSame(1, $info['guest_checkout']);
        $this->assertSame(1, $info['customer_group_id']);
        $this->assertSame('Test Store', $info['store_name']);
        $this->assertSame('https://shop.test/', $info['store_url']);
        $this->assertSame('Ann', $info['firstname']);
        $this->assertSame('@ann', $info['telegram']);
        $this->assertSame('Rome', $info['shipping_city']);
        $this->assertSame('Ann', $info['payment_firstname']);
        $this->assertArrayNotHasKey('payment_shipping', $info);
        $this->assertSame('Flat Rate', $info['shipping_method']);
        $this->assertSame('flat.flat', $info['shipping_method_key']);
        $this->assertSame('Cash', $info['payment_method']);
        $this->assertSame('cod', $info['payment_method_key']);
        $this->assertSame('leave at door', $info['comment']);
        $this->assertSame(5, $info['currency_id']);
        $this->assertSame('EUR', $info['currency']);
        $this->assertSame('10.0.0.1', $info['ip']);
        $this->assertSame(0, $info['coupon_id']);

        $this->assertCount(1, $info['products']);
        $product = $info['products'][0];
        $this->assertSame(1.5, $product['weight']);
        $this->assertSame('kg', $product['weight_iso_code']);
        $this->assertSame('cm', $product['length_iso_code']);
        $this->assertSame(10.0, $product['price']);
        $this->assertSame(20.0, $product['total']);
        $this->assertEqualsWithDelta(2.0, $product['tax'], 0.0001);
    }

    public function testBuildOrderDataGuestWithoutShippingBlanksShippingFields(): void
    {
        $this->fakeEnvironment([], false);
        $info = $this->newOrder('1')->buildOrderData(
            self::inData(['guest' => ['firstname' => 'Ann', 'city' => 'Rome']])
        );

        $this->assertSame('', $info['shipping_city']);
        $this->assertSame('', $info['shipping_firstname']);
        $this->assertSame('Rome', $info['payment_city']);
    }

    public function testBuildOrderDataWithoutMethodsLeavesThemEmpty(): void
    {
        $this->fakeEnvironment();
        $info = $this->newOrder('1')->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));

        $this->assertSame('', $info['shipping_method']);
        $this->assertSame('', $info['shipping_method_key']);
        $this->assertSame('', $info['payment_method']);
    }

    public function testBuildOrderDataVirtualProductUsesAmount(): void
    {
        $this->fakeEnvironment([
            [
                'weight' => 0, 'weight_class' => '', 'width' => 0, 'height' => 0, 'length' => 0,
                'length_class' => '', 'amount' => 25.0, 'price' => 0, 'quantity' => 3, 'total' => 0,
                'tax_class_id' => 0,
            ],
        ]);
        $info = $this->newOrder('1')->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));

        $this->assertSame(25.0, $info['products'][0]['price']);
        $this->assertSame(75.0, $info['products'][0]['total']);
    }

    public function testBuildOrderDataCustomerOrder(): void
    {
        $this->registry->set('customer', self::customer(8));
        $this->fakeEnvironment();
        $this->fakeAddressModel([
            11 => ['firstname' => 'Ship', 'city' => 'Oslo', 'ext_fields' => ['company' => 'ShipCo']],
            12 => ['firstname' => 'Pay', 'city' => 'Bergen', 'ext_fields' => ['company' => 'PayCo']],
        ]);
        $info = $this->newOrder('1')->buildOrderData(self::inData());

        $this->assertSame(8, $info['customer_id']);
        $this->assertSame(3, $info['customer_group_id']);
        $this->assertSame(0, $info['guest_checkout']);
        $this->assertSame('John', $info['firstname']);
        $this->assertSame('john@doe.test', $info['email']);
        // empty telephone in the input -> customer's one
        $this->assertSame('555-0100', $info['telephone']);
        $this->assertSame('Oslo', $info['shipping_city']);
        $this->assertSame('ShipCo', $info['shipping_company']);
        $this->assertSame('Bergen', $info['payment_city']);
        $this->assertSame('PayCo', $info['payment_company']);
    }

    public function testBuildOrderDataCustomerTelephoneFromInputWins(): void
    {
        $this->registry->set('customer', self::customer(8));
        $this->fakeEnvironment();
        $this->fakeAddressModel([11 => [], 12 => []]);
        $info = $this->newOrder('1')->buildOrderData(self::inData(['telephone' => '777']));

        $this->assertSame('777', $info['telephone']);
    }

    public function testBuildOrderDataTotalsAreSortedAndOrderTotalIsUsed(): void
    {
        $makeTotal = fn(array $row, float $amount) => new class($row, $amount) {
            public function __construct(private array $row, private float $amount)
            {
            }

            public function getTotal(&$totalData, &$total, &$taxes, $inData)
            {
                $totalData[] = $this->row;
                $total += $this->amount;
            }
        };
        $this->fakeEnvironment([], true, [
            'total'     => $makeTotal(['id' => 'total', 'value' => 100.0, 'converted' => 50.0, 'sort_order' => 9], 100.0),
            'sub_total' => $makeTotal(['id' => 'sub_total', 'value' => 80.0, 'converted' => 40.0, 'sort_order' => 1], 0.0),
        ]);
        $info = $this->newOrder('1')->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));

        $this->assertSame(['sub_total', 'total'], array_column($info['totals'], 'id'));
        $this->assertSame(100.0, $info['total']);
        // value = converted / total
        $this->assertEqualsWithDelta(0.5, $info['value'], 0.0001);
    }

    public function testBuildOrderDataZeroTotalFallsBackToCurrencyValue(): void
    {
        $this->fakeEnvironment();
        $info = $this->newOrder('1')->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));

        $this->assertSame(0, (int)$info['total']);
        $this->assertSame(0.5, $info['value']);
    }

    public function testBuildOrderDataHookDataOverridesResult(): void
    {
        $this->fakeEnvironment();
        $this->extensions->hook = function (AOrder $order, string $name) {
            if ($name == 'build_order_data') {
                $order->data = ['comment' => 'from hook'];
            }
        };
        $info = $this->newOrder('1')->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));

        $this->assertSame('from hook', $info['comment']);
        $this->assertSame('Ann', $info['firstname']);
    }

    // ---------------------------------------------------------------- getOrderData / saveOrder

    public function testGetOrderDataMergesHookDataWithOrderData(): void
    {
        $this->fakeEnvironment();
        $order = $this->newOrder('1');
        $order->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));
        $this->extensions->hook = function (AOrder $o, string $name) {
            if ($name == 'get_order_data') {
                $o->data = ['firstname' => 'Hooked'];
            }
        };
        $data = $order->getOrderData();

        $this->assertSame('Hooked', $data['firstname']);
        $this->assertSame('leave at door', $data['comment']);
    }

    public function testSaveOrderWithoutDataReturnsNull(): void
    {
        $this->assertNull($this->newOrder('1')->saveOrder());
    }

    public function testSaveOrderCreatesOrderAndStoresReturnedId(): void
    {
        $this->fakeEnvironment();
        $this->registry->set('model_checkout_order', new class {
            public array $received = [];

            public function create($data, $orderId)
            {
                $this->received = [$data, $orderId];
                return 123;
            }
        });
        $order = $this->newOrder('7');
        $order->buildOrderData(self::inData(['guest' => ['firstname' => 'Ann']]));
        $this->extensions->hook = function (AOrder $o, string $name) {
            if ($name == 'save_order') {
                $o->data = ['comment' => 'saved'];
            }
        };

        $this->assertSame(123, $order->saveOrder());
        $this->assertSame(123, $order->getOrderId());
        [$data, $passedId] = $this->registry->get('model_checkout_order')->received;
        $this->assertSame(7, $passedId);
        $this->assertSame('saved', $data['comment']);
        $this->assertSame('Ann', $data['firstname']);
    }

    // ---------------------------------------------------------------- getGoogleAnalyticsOrderData

    public function testGoogleAnalyticsOrderDataEmptyInput(): void
    {
        $this->assertSame([], AOrder::getGoogleAnalyticsOrderData([]));
    }
}
