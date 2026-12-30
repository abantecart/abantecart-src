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

class ControllerPagesTotalTotal extends AController
{
    public $error = [];
    protected $fields = [
        'total_sort_order',
        'total_calculation_order',
        'total_total_type',
    ];

    public function main()
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);
        $storeId = (int) $this->session->data['current_store_id'];
        $this->document->setTitle($this->language->get('heading_title'));
        /** @var ModelSettingSetting $mdl */
        $mdl = $this->loadModel('setting/setting');

        if ($this->request->is_POST() && $this->_validate()) {
            $mdl->editSetting('total', $this->request->post, $storeId);
            $this->session->data['success'] = $this->language->get('text_success');
            $this->extensions->hk_ProcessData($this);
            redirect($this->html->getSecureURL('total/total'));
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
                'href'      => $this->html->getSecureURL('total/total'),
                'text'      => $this->language->get('heading_title'),
                'separator' => ' :: ',
                'current'   => true,
            ]
        );

        $settings = $mdl->getSetting('total', $storeId);
        foreach ($this->fields as $f) {
            $this->data[$f] = $this->request->post[$f] ?? $settings[$f] ?? null;
        }

        $this->data['action'] = $this->html->getSecureURL('total/total');
        $this->data['cancel'] = $this->html->getSecureURL('extension/total');
        $this->data['heading_title'] = $this->language->get('text_edit') . $this->language->get('text_total');
        $this->data['form_title'] = $this->language->get('heading_title');
        $this->data['update'] = $this->html->getSecureURL('listing_grid/total/update_field', '&id=total');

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
                'name'  => 'total_status',
                'value' => $this->data['total_status'],
                'style' => 'btn_switch status_switch',
            ]
        );

        $this->loadLanguage('extension/extensions');
        $options = [
            'subtotal' => $this->language->get('text_subtotal'),
            'shipping' => $this->language->get('text_shipping'),
            'fee'      => $this->language->get('text_fee'),
            'discount' => $this->language->get('text_discount'),
            'total'    => $this->language->get('text_total'),
            'tax'      => $this->language->get('text_tax'),
        ];
        $this->data['form']['fields']['total_type'] = $form->getFieldHtml(
            [
                'type'    => 'selectbox',
                'name'    => 'total_type',
                'options' => $options,
                'value'   => $this->data['total_total_type'],
            ]
        );

        $this->data['form']['fields']['sort_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'total_sort_order',
                'value' => 1000,
                'attr'  => 'readonly',
            ]
        );
        $this->data['form']['fields']['calculation_order'] = $form->getFieldHtml(
            [
                'type'  => 'input',
                'name'  => 'total_calculation_order',
                'value' => 1000,
                'attr'  => 'readonly',
            ]
        );
        $this->view->assign('help_url', $this->gen_help_url('edit_total'));
        $this->data['list_url'] = $this->html->getSecureURL('extension/total');
        $this->view->assign('form_store_switch', $this->html->getStoreSwitcher());
        $this->view->batchAssign($this->data);
        $this->processTemplate('pages/total/form.tpl');

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
    }

    protected function _validate()
    {
        if (!$this->user->canModify('total/total')) {
            $this->error['warning'] = $this->language->get('error_permission');
        }

        $this->extensions->hk_ValidateData($this);

        return (!$this->error);
    }
}
