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

/**
 * Class ADownload - class to manage downloads
 *
 * @property ADB $db
 * @property ALanguageManager $language
 * @property ACustomer $customer
 * @property AConfig $config
 * @property ALog $log
 * @property ALoader $load
 * @property ExtensionsAPI $extensions
 * @property ARequest $request
 * @property AOrderStatus $order_status
 */
class ADownload
{

    public $errors = [];

    /**
     * @var registry - access to application registry
     */
    protected $registry;

    public function __construct()
    {
        $this->registry = Registry::getInstance();
        $this->errors = [];
    }

    /**
     * @param  $key - key to load data from registry
     *
     * @return mixed  - data from registry
     */
    public function __get($key)
    {
        return $this->registry->get($key);
    }

    /**
     * @param int $productId
     * @param int|null $languageId
     *
     * @return array
     * @throws AException
     */
    public function getDownloadsBeforeOrder($productId, ?int $languageId = 0)
    {
        if (!(int) $productId) {
            return [];
        }
        if (!$languageId) {
            if (IS_ADMIN === true) {
                $languageId = $this->language->getContentLanguageID();
            } else {
                $languageId = $this->language->getLanguageID();
            }
        }

        $result = $this->db->query(
            "SELECT d.*, dd.*, ptd.*
            FROM " . $this->db->table('downloads') . " d
            RIGHT JOIN " . $this->db->table('products_to_downloads') . " ptd 
                ON ptd.download_id = d.download_id
            LEFT JOIN " . $this->db->table('download_descriptions') . " dd 
                ON (d.download_id = dd.download_id AND dd.language_id = '" . $languageId . "')
            WHERE ptd.product_id='" . (int) $productId . "'
                AND d.activate='before_order'
                AND d.status>0"
        );
        return $result->rows;
    }

    /**
     * @param int $downloadId
     *
     * @return array
     * @throws AException
     */
    public function getDownloadInfo($downloadId)
    {
        if (!(int) $downloadId) {
            return [];
        }
        if (IS_ADMIN === true) {
            $languageId = $this->language->getContentLanguageID();
        } else {
            $languageId = $this->language->getLanguageID();
        }

        $result = $this->db->query(
            "SELECT dd.*, d.*
            FROM " . $this->db->table('downloads') . " d
            LEFT JOIN " . $this->db->table('download_descriptions') . " dd
                ON (d.download_id = dd.download_id AND dd.language_id = '" . $languageId . "')
            WHERE d.download_id='" . (int) $downloadId . "'"
        );
        return $result->row;
    }

    /**
     * Method returns order download info selected by order_download_id
     *
     * @param int $orderDownloadId
     * @param int|string $languageId (optional)
     *
     * @return array
     * @throws AException
     */
    public function getOrderDownloadInfo($orderDownloadId, $languageId = '')
    {
        if (!(int) $orderDownloadId) {
            return [];
        }
        if (!$languageId) {
            if (IS_ADMIN === true) {
                $languageId = $this->language->getContentLanguageID();
            } else {
                $languageId = $this->language->getLanguageID();
            }
        }

        $result = $this->db->query(
            "SELECT dd.*, d.*, od.*, o.order_status_id
            FROM " . $this->db->table('order_downloads') . " od
            LEFT JOIN " . $this->db->table('orders') . " o 
                ON o.order_id = od.order_id
            LEFT JOIN " . $this->db->table('downloads') . " d 
                ON od.download_id = d.download_id
            LEFT JOIN " . $this->db->table('download_descriptions') . " dd 
                ON d.download_id = dd.download_id AND dd.language_id = '" . $languageId . "'
            WHERE od.order_download_id='" . (int) $orderDownloadId . "'"
        );
        return $result->row;
    }

    /**
     * Method returns list of downloads that will be appended to order
     *
     * @param int $productId
     *
     * @return array
     * @throws AException
     */
    public function getProductOrderDownloads($productId)
    {
        if (!(int) $productId) {
            return [];
        }

        if (IS_ADMIN === true) {
            $language_id = $this->language->getContentLanguageID();
        } else {
            $language_id = $this->language->getLanguageID();
        }

        $query = $this->db->query(
            "SELECT dd.*, d.*, p2d.*
            FROM " . $this->db->table("products_to_downloads") . " p2d
            INNER JOIN " . $this->db->table("downloads") . " d 
                ON (p2d.download_id = d.download_id)
            LEFT JOIN " . $this->db->table("download_descriptions") . " dd
                ON (d.download_id = dd.download_id
                    AND dd.language_id = '" . (int) $language_id . "')
            WHERE p2d.product_id = '" . (int) $productId . "'
                AND d.status=1 AND d.activate<>'before_order' "
        );
        return $query->rows;
    }

    /**
     * Method to add/update download in order
     * Method returns list of downloads that will be appended to order
     *
     * @param (int) $orderProductId
     * @param (int) $orderId
     * @param array $download
     *
     * @return array (added/updated ids)
     * @throws AException
     */
    public function addUpdateOrderDownload($orderProductId, $orderId, $download = [])
    {
        if (!(int) $orderProductId || !(int) $orderId || !(int) $download['download_id']) {
            return [];
        }

        if ($download['activate'] != 'order_status') {
            $download['activate_order_status_id'] = 0;
        }
        if ($download['activate'] == 'before_order') {
            $download['max_downloads'] = '';
            $download['expire_days'] = '';
        }

        //check if we have download yet
        $check = $this->db->query(
            "SELECT od.order_download_id
            FROM " . $this->db->table('order_downloads') . " od
            WHERE od.order_id='" . (int) $orderId . "'
                    AND od.order_product_id='" . (int) $orderProductId . "' 
                    AND od.download_id='" . (int) $download['download_id'] . "'"
        );
        if ($check->num_rows) {
            //need to update
            $return = [];
            //loop because we can have multiple records
            foreach ($check->rows as $row) {
                $return[] = $this->updateProductDownloadToOrder($row['order_download_id'], $download);
            }
            return $return;
        } else {
            //create new
            return [$this->addProductDownloadToOrder($orderProductId, $orderId, $download)];
        }
    }

    /**
     * Method to update download to the order
     *
     * @param (int) $orderDownloadId
     * @param array $download
     *
     * @return int (added id)
     * @throws AException
     */
    public function updateProductDownloadToOrder($orderDownloadId, $download = [])
    {
        if (!(int) $orderDownloadId || empty($download)) {
            return false;
        }
        if ((int) $download['expire_days']) {
            $expire = "(NOW() + INTERVAL " . (int) $download['expire_days'] . " DAY)";
        } else {
            $expire = 'NULL';
        }
        $activateOrderStatusId = is_serialized($download['activate_order_status_id'])
            ? $download['activate_order_status_id']
            : serialize($download['activate_order_status_id']);
        $this->db->query(
            "UPDATE " . $this->db->table("order_downloads") . "
            SET name = '" . $this->db->escape($download['name']) . "',
                filename = '" . $this->db->escape($download['filename']) . "',
                mask = '" . $this->db->escape($download['mask']) . "',
                remaining_count = " . $this->db->intOrNull($download['max_downloads']) . ",
                status = '" . (int) $download['status'] . "',
                activate_order_status_id = '" . $this->db->escape($activateOrderStatusId) . "',
                expire_date = " . $expire . ",
                attributes_data = '" . $this->db->escape($download['attributes_data']) . "',
                date_modified = NOW()
            WHERE order_download_id = '" . (int) $orderDownloadId . "'"
        );

        return $orderDownloadId;
    }

    /**
     * Method to add download to the order
     *
     * @param int $orderProductId
     * @param int $orderId
     * @param array $download
     *
     * @return int (added id)
     * @throws AException
     */
    public function addProductDownloadToOrder($orderProductId, $orderId, $download = [])
    {
        if (!(int) $orderProductId || !(int) $orderId) {
            return false;
        }
        if ((int) $download['expire_days']) {
            $expire = "(NOW() + INTERVAL " . (int) $download['expire_days'] . " DAY)";
        } else {
            $expire = 'NULL';
        }
        $activateOrderStatusId = is_serialized($download['activate_order_status_id'])
            ? $download['activate_order_status_id']
            : serialize($download['activate_order_status_id']);
        $this->db->query(
            "INSERT INTO " . $this->db->table("order_downloads") . "
            SET order_id = '" . (int) $orderId . "',
                order_product_id = '" . (int) $orderProductId . "',
                download_id = '" . (int) $download['download_id'] . "',
                name = '" . $this->db->escape($download['name']) . "',
                filename = '" . $this->db->escape($download['filename']) . "',
                mask = '" . $this->db->escape($download['mask']) . "',
                remaining_count = " . $this->db->intOrNull($download['max_downloads']) . ",
                status = '" . (int) $download['status'] . "',
                activate_order_status_id = '" . $this->db->escape($activateOrderStatusId) . "',
                expire_date = " . $expire . ",
                attributes_data = '" . $this->db->escape($download['attributes_data']) . "',
                date_modified = NOW(),
                date_added = NOW()"
        );

        return $this->db->getLastId();
    }

    /**
     * @param int $downloadId
     * @param string $mode - can be "full" - all download attributes (with empty values too),
     *                     "to_customer" - download attributes with values that allowed to display for customers,
     *                     "to_display"  - all download attributes with values
     *
     * @return array
     * @throws AException
     */
    public function getDownloadAttributesValues($downloadId, $mode = 'full')
    {
        if (!(int) $downloadId) {
            return [];
        }
        $output = [];
        $attr = new AAttribute('download_attribute');
        $attributes = $attr->getAttributes();

        $ids = [];
        foreach ($attributes as &$attribute) {
            if ($mode == 'to_customer') {
                $attribute['settings'] = unserialize($attribute['settings']);
                if (!$attribute['settings']['show_to_customer']) {
                    continue;
                }
            }
            $ids[] = (int) $attribute['attribute_id'];
            $attribute['attribute_values'] = $attr->getAttributeValues($attribute['attribute_id']);
        }
        unset($attribute);

        if ($ids) {
            $result = $this->db->query(
                "SELECT dav.attribute_id, dav.attribute_value_ids as value
                FROM " . $this->db->table('download_attribute_values') . " dav
                LEFT JOIN " . $this->db->table('global_attributes') . " ga
                    ON ga.attribute_id = dav.attribute_id
                WHERE dav.attribute_id IN (" . implode(',', $ids) . ") 
                    AND dav.download_id = '" . $downloadId . "'
                ORDER BY ga.sort_order ASC"
            );

            $attributesWithOptions = HtmlElementFactory::getElementsWithOptions();
            foreach ($result->rows as $attrData) {
                if (!in_array($attrData['attribute_id'], $ids)) {
                    continue;
                }
                $attrData['value'] = unserialize($attrData['value']);
                if (in_array($attributes[$attrData['attribute_id']]['element_type'], $attributesWithOptions)) {
                    foreach ($attributes[$attrData['attribute_id']]['attribute_values'] as $values) {
                        if ((is_array($attrData['value'])
                            && in_array(
                                $values['attribute_value_id'], $attrData['value']
                            ))) {
                            // do not include empty value for display for customer
                            if (!$attrData['value'] && in_array($mode, ['to_customer', 'to_display'])) {
                                continue;
                            }
                            $output[$attributes[$attrData['attribute_id']]['name']][] = $values['value'];
                        } elseif (!is_array($attrData['value'])
                            && $values['attribute_value_id'] == $attrData['value']) {
                            // do not include empty value for display for customer
                            if (!$attrData['value'] && in_array($mode, ['to_customer', 'to_display'])) {
                                continue;
                            }
                            $output[$attributes[$attrData['attribute_id']]['name']] = $values['value'];
                        }
                    }
                } else {
                    // do not include empty value for display for customer or admin display
                    if (!has_value($attrData['value']) && in_array($mode, ['to_customer', 'to_display'])) {
                        continue;
                    }
                    $output[$attributes[$attrData['attribute_id']]['name']] = $attrData['value'];
                    // for checkbox value show text yes or no
                    if ($attributes[$attrData['attribute_id']]['element_type'] == 'C') {
                        $output[$attributes[$attrData['attribute_id']]['name']] =
                            $attrData['value'] ? $this->language->get('text_yes') : $this->language->get('text_no');
                    }
                }
            }
        }
        return $output;
    }

    /**
     * @param int $downloadId
     *
     * @return array
     * @throws AException
     */
    public function getDownloadAttributesValuesForCustomer($downloadId)
    {
        return $this->getDownloadAttributesValues($downloadId, 'to_customer');
    }

    /**
     * @param int $downloadId
     *
     * @return array
     * @throws AException
     */
    public function getDownloadAttributesValuesForDisplay($downloadId)
    {
        return $this->getDownloadAttributesValues($downloadId, 'to_display');
    }

    /**
     * @param array $downloadData
     *
     * @return false|void
     * @throws AException
     */
    public function sendDownload(array $downloadData = [])
    {
        // do checks
        if (!$downloadData || !$this->isFileAvailable($downloadData['filename'])) {
            $error_text = 'Unable to download file ' . DIR_RESOURCE . $downloadData['filename']
                . '! File is unavailable. Please check permissions.';
            $err = new AError($error_text);
            $err->toDebug()->toLog();
            return false;
        }
        //file of the order must be allowed by order status, activation and limits. Same check as for download button
        if ((int) $downloadData['order_download_id'] && $this->getTextStatusForOrderDownload($downloadData)) {
            return false;
        }
        if ($downloadData['remaining_count'] != '' && $downloadData['remaining_count'] < 1) {
            return false;
        }
        if ($downloadData['expire_date'] != '' && dateISO2Int($downloadData['expire_date']) < time()) {
            return false;
        }

        $file = DIR_RESOURCE . str_replace('/', DS, $downloadData['filename']);
        if (is_numeric($downloadData['filename'])) {
            $rl = new AResource('download');
            $resource = $rl->getResource($downloadData['filename']);
            if ($resource && $resource['resource_path']) {
                $file = DIR_RESOURCE . $rl->getTypeDir() . str_replace('/', DS, $resource['resource_path']);
            }
        }
        $mask = basename($downloadData['mask']);
        $mask = mb_convert_encoding($mask, 'UTF-8', 'UTF-8');
        $mask = preg_replace('/[^0-9A-z_.\-]/', '', $mask);
        //is mask filename contains only non-latin chars
        if (pathinfo($mask, PATHINFO_FILENAME) == '' || !$mask) {
            $mask = basename($file);
        }

        $mime = getMimeType($file);
        $encoding = 'binary';
        if (!headers_sent()) {
            if (file_exists($file)) {
                $file_handler = fopen($file, "rb");
                $filesize = filesize($file);
                header('Pragma: public');
                header('Expires: 0');
                header('Content-Description: File Transfer');
                header('Content-Type: ' . $mime);
                header('Content-Transfer-Encoding: ' . $encoding);
                header('Content-Disposition: attachment; filename=' . $mask);
                header('Content-Length: ' . $filesize);
                ob_end_clean();
                $bytes_sent = 0;
                $order_download_history_id = 'NULL';
                while (!feof($file_handler)) {// if we haven't got to the End Of File
                    print(fread($file_handler, 1024 * 8));//read 8k from the file and send to the user
                    flush();//force the previous line to send its info
                    if (connection_status() != 0) {//check the connection, if it has ended...
                        fclose($file_handler);
                        exit();
                    } else {
                        $bytes_sent += 1024 * 8;
                        $prc = round($bytes_sent * 100 / $filesize, 0);
                        $prc = min($prc, 100);
                        //do insert or update
                        $sql = "INSERT INTO " . $this->db->table('order_downloads_history') . "
                                (order_download_history_id,
                                 order_download_id,
                                 order_id,
                                 order_product_id,
                                 filename,
                                 mask,
                                 download_id,
                                 download_percent,
                                 `time`)
                        VALUES (" . $order_download_history_id . ",
                                '" . (int) $downloadData['order_download_id'] . "',
                                '" . (int) $downloadData['order_id'] . "',
                                '" . (int) $downloadData['order_product_id'] . "',
                                '" . $this->db->escape($downloadData['filename']) . "',
                                '" . $this->db->escape($downloadData['mask']) . "',
                                '" . $downloadData['download_id'] . "',
                                '" . $prc . "',
                                NOW())
                        ON DUPLICATE KEY UPDATE download_percent = '" . $prc . "'";

                        $this->db->query($sql);
                        if ($order_download_history_id == 'NULL') {
                            $order_download_history_id = $this->db->getLastId();
                        }
                    }
                }
                fclose($file_handler);
            } else {
                throw new AException(AC_ERR_LOAD, 'Error: Could not find file ' . $file . '!');
            }
        } else {
            exit('Error: Headers already sent out!');
        }

        if ($downloadData['remaining_count'] != '') { //if count is not NULL (unlimited)
            $this->updateRemaining($this->request->get['order_download_id']);
        }

        //init controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
        exit;
    }

    /**
     * @param int $orderDownloadId
     *
     * @throws AException
     */
    public function updateRemaining($orderDownloadId)
    {
        $this->db->query(
            "UPDATE " . $this->db->table("order_downloads") . "
            SET remaining_count = (remaining_count - 1)
            WHERE order_download_id = '" . (int) $orderDownloadId . "'"
        );
    }

    /**
     * @param int $start
     * @param int $limit
     *
     * @return array
     * @throws AException
     */
    public function getCustomerDownloads($start = 0, $limit = 0)
    {
        $customerId = (int) $this->customer->getId();
        if (!$customerId) {
            return [];
        }
        $start = $start < 0 ? 0 : (int) $start;

        $sql = "SELECT o.order_id,
                      o.order_status_id,
                      od.download_id,
                      od.status,
                      od.date_added,
                      od.order_download_id,
                      d.activate,
                      od.activate_order_status_id,
                      od.name,
                      od.filename,
                      od.mask,
                      od.remaining_count,
                      od.expire_date,
                      op.product_id
               FROM " . $this->db->table("order_downloads") . " od
               LEFT JOIN " . $this->db->table("orders") . " o 
                    ON (od.order_id = o.order_id)
               LEFT JOIN " . $this->db->table("downloads") . " d 
                    ON (d.download_id = od.download_id)
               LEFT JOIN " . $this->db->table("order_products") . " op 
                    ON (op.order_product_id = od.order_product_id)
               WHERE o.customer_id = '" . $customerId . "'
               ORDER BY  o.date_added DESC, od.sort_order ASC ";
        if ($limit) {
            $sql .= "LIMIT " . (int) $start . "," . (int) $limit;
        }

        $query = $this->db->query($sql);
        return array_column($query->rows, null, 'order_download_id');
    }

    /**
     * @param int $orderId
     * @param int $customerId
     *
     * @return array
     * @throws AException
     */
    public function getCustomerOrderDownloads($orderId, $customerId)
    {
        $customerId = (int) $customerId;
        $orderId = (int) $orderId;
        if (!$orderId) {
            return [];
        }
        $sql = "SELECT o.order_id,
                      o.order_status_id,
                      od.download_id,
                      od.status,
                      od.date_added,
                      od.order_download_id,
                      d.activate,
                      od.activate_order_status_id,
                      od.name,
                      od.filename,
                      od.mask,
                      od.remaining_count,
                      od.expire_date,
                      op.product_id,
                      o.email
               FROM " . $this->db->table("order_downloads") . " od
               INNER JOIN " . $this->db->table("orders") . " o 
                    ON (od.order_id = o.order_id)
               LEFT JOIN " . $this->db->table("downloads") . " d 
                    ON (d.download_id = od.download_id)
               LEFT JOIN " . $this->db->table("order_products") . " op 
                    ON (op.order_product_id = od.order_product_id)
               WHERE o.order_id = '" . $orderId . "'
               " . ($customerId ? " AND o.customer_id = '" . $customerId . "'" : "") . "
               ORDER BY  o.date_added DESC, od.sort_order ASC ";

        $query = $this->db->query($sql);
        return array_column($query->rows, null, 'order_download_id');
    }

    /**
     * @return int
     * @throws AException
     */
    public function getTotalDownloads()
    {
        return sizeof($this->getCustomerDownloads());
    }

    /**
     * @param int $orderId
     * @param int $customerId
     *
     * @return int
     * @throws AException
     */
    public function getTotalOrderDownloads($orderId, $customerId)
    {
        return sizeof($this->getCustomerOrderDownloads($orderId, $customerId));
    }

    /**
     * @param int $orderId
     *
     * @return int
     * @throws AException
     */
    public function OrderHasDownloads(int $orderId)
    {
        $customer = (int) $this->customer->getId();
        return $this->getTotalOrderDownloads($orderId, $customer);
    }

    /**
     * @param string $resourcePath
     *
     * @return bool
     * @throws AException
     */
    public function isFileAvailable(?string $resourcePath = '')
    {
        if (!$resourcePath) {
            return false;
        }
        if (is_numeric($resourcePath)) {
            $rl = new AResource('download');
            $resource = $rl->getResource($resourcePath);
            if ($resource && $resource['resource_path']) {
                $resourcePath = $rl->getTypeDir() . str_replace('/', DS, $resource['resource_path']);
            }
        }

        if (
            !is_file(DIR_RESOURCE . $resourcePath)
            || !is_readable(DIR_RESOURCE . $resourcePath)
            || !filesize(DIR_RESOURCE . $resourcePath)
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array $downloadData
     *
     * @return string|null
     * @throws AException
     */
    public function getTextStatusForOrderDownload(array $downloadData)
    {
        $this->load->language('account/download');
        $textStatus = '';

        //order_status_id = 0 means order is not completed (not confirmed) yet
        if ($downloadData['status'] == 0 || !(int) $downloadData['order_status_id']) {
            $textStatus = $this->language->get('text_pending');
        } elseif ($downloadData['expire_date'] != '' && dateISO2Int($downloadData['expire_date']) < time()) {
            $textStatus = $this->language->get('text_expired');
        } elseif ($downloadData['remaining_count'] == '0') {
            $textStatus = $this->language->get('text_reached_limit');
        }
        $activateStatuses = unserialize($downloadData['activate_order_status_id']);
        if ($activateStatuses) {
            if (!in_array((int) $downloadData['order_status_id'], (array) $activateStatuses)) {
                $textStatus = $this->language->get('text_pending');
            }
        }
        //2. check is file exists
        $downloadData['filename'] = trim($downloadData['filename']);
        if (!$this->isFileAvailable($downloadData['filename'])) {
            $err = new AError(
                'Error: file "' . $downloadData['filename'] 
                . '" (download_id = ' . $downloadData['download_id']
                . ') of order #' . $downloadData['order_id'] . ' is unavailable for download!'
            );
            $err->toLog()->toDebug();
            $textStatus = $this->language->get('text_unavailable');
        }

        return $textStatus;
    }
}
