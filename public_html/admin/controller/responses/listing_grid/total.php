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

class ControllerResponsesListingGridTotal extends AController
{
    public function main()
    {

        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);
        
        $this->loadLanguage('extension/total');
        /** @var ModelSettingSetting $sMdl */
        $sMdl = $this->loadModel('setting/setting');
        $page = (int)$this->request->post['page'] ?: 1;
        $limit = (int)$this->request->post['rows'] ?: 20; // get how many rows we want to have into the grid
        $sidx = $this->request->post['sidx']; // get index row - i.e. user click to sort
        $sord = $this->request->post['sord']; // get the direction
        $storeId = (int)$this->session->data['current_store_id'];

        $ext = $this->extensions->getExtensionsList(
            [
                'filter' => 'total',
                'store_id' => $storeId
            ]
        );
        $extensions = $settings = [];
        if ($ext->rows) {
            foreach ($ext->rows as $row) {
                $extensionTextId = $row['key'];
                $settings[$extensionTextId] = $sMdl->getSetting($extensionTextId, $storeId);
                $language_rt = $config_controller = '';
                // for total-extensions inside engine
                $cPath = 'controller' . DS . 'pages' . DS . 'total' . DS . $extensionTextId . '.php';
                if (is_file(DIR_APP_SECTION . $cPath)) {
                    $config_controller = $language_rt = 'total/' . $extensionTextId;
                } else {
                    // looking for config controller into parent extension.
                    //That Controller must to have filename equal child extension text id
                    $parents = $this->extension_manager->getParentsExtensionTextId($extensionTextId);
                    if ($parents) {
                        foreach ($parents as $parent) {
                            if (!$parent['status']) {
                                continue;
                            }
                            if (is_file(DIR_EXT . $parent['key'] . DS . 'admin' . DS . $cPath)) {
                                $config_controller = 'total/' . $extensionTextId;
                                $language_rt = $parent['key'] . '/' . $parent['key'];
                                break;
                            }
                        }
                    }
                }
                if ($config_controller) {
                    $extensions[$extensionTextId] = [
                        'extension_txt_id'  => $extensionTextId,
                        'config_controller' => $config_controller,
                        'language_rt'       => $language_rt,
                    ];
                }
            }
        }

        //looking for uninstalled engine's total-extensions
        $files = glob(DIR_APP_SECTION . 'controller' . DS . 'pages' . DS . 'total' . DS . '*.php');
        if ($files) {
            foreach ($files as $file) {
                $id = basename($file, '.php');
                if (!array_key_exists($id, $extensions)) {
                    $settings[$id] = $sMdl->getSetting($id, $storeId);
                    $extensions[$id] = [
                        'extension_txt_id'  => $id,
                        'config_controller' => 'total/' . $id,
                        'language_rt'       => 'total/' . $id,
                    ];
                }
            }
        }

        $items = [];
        if ($extensions) {
            $readOnly = [
                'balance' => 999,
                'total'   => 1000
            ];
            
            foreach ($extensions as $extension) {
                $extensionTextId = $extension['extension_txt_id'];
                $this->loadLanguage($extension['language_rt']);
                if (in_array($extensionTextId, array_keys($readOnly))) {
                    $sort_order = $calc_order = $readOnly[$extensionTextId];
                    $readonly = true;
                    if (($settings[$extensionTextId][$extensionTextId . '_sort_order'] ?? null) != $sort_order) {
                        $sMdl->editSetting(
                            $extensionTextId,
                            [
                                $extensionTextId . '_sort_order'        => $sort_order,
                                $extensionTextId . '_calculation_order' => $sort_order
                            ],
                            $storeId
                        );
                    }
                } else {
                    $sort_order = (int)($settings[$extensionTextId][$extensionTextId . '_sort_order'] ?? 0);
                    $calc_order = (int)($settings[$extensionTextId][$extensionTextId . '_calculation_order'] ?? 0);
                    $readonly = false;
                }

                $items[] = [
                    'id'                => $extensionTextId,
                    'name'              => $this->language->get('total_name'),
                    'status'            => (int)($settings[$extensionTextId][$extensionTextId . '_status'] ?? 0),
                    'sort_order'        => $sort_order,
                    'calculation_order' => $calc_order,
                    'action'            => $this->html->getSecureURL($extension['config_controller']),
                    'readonly'          => $readonly,
                ];
            }
        }

        //sort
        $allowedSort = [
            'name',
            'status',
            'sort_order',
            'calculation_order'
        ];

        $allowedDirection = [
            SORT_ASC  => 'asc',
            SORT_DESC => 'desc'
        ];

        if (!in_array($sidx, $allowedSort)) {
            $sidx = $allowedSort[0];
        }
        if (!in_array($sord, $allowedDirection)) {
            $sord = SORT_ASC;
        } else {
            $sord = array_search($sord, $allowedDirection);
        }

        $sort = [];
        foreach ($items as $item) {
            $sort[] = $item[$sidx];
        }

        array_multisort($sort, $sord, $items);

        $total = count($items);
        if ($total > 0) {
            $total_pages = ceil($total / $limit);
        } else {
            $total_pages = 0;
        }

        $response = new stdClass();
        $response->page = $page;
        $response->total = $total_pages;
        $response->records = $total;

        $response->userdata = new stdClass();
        $response->userdata->rt = [];
        $response->userdata->classes = [];

        $results = array_slice($items, ($page - 1) * $limit, $limit);

        $i = 0;
        foreach ($results as $result) {
            $id = $result['id'];
            $response->userdata->rt[$id] = $result['action'];
            if (in_array($id, ['sub_total', 'total'])) {
                $status = '';
            } else {
                $status = $this->html->buildCheckbox(
                    [
                        'name'  => $id . '[' . $id . '_status]',
                        'value' => $result['status'],
                        'style' => 'btn_switch',
                    ]
                );
            }
            $sort = $this->html->buildInput(
                [
                    'name'  => $id . '[' . $id . '_sort_order]',
                    'value' => $result['sort_order'],
                    'attr'  => $result['readonly'] ? 'readonly' : '',
                ]
            );

            $calc = $this->html->buildInput(
                [
                    'name'  => $id . '[' . $id . '_calculation_order]',
                    'value' => $result['calculation_order'],
                    'attr'  => $result['readonly'] ? 'readonly' : '',
                ]
            );

            $response->rows[$i]['id'] = $id;
            $response->rows[$i]['cell'] = [
                $result['name'],
                $status,
                ($result['status'] ? $sort : ''),
                ($result['status'] ? $calc : ''),
            ];
            $i++;
        }
        $this->data['response'] = $response;

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
        $this->load->library('json');
        $this->response->setOutput(AJson::encode($this->data['response']));
    }

    /**
     * update only one field
     *
     * @return void
     * @throws AException
     */
    public function update_field()
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);
        $storeId = (int)$this->session->data['current_store_id'];
        $this->loadLanguage('extension/total');
        $ids = [];
        if (isset($this->request->get['id'])) {
            $ids[] = preformatTextID((string)$this->request->get['id']);
        } else {
            $ids = array_filter(
                array_map(
                    fn($k) => preformatTextID((string)$k),
                    array_keys($this->request->post)
                )
            );
        }
        if (!$ids) {
            return;
        }

        if (!$this->user->canModify('listing_grid/total')) {
            $error = new AError('');
            $error->toJSONResponse(
                'NO_PERMISSIONS_402',
                [
                    'error_text'  => $this->language->getAndReplace('error_permission_modify', replaces: 'listing_grid/total'),
                    'reset_value' => true,
                ]
            );
        }
        foreach ($ids as $id) {
            if (!$this->user->canModify('total/' . $id)) {
                $error = new AError('');
                $error->toJSONResponse(
                    'NO_PERMISSIONS_402',
                    [
                        'error_text'  => $this->language->getAndReplace('error_permission_modify', replaces: 'total/' . $id),
                        'reset_value' => true,
                    ]
                );
            }
        }

        /** @var ModelSettingSetting $mdl */
        $mdl = $this->loadModel('setting/setting');

        if (isset($this->request->get['id'])) {
            //request sent from edit form. ID in url
            $mdl->editSetting(current($ids), $this->request->post, $storeId);
        } else {
            //request sent from jGrid. ID is key of array
            foreach ($this->request->post as $group => $values) {
                $group = preformatTextID((string)$group);
                if (!$group || !is_array($values)) {
                    continue;
                }
                $mdl->editSetting($group, $values, $storeId);
            }
        }

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
    }

}
