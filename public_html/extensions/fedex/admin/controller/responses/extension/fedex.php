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
if (!IS_ADMIN || !defined('DIR_CORE')) {
    header('Location: static_pages/');
}

class ControllerResponsesExtensionFedex extends AController
{
    public function test()
    {
        $this->loadLanguage('fedex/fedex');
        $this->loadModel('setting/setting');
        $cfg = $this->model_setting_setting->getSetting('fedex', (int)$this->session->data['current_store_id']);

        $json = ['error' => false, 'message' => ''];
        $testMode = !empty($cfg['fedex_test']) ? 'ON' : 'OFF';
        foreach (['fedex_key', 'fedex_password', 'fedex_account', 'fedex_zip', 'fedex_country'] as $fld) {
            if (empty($cfg[$fld])) {
                $json = [
                    'error'   => true,
                    'message' => 'Error: Please fill and save all required fields and try again.',
                ];
                break;
            }
        }
        if (!$json['error']) {
            foreach (['fedex_country', 'fedex_state'] as $fld) {
                if (strlen((string)$cfg[$fld]) > 2) {
                    $json = [
                        'error'   => true,
                        'message' => 'Error: Please check "State" and "Country" settings values. '
                            .'It must be two-letters code. ( '.$cfg[$fld].' )',
                    ];
                    break;
                }
            }
        }

        if (!$json['error']) {
            // rate a 1 lb package shipped to the store's own address
            $address = [
                'address_1'  => $cfg['fedex_address'],
                'city'       => $cfg['fedex_city'],
                'zone_code'  => $cfg['fedex_state'],
                'postcode'   => $cfg['fedex_zip'],
                'iso_code_2' => $cfg['fedex_country'],
            ];
            try {
                require_once DIR_EXT.'fedex'.DS.'core'.DS.'lib'.DS.'client.php';
                $client = new FedexRestClient($cfg);
                $client->rates($address, [1.0]);
                $json['message'] = $this->language->get('text_connection_success');
            } catch (Throwable $e) {
                $this->log->write('Fedex REST test error: '.$e->getMessage());
                $json = [
                    'error'   => true,
                    'message' => $e->getMessage()."\n"
                        .'Please check your API Credentials and try again.'."\n"
                        .'Also please note that Test mode is '.$testMode.'!',
                ];
            }
        }

        $this->load->library('json');
        $this->response->setOutput(AJson::encode($json));
    }
}
