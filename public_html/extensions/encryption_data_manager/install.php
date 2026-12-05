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
 * Creates encrypted copies of the original tables.
 * Every "*_enc" table is created by "CREATE TABLE ... LIKE <original>",
 * so columns, indexes, engine and collation are always taken from the current
 * structure of the original table. After that the "key_id" column is added and
 * encrypted columns are converted to TEXT (an encrypted value is much longer than
 * the original varchar).
 *
 * @var AExtensionManager $this
 */

/** @var ADataEncryption|null $dcrypt */
$dcrypt = $this->registry->get('dcrypt');

// table => list of encrypted fields
$encTables = [];
if ($dcrypt && $dcrypt->active) {
    foreach ($dcrypt->getEncryptedTables() as $tableName) {
        $encTables[$tableName] = $dcrypt->getEncryptedFields($tableName);
    }
}
// fallback when encryption is not enabled in the config yet
if (!$encTables) {
    $encTables = [
        'orders'    => [
            'telephone', 'fax', 'email',
            'shipping_company', 'shipping_address_1', 'shipping_address_2',
            'shipping_city', 'shipping_postcode', 'shipping_country',
            'payment_company', 'payment_address_1', 'payment_address_2',
            'payment_city', 'payment_postcode', 'payment_country',
        ],
        'customers' => ['telephone', 'fax', 'email'],
        'addresses' => ['company', 'address_1', 'address_2', 'postcode', 'city'],
    ];
}

$postfix = defined('ENCRYPTED_POSTFIX') ? ENCRYPTED_POSTFIX : '_enc';
// do not use $this->db->table() here, it adds the postfix when encryption is enabled
$prefix = $this->db->tablePrefix();

foreach ($encTables as $tableName => $encFields) {
    $origTable = $prefix . $tableName;
    $encTable = $origTable . $postfix;

    $origExists = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($origTable) . "'");
    if (!$origExists->num_rows) {
        continue;
    }
    // keep already encrypted data on re-install (uninstall does not drop these tables)
    $encExists = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape($encTable) . "'");
    if ($encExists->num_rows) {
        continue;
    }

    // exact copy of the original table: columns, indexes, engine, charset
    $this->db->query("CREATE TABLE `" . $encTable . "` LIKE `" . $origTable . "`");

    $alter = ["ADD COLUMN `key_id` INT(3) NOT NULL DEFAULT '0'"];

    // Indexes are copied by "LIKE". Drop indexes that contain encrypted fields:
    // search/uniqueness by ciphertext makes no sense, and TEXT column cannot be indexed without a prefix length.
    $indexes = $this->db->query("SHOW INDEX FROM `" . $encTable . "`");
    $dropIndexes = [];
    foreach ($indexes->rows as $index) {
        if (in_array($index['Column_name'], $encFields) && $index['Key_name'] != 'PRIMARY') {
            $dropIndexes[$index['Key_name']] = "DROP INDEX `" . $index['Key_name'] . "`";
        }
    }
    $alter = array_merge($alter, array_values($dropIndexes));

    // encrypted values do not fit into varchar columns
    $columns = $this->db->query("SHOW FULL COLUMNS FROM `" . $encTable . "`");
    foreach ($columns->rows as $column) {
        if (!in_array($column['Field'], $encFields)) {
            continue;
        }
        if (preg_match('/(text|blob)$/i', $column['Type'])) {
            continue;
        }
        $alter[] = "MODIFY COLUMN `" . $column['Field'] . "` TEXT"
            . ($column['Collation'] ? " COLLATE " . $column['Collation'] : '')
            . ($column['Null'] == 'NO' ? " NOT NULL" : " NULL")
            . ($column['Comment'] !== '' ? " COMMENT '" . $this->db->escape($column['Comment']) . "'" : '');
    }

    $this->db->query("ALTER TABLE `" . $encTable . "` " . implode(", ", $alter));
}
