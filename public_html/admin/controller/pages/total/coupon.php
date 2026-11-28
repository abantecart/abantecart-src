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

class ControllerPagesTotalCoupon extends AController
{
    public $error = [];
    private $fields = ['coupon_status', 'coupon_sort_order', 'coupon_calculation_order', 'coupon_total_type'];

    public function main()
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);
        $storeId = (int) $this->session->data['current_store_id'];
        $this->document->setTitle($this->language->get('heading_title'));
        /** @var ModelSettingSetting $mdl */
        $mdl = $this->loadModel('setting/setting');

        if ($this->request->is_POST() && $this->_validate()) {
            $mdl->editSetting('coupon', $this->request->post, $storeId);
            $this->session->data['success'] = $this->language->get('text_success');
            $this->extensions->hk_ProcessData($this);
            redirect($this->html->getSecureURL('total/coupon'));
        }

        if (isset($this->error['warning'])) {
            $this->data['error_warning'] = $this->error['warning'];
        } else {
            $this->data['error_warning'] = '';
        }
        $this->data['success'] = $this->session->data['success'];
        if (isset($this->session->data['success'])) {
            unset($this->session->data['success']);
        }

        $this->document->initBreadcrumb(
            [
                'href'      => $this->html->getSecureURL('index/home'),
                'text'      => $this->language->get('text_home'),
                'separator' => false,
            ]
        );
        $this->document->addBreadcrumb(
            [
                'href'      => $this->html->getSecureURL('extension/total'),
                'text'      => $this->language->get('text_total'),
                'separator' => ' :: ',
            ]
        );
        $this->document->addBreadcrumb(
            [
                'href'      => $this->html->getSecureURL('total/coupon'),
                'text'      => $this->language->get('heading_title'),
                'separator' => ' :: ',
                'current'   => true,
            ]
        );

        $settings = $mdl->getSetting('coupon', $storeId);
        foreach ($this->fields as $f) {
            $this->data[$f] = $this->request->post[$f] ?? $settings[$f] ?? null;
        }

        $this->data ['action'] = $this->html->getSecureURL('total/coupon');
        $this->data['cancel'] = $this->html->getSecureURL('extension/total');
        $this->data ['heading_title'] = $this->language->get('text_edit') . $this->language->get('heading_title');
        $this->data ['form_title'] = $this->language->get('heading_title');
        $this->data ['update'] = $this->html->getSecureURL('listing_grid/total/update_field', '&id=coupon');

        $form = new AForm ('HS');
        $form->setForm(
            [
                'form_name' => 'editFrm',
                'update'    => $this->data ['update'],
            ]
        );

        $this->data['form']['form_open'] = $form->getFieldHtml(
            [
                'type'   => 'form',
                'name'   => 'editFrm',
                'action' => $this->data ['action'],
                'attr'   => 'data-confirm-exit="true" class="aform form-horizontal"',
            ]
        );
        $this->data['form']['submit'] = $form->getFieldHtml(
            [
                'type' => 'button',
                'name' => 'submit',
                'text' => $this->language->get('button_save'),
            ]
        );
        $this->data['form']['cancel'] = $form->getFieldHtml(
            [
                'type' => 'button',
                'name' => 'cancel',
                'text' => $this->language->get('button_cancel'),
            ]
        );

        $this->data['form']['fields']['status'] = $form->getFieldHtml(
            [
                'type'  => 'checkbox',
                'name'  => 'coupon_status',
                'value' => $this->data['coupon_status'],
                'style' => 'btn_switch status_switch',
            ]
        );
        $this->loadLanguage('extension/extensions');
        $options = [
            'discount' => $this->language->get('text_discount'),
            'total'    => $this->language->get('text_total'),
            'subtotal' => $this->language->get('text_subtotal'),
            'tax'      => $this->language->get('text_tax'),
            'shipping' => $this->language->get('text_shipping'),
            'fee'      => $this->language->get('text_fee'),
        ];
        $this->data['form']['fields']['total_type'] = $form->getFieldHtml(
            [
                'type'    => 'selectbox',
                'name'    => 'coupon_total_type',
                'options' => $options,
                'value'   => $this->data['coupon_total_type'],
            ]
        );

        $this->data['form']['fields']['sort_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'coupon_sort_order',
                'value' => $this->data['coupon_sort_order'],
                'style' => 'small-field',
            ]
        );

        $this->data['form']['fields']['calculation_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'coupon_calculation_order',
                'value' => $this->data['coupon_calculation_order'],
                'style' => 'small-field',
            ]
        );
        $this->view->assign('help_url', $this->gen_help_url('edit_coupon'));
        $this->data['list_url'] = $this->html->getSecureURL('extension/total');
        $this->view->assign('form_store_switch', $this->html->getStoreSwitcher());
        $this->view->batchAssign($this->data);
        $this->processTemplate('pages/total/form.tpl');

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
    }

    private function _validate()
    {
        if (!$this->user->canModify('total/coupon')) {
            $this->error['warning'] = $this->language->get('error_permission');
        }
        $this->extensions->hk_ValidateData($this);
        return (!$this->error);
    }
}
