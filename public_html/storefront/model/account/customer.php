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

use ReCaptcha\ReCaptcha;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Class ModelAccountCustomer
 *
 * @property AIM $im
 * @property ACustomer $customer
 */
class ModelAccountCustomer extends Model
{
    public $error = [];

    /**
     * @param Registry $registry
     */
    public function __construct($registry)
    {
        parent::__construct($registry);
        //this list can be changed from hook beforeModelModelCheckoutOrder
        $this->data['customer_column_list'] = [
            'store_id'          => 'int',
            'loginname'         => 'string',
            'firstname'         => 'string',
            'lastname'          => 'string',
            'email'             => 'string',
            'telephone'         => 'string',
            'fax'               => 'string',
            'salt'              => 'string',
            'password'          => 'string',
            'newsletter'        => 'int',
            'customer_group_id' => 'int',
            'approved'          => 'int',
            'status'            => 'int',
            'ip'                => 'string',
            'data'              => 'serialize',
        ];
    }

    /**
     * @param array $data
     *
     * @return int
     * @throws AException|TransportExceptionInterface
     */
    public function addCustomer($data)
    {
        if (!$data) {
            return false;
        }

        $inData = $data;

        if (!(int) $data['customer_group_id']) {
            $data['customer_group_id'] = (int) $this->config->get('config_customer_group_id');
        }
        if (!isset($data['status'])) {
            // if we need to activate via email, disable status
            if ($this->config->get('config_customer_email_activation')) {
                $data['status'] = 0;
            } else {
                $data['status'] = 1;
            }
        }
        if (isset($data['approved'])) {
            $data['approved'] = (int) $data['approved'];
        } else {
            if (!$this->config->get('config_customer_approval')) {
                $data['approved'] = 1;
            }
        }

        $insertArr = [];
        if ($this->dcrypt->active) {
            $encData = $this->dcrypt->encrypt_data($data, 'customers');
        } else {
            $encData = $data;
        }

        $data['salt'] = $salt_key = genToken(8);
        $data['password'] = passwordHash($data['password'], $salt_key);
        $data['store_id'] = (int) ($data['store_id'] ?? $this->config->get('config_store_id'));

        // delete subscription accounts for given email
        $subscribers = $this->getSubscribersByEmail($encData['email']);
        foreach ($subscribers as $row) {
            $this->db->query(
                "DELETE FROM " . $this->db->table("customers") . " 
                 WHERE customer_id = '" . (int) $row['customer_id'] . "'"
            );
            $this->db->query(
                "DELETE FROM " . $this->db->table("addresses") . " 
                 WHERE customer_id = '" . (int) $row['customer_id'] . "'"
            );
        }
        //prepare data to insert into the customer table
        foreach ($this->data['customer_column_list'] as $key => $dataType) {
            if (!isset($data[$key])) {
                continue;
            }
            if ($dataType == 'int') {
                $value = (int) $data[$key];
            } elseif ($dataType == 'float') {
                $value = (float) $data[$key];
            } elseif ($dataType == 'string') {
                $value = trim($data[$key]);
            } else {
                $value = serialize($data[$key]);
            }
            $insertArr[$key] = $value;
        }
        //prepare extended fields values
        $extFields = [];
        /** @var ModelAccountAddress $addressMdl */
        $addressMdl = $this->load->model('account/address');
        $addressColumnList = array_keys($addressMdl->data['address_column_list']);

        //merge generic column list for both tables (customer + address) to avoid double saving
        $colNames = array_merge(
            array_keys($this->data['customer_column_list']),
            $addressColumnList
        );
        //service form fields and already saved columns must not get into ext_fields
        $skipKeys = array_merge(
            ['csrftoken', 'csrfinstance', 'confirm', 'agree', 'captcha', 'recaptcha'],
            $colNames
        );

        foreach ($data as $key => $value) {
            if (in_array($key, $skipKeys)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $subKey => $subValue) {
                    if (in_array($subKey, $colNames)) {
                        continue;
                    }
                    $extFields[$key][$subKey] = $subValue;
                }
            } else {
                $extFields[$key] = $value;
            }
        }

        if ($extFields) {
            $insertArr['ext_fields'] = js_encode($extFields);
        }
        //encrypt raw values first, escape them right before saving
        if ($this->dcrypt->active) {
            $insertArr = $this->dcrypt->encrypt_data($insertArr, 'customers');
            $insertArr['key_id'] = (int) $insertArr['key_id'];
        }

        $insertData = [];
        foreach ($insertArr as $k => $v) {
            $insertData[$k] = "`" . $k . "` = '" . $this->db->escape($v) . "'";
        }

        $sql = "INSERT INTO " . $this->db->table("customers") . "
                SET " . implode(', ', $insertData);
        $this->db->query($sql);
        $customer_id = $this->db->getLastId();

        //remove already saved data from a set
        foreach (array_keys($this->data['customer_column_list']) as $key) {
            if (in_array($key, $addressColumnList)) {
                continue;
            }
            unset($inData[$key]);
        }
        $inData['customer_id'] = $customer_id;
        $address_id = $addressMdl->addAddress($inData);

        $this->db->query(
            "UPDATE " . $this->db->table("customers") . "
            SET address_id = '" . (int) $address_id . "'
            WHERE customer_id = '" . $customer_id . "'"
        );

        if (!$data['approved']) {
            $language = new ALanguage($this->registry);
            $language->load($language->language_details['directory']);
            $language->load('account/create');

            $msgTextKey = $data['subscriber']
                //notify administrator of pending subscriber approval
                ? 'text_pending_subscriber_approval'
                //notify administrator of pending customer approval
                : 'text_pending_customer_approval';

            $msg_text = $language->getAndReplace(
                          $msgTextKey,
                replaces: [
                              $data['firstname'] . ' ' . $data['lastname'],
                              $customer_id,
                          ]
            );
            $msg = new AMessage();
            $msg->saveNotice($language->get('text_new_customer'), $msg_text);
        }

        //enable notification setting for newsletter via email
        if ($data['newsletter']) {
            $sql = "INSERT INTO " . $this->db->table('customer_notifications') . "
                        (customer_id, sendpoint, protocol, status, date_added)
                    VALUES
                    ('" . $customer_id . "','newsletter','email','1',NOW());";
            $this->db->query($sql);
        }

        //notify admin
        $language = new ALanguage($this->registry);
        $language->load($language->language_details['directory']);
        $language->load('common/im');
        if ($data['subscriber']) {
            $lang_key = 'im_new_subscriber_text_to_admin';
            $templateId = 'storefront_new_subscriber_admin_notify';
        } else {
            $lang_key = 'im_new_customer_text_to_admin';
            $templateId = 'storefront_new_customer_admin_notify';
        }

        // Send additional alert emails about new registered customer
        $emails = array_unique(
            array_map(
                'trim',
                explode(',', $this->config->get('config_alert_emails'))
            )
        );
        $emails = array_filter($emails, function ($email) {
            return preg_match(EMAIL_REGEX_PATTERN, $email);
        });
        foreach ($emails as $email) {
            $this->_send_email($email, $templateId, $data);
        }

        $message_arr = [
            1 => [
                'message' => $language->getAndReplace(
                              $lang_key,
                    replaces: [
                                  $customer_id,
                                  $data['firstname'] . ' ' . $data['lastname'],
                              ]
                ),
            ],
        ];
        $this->im->send('new_customer', $message_arr, $templateId, $data);
        $this->cache->remove('customers');
        return $customer_id;
    }

    /**
     * @param array $inData
     *
     * @return bool
     * @throws AException|TransportExceptionInterface
     */
    public function editCustomer($inData)
    {
        $inData = (array) $inData;
        if (!$inData) {
            return false;
        }

        $inData['store_name'] = $this->config->get('store_name');

        $language = new ALanguage($this->registry);
        $language->load($language->language_details['directory']);
        $language->load('common/im');

        //update login only if needed
        if ($inData['loginname'] && trim($inData['loginname']) != $this->customer->getLoginName()) {
            $message_arr = [
                0 => [
                    'message' => $language->getAndReplace(
                                  'im_customer_account_update_login_to_customer',
                        replaces: $inData['loginname']
                    ),
                ],
            ];
            $inData['old_loginname'] = $this->customer->getLoginName();
            $this->im->send('customer_account_update', $message_arr, 'storefront_customer_account_update', $inData);
        }

        //get existing data and compare
        $priorData = $this->getCustomer($this->customer->getId());
        if($inData['email']) {
            foreach ($priorData as $rec => $val) {
                if ($rec == 'email' && $val != $inData['email']) {
                    $message_arr = [
                        0 => [
                            'message' => $language->getAndReplace(
                                'im_customer_account_update_email_to_customer',
                                replaces: $inData['email']
                            ),
                        ],
                    ];
                    $inData['old_email'] = $val;
                    $this->im->send(
                        'customer_account_update', $message_arr, 'storefront_customer_account_update', $inData
                    );
                }
            }
        }

        if (
            trim($inData['firstname']) != $this->customer->getFirstName()
            || trim($inData['lastname']) != $this->customer->getLastName()
            || trim($inData['telephone']) != $this->customer->getTelephone()
            || trim($inData['fax']) != $this->customer->getFax()
        ) {
            $message_arr = [
                0 => [
                    'message' => $language->get('im_customer_account_update_text_to_customer'),
                ],
            ];
            $this->im->send('customer_account_update', $message_arr, 'storefront_customer_account_update', $inData);
        }

        $updateArr = [];
        if ($this->dcrypt->active) {
            //encrypt full data set (case with deprecated key) 
            $inData = array_merge($priorData, $inData);
            $inData = $this->dcrypt->encrypt_data($inData, 'customers');
            $updateArr[] = "`key_id` = '" . (int) $inData['key_id'] . "'";
        }

        foreach ($this->data['customer_column_list'] as $key => $dataType) {
            if (!isset($inData[$key])) {
                continue;
            }
            if ($dataType == 'int') {
                $value = (int) $inData[$key];
            } elseif ($dataType == 'float') {
                $value = (float) $inData[$key];
            } elseif ($dataType == 'string') {
                $value = $this->db->escape(trim($inData[$key]));
            } else {
                $value = $this->db->escape(serialize($inData[$key]));
            }
            $updateArr[] = "`" . $key . "` = '" . $value . "'";
        }

        //prepare extended fields values
        //real table columns (keys of prior data) and ext_fields itself must not get into ext_fields.
        //Otherwise, with encryption (full data set merge) ext_fields nests into itself on every update
        //and exceeds JSON depth limit (constraint error 4025)
        $colNames = array_unique(
            array_merge(
                array_keys($this->data['customer_column_list']),
                array_keys((array) $priorData),
                ['ext_fields', 'store_name', 'key_id']
            )
        );
        //clean up previously saved data from table columns and nested ext_fields
        $priorExtFields = (array) $priorData['ext_fields'];
        $extFields = array_diff_key($priorExtFields, array_flip($colNames));

        foreach ($inData as $key => $value) {
            if (in_array($key, $colNames)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $subKey => $subValue) {
                    if (in_array($subKey, $colNames)) {
                        continue;
                    }
                    $extFields[$key][$subKey] = $subValue;
                }
            } else {
                $extFields[$key] = $value;
            }
        }

        //save also when cleaned up to empty to replace the broken nested value
        if ($extFields || $priorExtFields) {
            $updateArr[] = "`ext_fields` = '" . $this->db->escape(js_encode($extFields)) . "'";
        }

        $sql = "UPDATE " . $this->db->table("customers") . "
                SET " . implode(', ', $updateArr) . "
                WHERE customer_id = '" . $this->customer->getId() . "'";
        $this->db->query($sql);
        $this->cache->remove('customers');
        return true;
    }

    /**
     * @param array $data
     * @param int $customer_id
     *
     * @return bool
     * @throws AException
     */
    public function editCustomerNotifications($data, $customer_id = 0)
    {
        if (!$data) {
            return false;
        }
        $customer_id = (int) $customer_id;
        if (!$customer_id) {
            $customer_id = $this->customer->getId();
        }
        
        if (!$customer_id) {
            return false;
        }

        //get all columns
        $sql = "SELECT COLUMN_NAME
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = '" . $this->db->dbName() . "'
                    AND TABLE_NAME = '" . $this->db->table("customers") . "'";
        $result = $this->db->query($sql);
        $columns = array_column($result->rows, 'COLUMN_NAME');

        //NOTE: collect plain (not encrypted) values of active IM drivers which have a column in the customers table
        $upd = [];
        foreach ($this->im->getProtocols() as $protocol) {
            if (isset($data[$protocol]) && in_array($protocol, $columns, true)) {
                $upd[$protocol] = $data[$protocol];
            }
        }
        if (!$upd) {
            return true;
        }

        if ($this->dcrypt->active) {
            //use the same key as the customer record has
            $query_key = $this->db->query(
                "SELECT key_id
                 FROM " . $this->db->table("customers") . "
                 WHERE customer_id = '" . $customer_id . "'"
            );
            $upd['key_id'] = (int) ($query_key->row['key_id'] ?? 0);
            //encrypts only encrypted fields and sets actual key_id
            $upd = $this->dcrypt->encrypt_data($upd, 'customers');
            $upd['key_id'] = (int) $upd['key_id'];
        }

        $update = [];
        foreach ($upd as $k => $v) {
            $update[] = "`" . $k . "` = '" . $this->db->escape($v) . "'";
        }

        $sql = "UPDATE " . $this->db->table('customers') . "
                SET " . implode(', ', $update) . "
                WHERE customer_id = '" . $customer_id . "'";
        $this->db->query($sql);
        $this->cache->remove('customers');
        return true;
    }

    /**
     * @return array
     * @throws AException
     */
    public function getCustomerNotificationSettings()
    {
        //get only active IM drivers
        $im_protocols = $this->im->getProtocols();
        $im_settings = [];
        $customer_id = (int) $this->customer->getId();
        $cacheKey = 'customers.notifications.' . $customer_id;
        $rows = $this->cache->pull($cacheKey);
        if ($rows === false) {
            $sql = "SELECT *
                    FROM " . $this->db->table('customer_notifications') . "
                    WHERE customer_id = " . $customer_id;
            $result = $this->db->query($sql);
            $rows = $result->rows;
            $this->cache->push($cacheKey, $rows);
        }
        foreach ($rows as $row) {
            if (!in_array($row['protocol'], $im_protocols)) {
                continue;
            }
            $im_settings[$row['sendpoint']][$row['protocol']] = (int) $row['status'];
        }
        return $im_settings;
    }

    /**
     * @param array $settings
     *
     * @return bool|null
     * @throws AException
     */
    public function saveCustomerNotificationSettings($settings)
    {
        $customer_id = (int) $this->customer->getId();
        //do not save settings for guests
        if (!$customer_id) {
            return null;
        }

        $sendpoints = array_keys($this->im->sendpoints);
        $im_protocols = $this->im->getProtocols();

        $update = [];
        foreach ($sendpoints as $sendpoint) {
            foreach ($im_protocols as $protocol) {
                $update[$sendpoint][$protocol] = (int) $settings[$sendpoint][$protocol];
            }
        }

        if ($update) {
            $sql = "DELETE FROM " . $this->db->table('customer_notifications') . "
                    WHERE customer_id = " . $customer_id;
            $this->db->query($sql);

            foreach ($update as $sendpoint => $row) {
                foreach ($row as $protocol => $status) {
                    $sql = "INSERT INTO " . $this->db->table('customer_notifications') . "
                                (customer_id, sendpoint, protocol, status, date_added)
                            VALUES
                            ('" . $customer_id . "',
                            '" . $this->db->escape($sendpoint) . "',
                            '" . $this->db->escape($protocol) . "',
                            '" . (int) $status . "',
                            NOW());";
                    $this->db->query($sql);
                }
            }
            //for newsletter subscription do changes inside the customer's table
            //if at least one protocol enabled - set 1, otherwise - 0
            if (has_value($update['newsletter'])) {
                $newsletter_status = 0;
                foreach ($update['newsletter'] as $status) {
                    if ($status) {
                        $newsletter_status = 1;
                        break;
                    }
                }
                $this->editNewsletter($newsletter_status, $customer_id);
            }
            $this->cache->remove('customers');
        }

        return true;
    }

    /**
     * @param string $loginname
     * @param string $password
     *
     * @throws AException|TransportExceptionInterface
     */
    public function editPassword($loginname, $password)
    {
        $salt_key = genToken(8);
        $this->db->query(
            "UPDATE " . $this->db->table("customers") . "
            SET
                salt = '" . $this->db->escape($salt_key) . "', 
                password = '" . $this->db->escape(passwordHash($password, $salt_key)) . "'
            WHERE loginname = '" . $this->db->escape($loginname) . "'"
        );
        //send IM
        $sql = "SELECT customer_id, firstname, lastname
                FROM " . $this->db->table("customers") . "
                WHERE loginname = '" . $this->db->escape($loginname) . "'";
        $result = $this->db->query($sql);
        $customer_id = $result->row['customer_id'];
        if ($customer_id) {
            $language = new ALanguage($this->registry);
            $language->load($language->language_details['directory']);
            $language->load('common/im');
            $message_arr = [
                0 => [
                    'message' => $language->get('im_customer_account_update_password_to_customer'),
                ],
            ];
            $this->im->send(
                'customer_account_update',
                $message_arr,
                'storefront_password_reset_notify',
                [
                    'customer_id' => $customer_id,
                    'loginname'   => $loginname,
                    'firstname'   => $result->row['firstname'],
                    'lastname'    => $result->row['lastname'],
                    'store_name'  => $this->config->get('store_name'),
                ]
            );
        }
        $this->cache->remove('customers');
    }

    /**
     * @param int $newsletter
     * @param int $customer_id - optional parameter for unsubscribing page!
     *
     * @throws AException
     */
    public function editNewsletter($newsletter, $customer_id = 0)
    {
        $customer_id = (int) $customer_id ? : $this->customer->getId();
        $this->db->query(
            "UPDATE " . $this->db->table("customers") . "
            SET newsletter = '" . (int) $newsletter . "'
            WHERE customer_id = '" . $customer_id . "'"
        );
        $this->cache->remove('customers');
    }

    /**
     * @param $customer_id
     * @param $status
     *
     * @return bool
     * @throws AException
     */
    public function editStatus($customer_id, $status)
    {
        $customer_id = (int) $customer_id;
        $status = (int) $status;
        if (!$customer_id) {
            return false;
        }
        $this->db->query(
            "UPDATE " . $this->db->table("customers") . "
             SET status = '" . (int) $status . "'
             WHERE customer_id = '" . $customer_id . "'"
        );
        $this->cache->remove('customers');
        return true;
    }

    /**
     * @param $customer_id
     * @param $data
     *
     * @return bool
     * @throws AException
     */
    public function updateOtherData($customer_id, $data)
    {
        $customer_id = (int) $customer_id;
        if (!$customer_id) {
            return false;
        }
        $this->db->query(
            "UPDATE " . $this->db->table("customers") . "
             SET data = '" . $this->db->escape(serialize($data)) . "'
             WHERE customer_id = '" . $customer_id . "'"
        );
        $this->cache->remove('customers');
        return true;
    }

    /**
     * @param int $customer_id
     *
     * @return array
     * @throws AException
     */
    public function getCustomer($customer_id)
    {
        $cacheKey = 'customers.' . $customer_id;
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            $query = $this->db->query(
                "SELECT *
                 FROM " . $this->db->table("customers") . "
                 WHERE customer_id = '" . (int) $customer_id . "'"
            );
            $output = $this->dcrypt->decrypt_data($query->row, 'customers');
            $output['data'] = unserialize(($output['data'] ?? ''));
            $output['ext_fields'] = json_decode($output['ext_fields'], true);
            $this->cache->push($cacheKey, $output);
        }
        return $output;
    }

    /**
     * With data encryption the email column is encrypted and cannot be matched by a plain value,
     * but loginname keeps the email when email is used as login.
     * Returns an SQL fragment (starting with OR) to add into a WHERE condition, or an empty string.
     *
     * @param string $email
     *
     * @return string
     * @throws AException
     */
    protected function getLoginnameAsEmailCondition($email)
    {
        if (!$this->dcrypt->active || $this->config->get('prevent_email_as_login')) {
            return '';
        }
        return " OR `loginname` = '" . $this->db->escape($email) . "'";
    }

    /**
     * @param string $email
     * @param bool $no_subscribers - sign that necessary list without subscribers
     *
     * @return int
     * @throws AException
     */
    public function getTotalCustomersByEmail($email, $no_subscribers = true)
    {
        $cacheKey = 'customers.total_by_email.' 
            . md5(
                var_export([func_get_args(), $this->getLoginnameAsEmailCondition($email)], true)
            );
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            $sql = "SELECT COUNT(*) AS total
                    FROM " . $this->db->table("customers") . "
                    WHERE (`email` = '" . $this->db->escape($email) . "'"
                . $this->getLoginnameAsEmailCondition($email) . ")";

            if ($no_subscribers) {
                $sql .= " AND customer_group_id NOT IN
                            (SELECT customer_group_id
                            FROM " . $this->db->table('customer_groups') . "
                            WHERE `name` = 'Newsletter Subscribers')";
            }
            $query = $this->db->query($sql);
            $output = (int) $query->row['total'];
            $this->cache->push($cacheKey, $output);
        }
        return $output;
    }

    /**
     * Detect a type of login configured and select the customer
     *
     * @param string $login
     *
     * @return array
     * @throws AException
     */
    public function getCustomerByLogin($login)
    {
        if ($this->config->get('prevent_email_as_login')) {
            return $this->getCustomerByLoginname($login);
        } else {
            return $this->getCustomerByEmail($login);
        }
    }

    /**
     * @param string $email
     *
     * @return array
     * @throws AException
     */
    public function getCustomerByEmail($email)
    {
        $cacheKey = 'customers.by_email.' . md5(var_export([func_get_args(), $this->getLoginnameAsEmailCondition($email)], true));
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            //assuming that data is not encrypted. Cannot call these otherwise
            $sql = "SELECT *
                    FROM " . $this->db->table("customers") . "
                    WHERE (`email` = '" . $this->db->escape($email) . "'"
                . $this->getLoginnameAsEmailCondition($email) . ")";
            $sql .= " ORDER by status DESC, approved DESC, date_modified DESC LIMIT 1";
            $query = $this->db->query($sql);
            $output = $this->dcrypt->decrypt_data($query->row, 'customers');
            if ($output['data']) {
                $output['data'] = unserialize($output['data']);
            }
            $this->cache->push($cacheKey, $output);
        }
        return $output;
    }

    /**
     * @param $email
     *
     * @return array
     * @throws AException
     */
    public function getSubscribersByEmail($email)
    {
        $cacheKey = 'customers.subscribers_by_email.' . md5(var_export([func_get_args(), $this->getLoginnameAsEmailCondition($email)], true));
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            //assuming that data is not encrypted. Cannot call these otherwise
            $sql = "SELECT *
                    FROM " . $this->db->table("customers") . "
                    WHERE (`email` = '" . $this->db->escape($email) . "'"
                . $this->getLoginnameAsEmailCondition($email) . ")";

            $sql .= "
            AND customer_group_id
                        IN (SELECT customer_group_id
                            FROM " . $this->db->table('customer_groups') . "
                            WHERE `name` = 'Newsletter Subscribers')
            ORDER by status DESC, approved DESC, date_modified DESC";
            $query = $this->db->query($sql);
            $output = [];
            foreach ($query->rows as $k => $row) {
                $output[$k] = $this->dcrypt->decrypt_data($row, 'customers');
                if ($output[$k]['data']) {
                    $output[$k]['data'] = unserialize($row['data']);
                }
            }
            $this->cache->push($cacheKey, $output);
        }

        return $output;
    }

    /**
     * @param string $loginname
     *
     * @return array
     * @throws AException
     */
    public function getCustomerByLoginname($loginname)
    {
        $cacheKey = 'customers.by_loginname.' . md5(var_export(func_get_args(), true));
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            $query = $this->db->query(
                "SELECT *
                FROM " . $this->db->table("customers") . "
                WHERE `loginname` = '" . $this->db->escape($loginname) . "'"
            );
            $output = $this->dcrypt->decrypt_data($query->row, 'customers');
            if ($output['data']) {
                $output['data'] = unserialize($output['data']);
            }
            $this->cache->push($cacheKey, $output);
        }
        return $output;
    }

    /**
     * @param string $loginname
     * @param string $email
     *
     * @return array
     * @throws AException
     */
    public function getCustomerByLoginnameAndEmail($loginname, $email)
    {
        $result_row = $this->getCustomerByLoginname($loginname);
        //validate it is a correct row by matching decrypted email;
        if (strtolower($result_row['email']) == strtolower($email)) {
            return $result_row;
        } else {
            return [];
        }
    }

    /**
     * @param string $lastname
     * @param string $email
     *
     * @return array
     * @throws AException
     */
    public function getCustomerByLastnameAndEmail($lastname, $email)
    {
        $cacheKey = 'customers.by_lastname_email.' . md5(var_export(func_get_args(), true));
        $output = $this->cache->pull($cacheKey);
        if ($output === false) {
            $query = $this->db->query(
                "SELECT *
                FROM " . $this->db->table("customers") . "
                WHERE `lastname` = '" . $this->db->escape($lastname) . "'"
            );
            //validate if we have a row with matching decrypted email;
            $result_row = [];
            foreach ($query->rows as $result) {
                $decryptedEmail = $this->dcrypt->decrypt_field($result['email'], (int)$result['key_id']);
                if (strtolower($email) == strtolower($decryptedEmail)) {
                    $result_row = $result;
                    break;
                }
            }

            $output = count($result_row) ? $this->dcrypt->decrypt_data($result_row, 'customers') : [];
            $this->cache->push($cacheKey, $output);
        }
        return $output;
    }

    /**
     * @param string $loginname
     *
     * @return bool
     * @throws AException
     */
    public function is_unique_loginname($loginname)
    {
        if (empty($loginname)) {
            return false;
        }
        $cacheKey = 'customers.total_by_loginname.' . md5(var_export(func_get_args(), true));
        $total = $this->cache->pull($cacheKey);
        if ($total === false) {
            $query = $this->db->query(
                "SELECT COUNT(*) AS total
               FROM " . $this->db->table("customers") . "
               WHERE `loginname` = '" . $this->db->escape($loginname) . "'"
            );
            $total = (int) $query->row['total'];
            $this->cache->push($cacheKey, $total);
        }
        return !($total > 0);
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function validateRegistrationData($data)
    {
        $this->error = [];
        //If captcha enabled, validate
        if ($this->config->get('config_account_create_captcha')) {
            if ($this->config->get('config_recaptcha_secret_key')) {
                $recaptcha = new ReCaptcha($this->config->get('config_recaptcha_secret_key'));
                $resp = $recaptcha->verify(
                    $data['g-recaptcha-response'] ? : $data['captcha'] ? : $data['recaptcha'],
                    $this->request->getRemoteIP()
                );
                if (!$resp->isSuccess() && $resp->getErrorCodes()) {
                    $this->error['captcha'] = $this->language->get('error_captcha');
                }
            } else {
                if (!isset($this->session->data['captcha']) || ($this->session->data['captcha'] != $data['captcha'])) {
                    $this->error['captcha'] = $this->language->get('error_captcha');
                }
            }
        }

        if ($this->config->get('prevent_email_as_login')) {
            if (!$this->is_unique_loginname($data['loginname'])) {
                $this->error['loginname'] = $this->language->get('error_loginname_notunique');
            }
        }

        if ($this->getTotalCustomersByEmail($data['email'])) {
            $this->error['email'] = $this->language->get('error_exists');
        }

        $phone = $data['telephone'];
        $form = new AForm();
        $form->loadFromDb('CustomerFrm');
        $telephoneField = $form->getField('telephone');
        $this->data['phone_pattern'] = $telephoneField['regexp_pattern'] ? : DEFAULT_PHONE_REGEX_PATTERN;
        $isPhoneRequired = (bool) $telephoneField['required'];
        $hasPhone = trim($phone) !== '';
        if (($isPhoneRequired || $hasPhone)
            && (mb_strlen($phone) < 3 || mb_strlen($phone) > 32 || !preg_match($this->data['phone_pattern'], $phone))
        ) {
            $this->error['telephone'] = $this->language->get('error_telephone');
        }

        //check password length considering html-entities (special case for characters " > < &)
        $pass_len = mb_strlen(htmlspecialchars_decode($data['password']));
        if ($pass_len < 4 || $pass_len > 20) {
            $this->error['password'] = $this->language->get('error_password');
        }

        if ($data['confirm'] != $data['password']) {
            $this->error['confirm'] = $this->language->get('error_confirm');
        }

        $contentId = (int) $this->config->get('config_account_id');
        $this->data['text_agree'] = '';
        if ($contentId) {
            /** @var ModelCatalogContent $mdl */
            $mdlC = $this->load->model('catalog/content');
            $contentInfo = $mdlC->getContent($contentId);
            if ($contentInfo) {
                if (!isset($data['agree'])) {
                    $this->error['warning'] = $this->language->getAndReplace(
                                  'error_agree',
                        replaces: $contentInfo['title']
                    );
                }
            }
        }

        //validate IM URIs
        //get only active IM drivers
        $im_drivers = $this->im->getIMDriverObjects();
        if ($im_drivers) {
            foreach ($im_drivers as $protocol => $driver_obj) {
                /**
                 * @var AMailIM $driver_obj
                 */
                if (!is_object($driver_obj) || $protocol == 'email') {
                    continue;
                }
                $result = $driver_obj->validateURI($data[$protocol]);
                if (!$result) {
                    $this->error[$protocol] = implode('<br>', $driver_obj->errors);
                }
            }
        }

        $this->extensions->hk_ValidateData($this, [__FUNCTION__]);

        return $this->error;
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function validateSubscribeData($data)
    {
        $this->error = [];

        if ($this->config->get('config_recaptcha_secret_key')) {
            $recaptcha = new ReCaptcha($this->config->get('config_recaptcha_secret_key'));
            $resp = $recaptcha->verify(
                $data['g-recaptcha-response'],
                $this->request->getRemoteIP()
            );
            if (!$resp->isSuccess() && $resp->getErrorCodes()) {
                $this->error['captcha'] = $this->language->get('error_captcha');
            }
        } else {
            if (!isset($this->session->data['captcha']) || ($this->session->data['captcha'] != $data['captcha'])) {
                $this->error['captcha'] = $this->language->get('error_captcha');
            }
        }

        if ((mb_strlen($data['firstname']) < 1) || (mb_strlen($data['firstname']) > 32)) {
            $this->error['firstname'] = $this->language->get('error_firstname');
        }

        if ((mb_strlen($data['lastname']) < 1) || (mb_strlen($data['lastname']) > 32)) {
            $this->error['lastname'] = $this->language->get('error_lastname');
        }

        if ((mb_strlen($data['email']) > 96) || (!preg_match(EMAIL_REGEX_PATTERN, $data['email']))) {
            $this->error['email'] = $this->language->get('error_email');
        }

        if ($this->getTotalCustomersByEmail($data['email'])) {
            $this->error['warning'] = $this->language->get('error_subscriber_exists');
        }

        //validate IM URIs
        //get only active IM drivers
        $im_drivers = $this->im->getIMDriverObjects();
        if ($im_drivers) {
            foreach ($im_drivers as $protocol => $driver_obj) {
                /**
                 * @var AMailIM $driver_obj
                 */
                if (!is_object($driver_obj) || $protocol == 'email') {
                    continue;
                }
                $result = $driver_obj->validateURI($data[$protocol]);
                if (!$result) {
                    $this->error[$protocol] = implode('<br>', $driver_obj->errors);
                }
            }
        }

        $this->extensions->hk_ValidateData($this, [__FUNCTION__]);

        return $this->error;
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function validateEditData($data)
    {
        $this->error = [];

        //validate the loginname only if we cannot match the email and if it is set. Edit of loginname not allowed
        if ($this->config->get('prevent_email_as_login') && isset($data['loginname'])) {
            if (!$this->is_unique_loginname($data['loginname'])) {
                $this->error['loginname'] = $this->language->get('error_loginname_notunique');
            }
        }

        if (($this->customer->getEmail() != $data['email']) && $this->getTotalCustomersByEmail($data['email'])) {
            $this->error['warning'] = $this->language->get('error_exists');
        }

        $phone = $data['telephone'];
        $form = new AForm();
        $form->loadFromDb('CustomerFrm');
        $telephoneField = $form->getField('telephone');
        $this->data['phone_pattern'] = $telephoneField['regexp_pattern'] ? : DEFAULT_PHONE_REGEX_PATTERN;
        $isPhoneRequired = (bool) $telephoneField['required'];
        $hasPhone = trim($phone) !== '';
        if (($isPhoneRequired || $hasPhone)
            && (mb_strlen($phone) < 3 || mb_strlen($phone) > 32 || !preg_match($this->data['phone_pattern'], $phone))
        ) {
            $this->error['telephone'] = $this->language->get('error_telephone');
        }

        if (count($this->error) && empty($this->error['warning'])) {
            $this->error['warning'] = $this->language->get('gen_data_entry_error');
        }

        //validate IM URIs
        //get only active IM drivers
        $im_drivers = $this->im->getIMDriverObjects();
        if ($im_drivers) {
            foreach ($im_drivers as $protocol => $driver_obj) {
                /**
                 * @var AMailIM $driver_obj
                 */
                if (!is_object($driver_obj) || $protocol == 'email') {
                    continue;
                }
                $result = $driver_obj->validateURI($data[$protocol]);
                if (!$result) {
                    $this->error[$protocol] = implode('<br>', $driver_obj->errors);
                }
            }
        }

        $this->extensions->hk_ValidateData($this, [__FUNCTION__]);

        return $this->error;
    }

    /**
     * @return int
     * @throws AException
     */
    public function getTotalTransactions()
    {
        $query = $this->db->query(
            "SELECT COUNT(*) AS total
           FROM `" . $this->db->table("customer_transactions") . "`
           WHERE customer_id = '" . $this->customer->getId() . "'"
        );

        return (int) $query->row['total'];
    }

    /**
     * @param int $start
     * @param int $limit
     *
     * @return array
     * @throws AException
     */
    public function getTransactions($start = 0, $limit = 20)
    {
        if ($start < 0) {
            $start = 0;
        }

        $query = $this->db->query(
            "SELECT t.*
            FROM `" . $this->db->table("customer_transactions") . "` t
            WHERE customer_id = '" . $this->customer->getId() . "'
            ORDER BY t.date_added DESC
            LIMIT " . (int) $start . "," . (int) $limit
        );

        return $query->rows;
    }

    /**
     * @return int
     * @throws AException
     */
    public function getSubscribersCustomerGroupId()
    {
        $query = $this->db->query(
            "SELECT customer_group_id
            FROM `" . $this->db->table("customer_groups") . "`
            WHERE `name` = 'Newsletter Subscribers'
            LIMIT 0,1"
        );
        return !$query->row['customer_group_id']
            ? (int) $this->config->get('config_customer_group_id')
            : (int) $query->row['customer_group_id'];
    }

    /**
     * @param string $email
     * @param bool $activated
     *
     * @return bool
     * @throws AException|TransportExceptionInterface
     */
    public function sendWelcomeEmail($email, $activated)
    {
        if (!$email) {
            return null;
        }
        //build welcome email in text format
        $login_url = $this->html->getSecureURL('account/login');
        $this->language->load('mail/account_create');
        $languageId = $this->language->getLanguageID();

        if ($activated) {
            $this->data['mail_template_text_id'] = 'storefront_welcome_email_activated';
        } else {
            $this->data['mail_template_text_id'] = 'storefront_welcome_email_approval';
        }

        $this->data['mail_template_data']['login_url'] = $login_url;

        $mailLogo = $this->config->get('config_mail_logo_' . $languageId)
            ? : $this->config->get('config_mail_logo');
        $mailLogo = $mailLogo ? : $this->config->get('config_logo_' . $languageId);
        $mailLogo = $mailLogo ? : $this->config->get('config_logo');

        if ($mailLogo) {
            $result = getMailLogoDetails($mailLogo);
            $this->data['mail_template_data']['logo_uri'] = $result['uri'];
            $this->data['mail_template_data']['logo_html'] = $result['html'];
        }

        $this->data['mail_template_data']['config_mail_logo'] = $mailLogo;

        $this->data['mail_template_data']['store_name'] = $this->config->get('store_name');
        $this->data['mail_template_data']['store_url'] = $this->config->get('config_url')
            . $this->config->get('seo_prefix');
        $this->data['mail_template_data']['text_project_label'] = project_base();

        //allow changing email data from extensions
        $this->extensions->hk_ProcessData($this, 'sf_account_welcome_mail');

        $this->_send_email($email, $this->data['mail_template_text_id'], $this->data['mail_template_data']);

        return true;
    }

    /**
     * @param int $customer_id
     *
     * @return bool
     * @throws AException|TransportExceptionInterface
     */
    public function emailActivateLink($customer_id)
    {
        if (!$customer_id) {
            return null;
        }
        $languageId = $this->language->getLanguageID();
        $customer_data = $this->getCustomer($customer_id);

        //encrypt token and data
        $enc = new AEncryption((string)$this->config->get('encryption_key'));
        $code = genToken();
        //store activation code
        $customer_data['data']['email_activation'] = $code;
        $this->updateOtherData($customer_id, $customer_data['data']);

        $ac = $enc->encrypt($customer_id . '::' . $code);
        $activate_url = $this->html->getSecureURL('account/login', '&ac=' . $ac);

        //build welcome email
        $this->language->load('mail/account_create');

        $this->data['mail_template_data']['activate_url'] = '<a href="' . $activate_url . '">' . $activate_url . '</a>';

        $mailLogo = $this->config->get('config_mail_logo_' . $languageId)
            ? : $this->config->get('config_mail_logo');
        $mailLogo = $mailLogo ? : $this->config->get('config_logo_' . $languageId);
        $mailLogo = $mailLogo ? : $this->config->get('config_logo');
        if ($mailLogo) {
            $result = getMailLogoDetails($mailLogo);
            $this->data['mail_template_data']['logo_uri'] = $result['uri'];
            $this->data['mail_template_data']['logo_html'] = $result['html'];
        }

        $this->data['mail_template_data']['config_mail_logo'] = $mailLogo;
        $this->data['mail_template_data']['store_name'] = $this->config->get('store_name');
        $this->data['mail_template_data']['store_url'] = $this->config->get('config_url')
            . $this->config->get('seo_prefix');
        $this->data['mail_template_data']['text_project_label'] = project_base();

        //allow changing email data from extensions
        $this->extensions->hk_ProcessData($this, 'sf_account_activation_mail');
        $this->_send_email($customer_data['email'], 'storefront_send_activate_link', $this->data['mail_template_data']);
        return true;
    }

    /**
     * @param string $email
     * @param string $templateTxtId
     * @param array $data
     *
     * @throws AException|TransportExceptionInterface
     */
    protected function _send_email(string $email, string $templateTxtId, array $data)
    {
        $mail = new AMail($this->config);
        $mail->setTo($email);
        $mail->setFrom($this->config->get('store_main_email'));
        $mail->setReplyTo($this->config->get('store_main_email'));
        $mail->setSender($this->config->get('store_name'));

        $mail->setTemplate($templateTxtId, $data);

        if (is_file(DIR_RESOURCE . $data['config_mail_logo'])) {
            $mail->addAttachment(
                DIR_RESOURCE . $data['config_mail_logo'],
                md5(pathinfo($data['config_mail_logo'], PATHINFO_FILENAME))
                . '.' . pathinfo($data['config_mail_logo'], PATHINFO_EXTENSION)
            );
        }
        $mail->send(true);
    }
}
