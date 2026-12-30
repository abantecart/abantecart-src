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
if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

class ControllerResponsesExtensionBannerManager extends AController
{

    public function main()
    {
        //default controller function to register view or click
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        $banner_id = (int)$this->request->get['banner_id'];
        //type of registered activity 1 = view and 2 = click
        $type = (int)$this->request->get['type'];

        if ($banner_id) {
            /** @var ModelExtensionBannerManager $mdl */
            $mdl = $this->loadModel('extension/banner_manager');
            $mdl->writeBannerStat($banner_id, $type);
        }

        $output = [];
        $output['success'] = 'OK';
        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);

        $this->load->library('json');
        $this->response->setOutput(AJson::encode($output));
    }

    public function click()
    {
        //controller function to register click and redirect
        //NOTE: Work only for banners with target_url
        //For security reason, do not allow URL as parameter for this redirect
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        $banner_id = (int)$this->request->get['banner_id'];
        $url = INDEX_FILE;
        //register click
        if ($banner_id) {
            /** @var ModelExtensionBannerManager $mdl */
            $mdl = $this->loadModel('extension/banner_manager');
            $banner = $mdl->getBanner($banner_id);
            $url = $banner['target_url'];
            if (empty($url) || $url[0] == '#') {
                $url = INDEX_FILE.$url;
            }
            $mdl->writeBannerStat($banner_id, 2);
        }
        redirect($url);

        //update controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
    }
}
