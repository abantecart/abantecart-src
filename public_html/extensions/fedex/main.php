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
if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}


require_once __DIR__ . '/vendor/autoload.php';

$controllers = [
    'storefront' => [],
    'admin'      => ['responses/extension/fedex'],
];

$models = [
    'storefront' => ['extension/fedex'],
    'admin'      => [],
];

$languages = [
    'storefront' => [
        'fedex/fedex',
    ],
    'admin'      => [
        'fedex/fedex',
    ],
];

$templates = [
    'storefront' => [],
    'admin'      => ['pages/extension/fedex_settings.tpl'],
];
