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

class ControllerResponsesCatalogAttribute extends AController
{
    public function get_attribute_type()
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        $am = new AAttribute_Manager();
        $this->data['attribute_info'] = $am->getAttribute((int) $this->request->get['attribute_id']);

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);

        $this->load->library('json');
        $this->response->setOutput(AJson::encode($this->data['attribute_info']['attribute_type_id']));
    }

    /**
     * method that returns part of an attribute form
     *
     * @param array $params
     *
     * @throws AException
     * @internal param array $param
     *
     */
    public function getProductOptionSubform($params = [])
    {
        $attributesFields = [];
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        $this->data = array_merge($this->data, $params['data']);

        unset($this->data['form']['fields']); // remove form fields that do not need here

        $this->data['elements_with_options'] = HtmlElementFactory::getElementsWithOptions();

        $results = HtmlElementFactory::getAvailableElements();
        $elementTypes = ['' => $this->language->get('text_select')];
        foreach ($results as $key => $type) {
            // allowed field types
            if (in_array($key, AAttribute_Manager::$allowedProductOptionFieldTypes)) {
                $elementTypes[$key] = $type['type'];
            }
        }
        /** @var $form AForm */
        $form = $params['aform'];
        /** @var AAttribute_Manager $attrManager */
        $attrManager = $params['attribute_manager'];

        $this->data['form']['fields']['element_type'] = $form->getFieldHtml(
            [
                'type'     => 'selectbox',
                'name'     => 'element_type',
                'value'    => $this->data['element_type'],
                'required' => true,
                'options'  => $elementTypes,
            ]
        );
        $this->data['form']['fields']['sort_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'sort_order',
                'value' => $this->data['sort_order'],
                'style' => 'small-field',
            ]
        );
        $this->data['form']['fields']['required'] = $form->getFieldHtml(
            [
                'type'  => 'checkbox',
                'name'  => 'required',
                'value' => $this->data['required'],
                'style' => 'btn_switch',
            ]
        );
        $this->data['form']['fields']['regexp_pattern'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'regexp_pattern',
                'value' => $this->data['regexp_pattern'],
                'style' => 'large-field',
            ]
        );
        $this->data['form']['fields']['placeholder'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'placeholder',
                'value' => $this->data['placeholder'],
                'style' => 'large-field',
            ]
        );
        $this->data['form']['fields']['error_text'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'error_text',
                'value' => $this->data['error_text'],
                'style' => 'large-field',
            ]
        );
        $this->data['children'] = [];

        $currencySymbol = $this->currency->getCurrency($this->config->get('config_currency'));
        $currencySymbol = $currencySymbol['symbol_left'] . $currencySymbol['symbol_right'];

        //Build attribute values part of the form
        $attributeId = (int) $this->request->get['attribute_id'];
        if ($attributeId) {
            $this->data['child_count'] = $attrManager->totalChildren($attributeId);
            if ($this->data['child_count'] > 0) {
                $children_attr = $attrManager->getAttributes([], 0, $attributeId);
                foreach ($children_attr as $attr) {
                    $this->data['children'][] = [
                        'name' => $attr['name'],
                        'link' => $this->html->getSecureURL(
                            'catalog/attribute/update',
                            '&attribute_id=' . $attr['attribute_id']
                        ),
                    ];
                }
            }

            $attributeValues = $attrManager->getAttributeValues($attributeId);
            foreach ($attributeValues as $attrValueData) {
                $attrValueId = $attrValueData['attribute_value_id'];
                $attributesFields[$attrValueId]['sort_order'] = $form->getFieldHtml(
                    [
                        'type'  => 'number',
                        'name'  => 'values[' . $attrValueId . '][sort_order]',
                        'value' => $attrValueData['sort_order'],
                    ]
                );

                $attributesFields[$attrValueId]['txt_id'] = $form->getFieldHtml(
                    [
                        'type'  => 'input',
                        'name'  => 'values[' . $attrValueId . '][txt_id]',
                        'value' => $attrValueData['txt_id'],
                    ]
                );

                $attributesFields[$attrValueId]['price_modifier'] = $form->getFieldHtml(
                    [
                        'type'  => 'input',
                        'name'  => 'values[' . $attrValueId . '][price_modifier]',
                        'value' => preformatFloat((string) $attrValueData['price_modifier']),
                    ]
                );

                if (!$attrValueData['prefix']) {
                    $attrValueData['prefix'] = $currencySymbol;
                }
                $attributesFields[$attrValueId]['price_prefix'] = $form->getFieldHtml(
                    [
                        'type'    => 'selectbox',
                        'name'    => 'values[' . $attrValueId . '][price_prefix]',
                        'value'   => $attrValueData['price_prefix'],
                        'options' => [
                            '$' => $currencySymbol,
                            '%' => '%',
                        ],
                    ]
                );

                $attributesFields[$attrValueId]['values'] = $form->getFieldHtml(
                    [
                        'type'  => 'input',
                        'name'  => 'values[' . $attrValueId . '][value]',
                        'value' => $attrValueData['value'],
                        'style' => 'medium-field',
                    ]
                );
                $attributesFields[$attrValueId]['attribute_value_ids'] = $form->getFieldHtml(
                    [
                        'type'  => 'hidden',
                        'name'  => 'attribute_value_ids[' . $attrValueId . ']',
                        'value' => $attrValueId,
                        'style' => 'medium-field',
                    ]
                );
            }
        }
        if (!$attributesFields) {
            $attributesFields[0]['price_modifier'] = $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'values[new][price_modifier]',
                    'value' => 0.0,
                ]
            );
            $attributesFields[0]['price_prefix'] = $form->getFieldHtml(
                [
                    'type'    => 'selectbox',
                    'name'    => 'values[new][price_prefix]',
                    'value'   => '$',
                    'options' => [
                        '$' => $currencySymbol,
                        '%' => '%',
                    ],
                ]
            );
            $attributesFields[0]['sort_order'] = $form->getFieldHtml(
                [
                    'type'  => 'number',
                    'name'  => 'values[new][sort_order]',
                    'value' => '1',
                    'style' => 'small-field no-save',
                ]
            );
            $attributesFields[0]['txt_id'] = $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'values[new][txt_id]',
                    'value' => '',
                    'style' => 'small-field no-save',
                ]
            );
            $attributesFields[0]['values'] = $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'values[new][value]',
                    'value' => '',
                    'style' => 'medium-field no-save',
                ]
            );
            $attributesFields[0]['attribute_value_ids'] = $form->getFieldHtml(
                [
                    'type'  => 'hidden',
                    'name'  => 'attribute_value_ids[new]',
                    'value' => 'new',
                    'style' => 'medium-field',
                ]
            );
        }

        $this->data['settings'] = !$this->data['settings'] ? [] : $this->data['settings'];

        $this->data['form']['settings_fields'] = [
            'extensions' => $form->getFieldHtml(
                [
                    'type'     => 'input',
                    'name'     => 'settings[extensions]',
                    'value'    => $this->data['settings']['extensions'] ?? 'jpeg,jpg,avif,png,gif,webp',
                    'style'    => 'no-save',
                    'required' => true,
                ]
            ),
            'min_size'   => $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'settings[min_size]',
                    'value' => $this->data['settings']['min_size'] ?? '',
                    'style' => 'small-field no-save',
                ]
            ),
            'max_size'   => $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'settings[max_size]',
                    'value' => $this->data['settings']['max_size'] ?? '',
                    'style' => 'small-field no-save',
                ]
            ),
            'directory'  => $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'settings[directory]',
                    'value' => $this->data['settings']['directory'] ?? '',
                    'style' => 'no-save',
                ]
            ),
        ];
        $this->data['entry_upload_dir'] = $this->language->getAndReplace(
                      'entry_upload_dir',
            replaces: 'admin/system/uploads/'
        );
        $this->data['form']['attribute_values'] = $attributesFields;
        $this->view->batchAssign($this->data);

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
        /** @see public_html/admin/view/default/template/responses/catalog/global_attribute_product_option_subform.tpl */
        $this->processTemplate('responses/catalog/global_attribute_product_option_subform.tpl');
    }

    /**
     * method that returns part of an attribute form for download attribute
     *
     * @param array $params
     *
     * @throws AException
     * @internal param array $param
     *
     */
    public function getDownloadAttributeSubform($params = [])
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        $this->data = array_merge($this->data, $params['data']);

        unset($this->data['form']['fields']); // remove form fields that do not need here

        $this->data['elements_with_options'] = HtmlElementFactory::getElementsWithOptions();

        $results = HtmlElementFactory::getAvailableElements();
        $elementTypes = ['' => $this->language->get('text_select')];
        foreach ($results as $key => $type) {
            // allowed field types
            if (in_array($key, AAttribute_Manager::$allowedDownloadAttributeFieldTypes)) {
                $elementTypes[$key] = $type['type'];
            }
        }

        $form = $params['aform'];
        $attrManager = $params['attribute_manager'];

        $this->data['form']['fields']['element_type'] = $form->getFieldHtml(
            [
                'type'     => 'selectbox',
                'name'     => 'element_type',
                'value'    => $this->data['element_type'],
                'required' => true,
                'options'  => $elementTypes,
            ]
        );
        $this->data['form']['fields']['sort_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'sort_order',
                'value' => $this->data['sort_order'],
                'style' => 'small-field',
            ]
        );
        $this->data['form']['fields']['show_to_customer'] = $form->getFieldHtml(
            [
                'type'    => 'checkbox',
                'name'    => 'settings[show_to_customer]',
                'value'   => 1,
                'checked' => ($this->data['settings'] && $this->data['settings']['show_to_customer']),
                'style'   => 'btn_switch',
            ]
        );

        $attributesFields = [];
        //Build attribute values part of the form
        $attributeId = (int) $this->request->get['attribute_id'];
        if ($attributeId) {
            $this->data['child_count'] = $attrManager->totalChildren($attributeId);
            if ($this->data['child_count'] > 0) {
                $children_attr = $attrManager->getAttributes([], 0, $attributeId);
                foreach ($children_attr as $attr) {
                    $this->data['children'][] = [
                        'name' => $attr['name'],
                        'link' => $this->html->getSecureURL(
                            'catalog/attribute/update', '&attribute_id=' . $attr['attribute_id']
                        ),
                    ];
                }
            }

            $attributeValues = $attrManager->getAttributeValues($attributeId);
            foreach ($attributeValues as $attrValueData) {
                $attrValueId = $attrValueData['attribute_value_id'];
                $attributesFields[$attrValueId]['sort_order'] = $form->getFieldHtml(
                    [
                        'type'  => 'input',
                        'name'  => 'values[' . $attrValueId . '][sort_order]',
                        'value' => $attrValueData['sort_order'],
                        'style' => 'small-field',
                    ]
                );
                $attributesFields[$attrValueId]['values'] = $form->getFieldHtml(
                    [
                        'type'  => 'input',
                        'name'  => 'values[' . $attrValueId . '][value]',
                        'value' => $attrValueData['value'],
                        'style' => 'medium-field',
                    ]
                );
                $attributesFields[$attrValueId]['attribute_value_ids'] = $form->getFieldHtml(
                    [
                        'type'  => 'hidden',
                        'name'  => 'attribute_value_ids[' . $attrValueId . ']',
                        'value' => $attrValueId,
                        'style' => 'medium-field',
                    ]
                );
            }
        }
        if (!$attributesFields) {
            $attributesFields[0]['sort_order'] = $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'values[new][sort_order]',
                    'value' => '',
                    'style' => 'small-field no-save',
                ]
            );
            $attributesFields[0]['values'] = $form->getFieldHtml(
                [
                    'type'  => 'input',
                    'name'  => 'values[new][value]',
                    'value' => '',
                    'style' => 'medium-field no-save',
                ]
            );
            $attributesFields[0]['attribute_value_ids'] = $form->getFieldHtml(
                [
                    'type'  => 'hidden',
                    'name'  => 'attribute_value_ids[new]',
                    'value' => 'new',
                    'style' => 'medium-field',
                ]
            );
        }

        $this->data['form']['attribute_values'] = $attributesFields;
        $this->view->batchAssign($this->data);

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
        /** @see public_html/admin/view/default/template/responses/catalog/global_attribute_download_subform.tpl */
        $this->processTemplate('responses/catalog/global_attribute_download_subform.tpl');
    }
}
