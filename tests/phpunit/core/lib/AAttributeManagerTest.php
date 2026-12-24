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

use AAttribute_Manager;
use ACache;
use ACurrency;
use ADB;
use ADispatcher;
use AForm;
use ARequest;
use ASession;
use phpunit\AbanteCartTestBootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use Registry;

/**
 * Global attributes: AAttribute_Manager, AAttribute and subforms of the attribute edit page.
 * Every test works inside of database transaction that is rolled back.
 *
 * @property ACache $cache
 * @property ADB $db
 * @property ARequest $request
 * @property ASession $session
 */
class AAttributeManagerTest extends AbanteCartTestBootstrap
{
    private AAttribute_Manager $manager;
    private array $origSession;
    private array $origGet;
    private ?ACurrency $origCurrency;

    protected function setUp(): void
    {
        if (!defined('ABC_TEST_ROOT_PATH')) {
            parent::bootstrap();
        }
        $this->registry = Registry::getInstance();
        $this->origSession = $this->session->data;
        $this->origGet = $this->request->get;
        if (!$this->session->data['content_language_id']) {
            $this->session->data['content_language_id'] = $this->language->getLanguageID();
        }
        $this->origCurrency = $this->registry->get('currency');
        if (!$this->origCurrency) {
            $this->registry->set('currency', new ACurrency($this->registry));
        }
        $this->db->query("START TRANSACTION");
        $this->manager = new AAttribute_Manager();
    }

    protected function tearDown(): void
    {
        $this->db->query("ROLLBACK");
        // do not leave rolled back attributes in the cache
        $this->manager->clearCache();
        $this->session->data = $this->origSession;
        $this->request->get = $this->origGet;
        $this->registry->set('currency', $this->origCurrency);
    }

    private function addAttribute(string $type, array $values = [], array $data = []): int
    {
        return (int)$this->manager->addAttribute(
            $data + [
                'attribute_type_id' => $this->manager->getAttributeTypeID($type),
                'name'              => 'phpunit attribute',
                'element_type'      => 'S',
                'status'            => 1,
                'values'            => $values,
            ]
        );
    }

    private function values(int $attributeId): array
    {
        return array_column($this->manager->getAttributeValues($attributeId), null, 'value');
    }

    public static function validValuesProvider(): array
    {
        return [
            'no values'                      => [[]],
            'empty string instead of values' => [(array)''],
            'download attribute: no txt_id'  => [['new' => ['value' => 'a', 'sort_order' => 1]]],
            'only one row has txt_id'        => [['new' => ['value' => 'a'], 'new1' => ['txt_id' => 'phpunit-1']]],
            'empty txt_ids'                  => [['new' => ['txt_id' => ''], 'new1' => ['txt_id' => '']]],
            'unique txt_ids'                 => [
                ['new' => ['txt_id' => 'phpunit-1'], 'new1' => ['txt_id' => 'phpunit-2']],
            ],
            'apostrophe'                     => [['new' => ['txt_id' => "phpunit's"]]],
            'sql injection'                  => [['new' => ['txt_id' => "phpunit') OR 1=1 -- "]]],
        ];
    }

    #[DataProvider('validValuesProvider')]
    public function testValidateAttributeValuesAccepts(array $values): void
    {
        // injected condition must have something to find
        $this->addAttribute('product_option', [['value' => 'x', 'txt_id' => 'phpunit-existing']]);
        $this->assertSame([], $this->manager->validateAttributeValues(0, $values));
    }

    public function testValidateAttributeValuesRejectsDuplicatesInForm(): void
    {
        $row = ['txt_id' => 'phpunit-1'];
        $errors = $this->manager->validateAttributeValues(0, ['new' => $row, 'new1' => $row]);
        $this->assertArrayHasKey('txt_id', $errors);
        // errors of the previous call must not stay
        $this->assertSame([], $this->manager->validateAttributeValues(0, ['new' => $row]));
    }

    public function testValidateAttributeValuesChecksSavedTxtIds(): void
    {
        $txtId = "phpunit's id";
        $attributeId = $this->addAttribute('product_option', [['value' => 'x', 'txt_id' => $txtId]]);
        $valueId = (int)$this->values($attributeId)['x']['attribute_value_id'];
        $row = ['txt_id' => $txtId];

        $other = $this->manager->validateAttributeValues($attributeId + 1, ['new' => $row]);
        $this->assertArrayHasKey('txt_id', $other, 'taken by another attribute');
        $this->assertStringContainsString('phpunit attribute', $other['txt_id']);
        $this->assertArrayHasKey(
            'txt_id',
            $this->manager->validateAttributeValues($attributeId, ['new' => $row]),
            'taken by another value of the same attribute'
        );
        $this->assertSame([], $this->manager->validateAttributeValues($attributeId, [$valueId => $row]));
    }

    public function testAddAndUpdateKeepPricePrefix(): void
    {
        $attributeId = $this->addAttribute(
            'product_option',
            [
                'new'  => ['value' => 'a', 'price_modifier' => '10', 'price_prefix' => '%', 'sort_order' => 1],
                'new1' => ['value' => 'b', 'price_modifier' => '5', 'price_prefix' => '$', 'sort_order' => 2],
            ]
        );
        $values = $this->values($attributeId);
        $this->assertSame('%', $values['a']['price_prefix']);
        $this->assertSame('$', $values['b']['price_prefix']);

        $id = $values['a']['attribute_value_id'];
        $this->manager->updateAttribute(
            $attributeId,
            [
                'element_type'        => 'S',
                'attribute_value_ids' => [$id => $id, 'new2' => 'new2'],
                'values'              => [
                    $id    => ['value' => 'a', 'price_prefix' => '$', 'sort_order' => 1],
                    'new2' => ['value' => 'c', 'price_prefix' => '%', 'sort_order' => 3],
                ],
            ]
        );
        $values = $this->values($attributeId);
        $this->assertSame('$', $values['a']['price_prefix']);
        $this->assertSame('$', $values['b']['price_prefix']);
        $this->assertSame('%', $values['c']['price_prefix']);
    }

    public function testDownloadAttributeValuesAreSavedWithoutTxtId(): void
    {
        $attributeId = $this->addAttribute('download_attribute', ['new' => ['value' => 'a', 'sort_order' => 1]]);
        $value = $this->values($attributeId)['a'];
        $this->assertNull($value['txt_id']);
        // other languages can be filled by auto-translation
        $descriptions = $this->manager->getAttributeValueDescriptions($value['attribute_value_id']);
        $this->assertSame('a', $descriptions[$this->language->getContentLanguageID()]);
    }

    public function testChildrenAndLeafAttributes(): void
    {
        $parentId = $this->addAttribute('product_option');
        $childId = $this->addAttribute('product_option', [], ['attribute_parent_id' => $parentId]);
        $this->assertSame(1, $this->manager->totalChildren($parentId));
        $this->assertSame(0, $this->manager->totalChildren($childId));
        $leafs = $this->manager->getLeafAttributes();
        $this->assertArrayHasKey($childId, $leafs);
        $this->assertArrayNotHasKey($parentId, $leafs);
    }

    /**
     * Form of download has no "attributes" at all when there are no download attributes in the store
     */
    public function testValidateAttributeDataAcceptsNull(): void
    {
        $this->assertSame([], $this->manager->validateAttributeData(null));
    }

    public function testValidateAttributeDataRequired(): void
    {
        $attributeId = $this->addAttribute('download_attribute', [], ['element_type' => 'I', 'required' => 1]);
        // other attributes of the store do not matter: check only our one
        $manager = new AAttribute_Manager('download_attribute');
        $this->assertArrayHasKey($attributeId, $manager->validateAttributeData(null));
        $this->assertArrayHasKey($attributeId, $manager->validateAttributeData([$attributeId => ' ']));
        $this->assertArrayNotHasKey($attributeId, $manager->validateAttributeData([$attributeId => 'text']));
    }

    private function renderSubform(string $method, int $attributeId): string
    {
        $this->request->get['attribute_id'] = $attributeId;
        $form = new AForm('ST');
        $form->setForm(['form_name' => 'editFrm']);
        $dispatcher = new ADispatcher(
            'responses/catalog/attribute/' . $method,
            [['data' => ['element_type' => 'S'], 'aform' => $form, 'attribute_manager' => $this->manager]]
        );
        return (string)$dispatcher->dispatchGetOutput();
    }

    public function testDownloadSubformOfExistingAttribute(): void
    {
        $attributeId = $this->addAttribute('download_attribute', ['new' => ['value' => 'phpunit-a', 'sort_order' => 1]]);
        $valueId = $this->values($attributeId)['phpunit-a']['attribute_value_id'];
        $html = $this->renderSubform('getDownloadAttributeSubform', $attributeId);
        $this->assertStringContainsString('values[' . $valueId . '][value]', $html);
        $this->assertStringNotContainsString('[txt_id]', $html);
    }

    public function testProductOptionSubformOfNewAttribute(): void
    {
        $html = $this->renderSubform('getProductOptionSubform', 0);
        $this->assertStringContainsString('values[new][price_prefix]', $html);
        $this->assertStringNotContainsString('price_prefixes', $html);
        // script renames the field of added row, it is a selectbox
        $this->assertStringContainsString("find('select[name*=price_prefix]')", $html);
    }

    public static function priceModifierProvider(): array
    {
        return [
            'thousands' => [1500.0],
            'decimals'  => [1234.5],
            'negative'  => [-1500.5],
            'small'     => [10.25],
            'zero'      => [0.0],
        ];
    }

    /**
     * Value shown in the form must be saved back without changes
     */
    #[DataProvider('priceModifierProvider')]
    public function testPriceModifierSurvivesResave(float $price): void
    {
        $attributeId = $this->addAttribute(
            'product_option',
            ['new' => ['value' => 'a', 'price_modifier' => $price, 'price_prefix' => '$', 'sort_order' => 1]]
        );
        $id = $this->values($attributeId)['a']['attribute_value_id'];
        $html = $this->renderSubform('getProductOptionSubform', $attributeId);

        $input = '/<input[^>]*name="' . preg_quote('values[' . $id . '][price_modifier]', '/') . '"[^>]*>/s';
        $this->assertSame(1, preg_match($input, $html, $tag), 'price modifier input not found');
        $this->assertSame(1, preg_match('/\svalue="([^"]*)"/', $tag[0], $value));

        $this->manager->updateAttributeValue($id, ['price_modifier' => $value[1]]);
        $this->assertEqualsWithDelta($price, (float)$this->values($attributeId)['a']['price_modifier'], 0.001);
    }

    public static function typedPriceProvider(): array
    {
        return [
            'plain'                         => ['.', '1500', 1500.0],
            'thousands separator'           => ['.', '1,500', 1500.0],
            'thousands and decimals'        => ['.', '1,500.50', 1500.5],
            'negative'                      => ['.', '-1,500.50', -1500.5],
            'empty'                         => ['.', '', 0.0],
            'null'                          => ['.', null, 0.0],
            'decimal comma'                 => [',', '10,5', 10.5],
            'decimal comma, thousands'      => [',', '1.500,50', 1500.5],
            'decimal comma, value of form'  => [',', '1234.5', 1234.5],
        ];
    }

    #[DataProvider('typedPriceProvider')]
    public function testPriceModifierIsParsedByLocale(string $decimalPoint, ?string $typed, float $expected): void
    {
        $attributeId = $this->addAttribute('product_option');
        $language = $this->registry->get('language');
        $this->registry->set('language', new class($decimalPoint) {
            public function __construct(private string $decimalPoint)
            {
            }

            public function get($key)
            {
                return $key == 'decimal_point' ? $this->decimalPoint : $key;
            }
        });
        try {
            $data = ['price_modifier' => $typed, 'sort_order' => 1];
            $addedId = $this->manager->addAttributeValue($attributeId, $data);
            $updatedId = $this->manager->addAttributeValue($attributeId, ['price_modifier' => '7'] + $data);
            $this->manager->updateAttributeValue($updatedId, $data);
        } finally {
            $this->registry->set('language', $language);
        }
        $saved = array_column(
            $this->manager->getAttributeValues($attributeId),
            'price_modifier',
            'attribute_value_id'
        );
        $this->assertEqualsWithDelta($expected, (float)$saved[$addedId], 0.001, 'added');
        $this->assertEqualsWithDelta($expected, (float)$saved[$updatedId], 0.001, 'updated');
    }
}
