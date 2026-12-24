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

/** @noinspection SqlResolve */
if (!defined('DIR_CORE') || !class_exists('AAttribute')) {
    header('Location: static_pages/');
}

/**
 * Class to handle access to global attributes
 *
 * @property ASession $session
 * @property ExtensionsApi $extensions
 * @property AHtml $html
 */
class AAttribute_Manager extends AAttribute
{
    public $error = [];

    public static $allowedProductOptionFieldTypes = ['I', 'T', 'S', 'M', 'R', 'C', 'G', 'H', 'U', 'B', 'D'];
    public static $allowedDownloadAttributeFieldTypes = ['I', 'T', 'S', 'M', 'R', 'C'];

    public function __construct($attributeType = '', $languageId = 0)
    {
        parent::__construct($attributeType, $languageId);
        if (!IS_ADMIN) { // forbid for non-admin calls
            throw new AException (AC_ERR_LOAD, 'Error: permission denied to access class AAttribute_Manager');
        }
    }

    public function clearCache()
    {
        $this->cache->remove(['attribute', 'attributes']);
    }

    /**
     * @param int $attributeId
     *
     * @throws AException
     */
    public function deleteAttribute($attributeId)
    {
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes_descriptions") . "
            WHERE attribute_id = '" . (int) $attributeId . "' "
        );
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes_value_descriptions") . " 
            WHERE attribute_id = '" . (int) $attributeId . "' "
        );
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes_values") . " 
            WHERE attribute_id = '" . (int) $attributeId . "' "
        );
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes") . "
            WHERE attribute_id = '" . (int) $attributeId . "' "
        );

        $this->clearCache();
    }

    /**
     * @param array $data
     *
     * @return bool|int
     * @throws AException
     */
    public function addAttribute(array $data)
    {
        if (!$data['name']) {
            return false;
        }
        $language_id = (int) $data['language_id'] ? : $this->language->getContentLanguageID();

        $this->db->query(
            "INSERT INTO " . $this->db->table("global_attributes") . "
                SET attribute_type_id = " . (int) $data['attribute_type_id'] . ",
                    attribute_group_id = " . $this->db->intOrNull($data['attribute_group_id']) . ",
                    attribute_parent_id = " . $this->db->intOrNull($data['attribute_parent_id']) . ",
                    element_type = '" . $this->db->escape($data['element_type']) . "',
                    sort_order = " . (int) $data['sort_order'] . ",
                    required = " . (int) $data['required'] . ",
                    settings = '" . $this->db->escape(serialize($data['settings'])) . "',
                    status = " . (int) $data['status'] . ",
                    regexp_pattern = '" . $this->db->escape($data['regexp_pattern']) . "'"
        );

        $attributeId = (int) $this->db->getLastId();
        // insert descriptions for used content language and translate
        $this->language->replaceDescriptions(
            'global_attributes_descriptions',
            ['attribute_id' => $attributeId],
            [
                $language_id => [
                    'name'        => $data['name'],
                    'error_text'  => $data['error_text'],
                    'placeholder' => $data['placeholder'],
                ],
            ]
        );

        if ($data['values']) {
            foreach ((array) $data['values'] as $valueData) {
                $attribute_value_id = (int) $this->addAttributeValue($attributeId, $valueData);
                $this->addAttributeValueDescription(
                    $attributeId,
                    $attribute_value_id,
                    $language_id,
                    $valueData['value']
                );
            }
        }

        $this->clearCache();
        return $attributeId;
    }

    /**
     * @param int $attributeId
     * @param array $data
     *
     * @throws AException
     */
    public function updateAttribute($attributeId, array $data)
    {
        //Note: update is done per 1 language
        $languageId = $this->language->getContentLanguageID();
        $fields = [
            'attribute_type_id',
            'attribute_group_id',
            'attribute_parent_id',
            'element_type',
            'required',
            'sort_order',
            'settings',
            'status',
            'regexp_pattern',
        ];
        $elementsWithOptions = HtmlElementFactory::getElementsWithOptions();
        $attribute = $this->getAttribute((int) $attributeId, $languageId);

        //check if we change the element type and clean options if it does not require it
        if (isset($data['element_type']) && $data['element_type'] != $attribute['element_type']) {
            if (!in_array($data['element_type'], $elementsWithOptions)) {
                $sql = "DELETE FROM " . $this->db->table("global_attributes_value_descriptions") . "
                        WHERE attribute_id = '" . (int) $attributeId . "'";
                $this->db->query($sql);
                $sql = "DELETE FROM " . $this->db->table("global_attributes_values") . "
                        WHERE attribute_id = '" . (int) $attributeId . "'";
                $this->db->query($sql);
            }
        }

        if (has_value($data['settings'])) {
            $data['settings'] = serialize($data['settings']);
        }

        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                if (in_array($f, ['attribute_parent_id', 'attribute_group_id'])) {
                    $update[] = $f . " = " . $this->db->intOrNull($data[$f]);
                } else {
                    $update[] = $f . " = '" . $this->db->escape($data[$f]) . "'";
                }
            }
        }
        if (!empty($update)) {
            $sql = "UPDATE " . $this->db->table("global_attributes") . "
                    SET " . implode(',', $update) . "
                    WHERE attribute_id = '" . (int) $attributeId . "'";
            $this->db->query($sql);
        }

        $update = [];
        if (isset($data['name'])) {
            $update['name'] = $data['name'];
        }
        if (isset($data['error_text'])) {
            $update['error_text'] = $data['error_text'];
        }
        if (isset($data['placeholder'])) {
            $update['placeholder'] = $data['placeholder'];
        }

        $this->language->replaceDescriptions(
            'global_attributes_descriptions',
            ['attribute_id' => (int) $attributeId],
            [$languageId => $update]
        );

        $insertedValues = [];
        //Update Attribute Values
        if (!empty($data['values']) && in_array($data['element_type'], $elementsWithOptions)) {
            foreach ($data['values'] as $attrValueId => $valueData) {
                //Check if new or update
                if ($data['attribute_value_ids'][$attrValueId] == 'delete') {
                    //delete the description
                    $this->deleteAllAttributeValueDescriptions($attrValueId);
                    //delete value if no other language
                    $this->deleteAttributeValues($attrValueId);
                } else {
                    if (str_starts_with($attrValueId, 'new')) {
                        // New need to create
                        $attributeValueId = $this->addAttributeValue($attributeId, $valueData);
                        $insertedValues[$attributeValueId] = [
                            'id'         => $attributeValueId,
                            'value'      => $valueData['value'],
                            'sort_order' => $valueData['sort_order'],
                        ];
                        if ($attributeValueId) {
                            $this->addAttributeValueDescription(
                                $attributeId,
                                $attributeValueId,
                                $languageId,
                                $valueData['value']
                            );
                        }
                    } elseif ($valueData) {
                        //Existing need to update
                        $this->updateAttributeValue($attrValueId, $valueData);
                        $this->updateAttributeValueDescription(
                            $attributeId, $attrValueId, $languageId, $valueData['value']
                        );
                    }
                }
            }
        }

        $this->clearCache();
        return $insertedValues ? : true;
    }

    /**
     * @param int $attributeId
     * @param array $data
     *
     * @return bool|int
     * @throws AException
     */
    public function addAttributeValue($attributeId, $data = [])
    {
        if (!$attributeId || !$data) {
            return false;
        }
        $upd = [];
        $allowed = ['txt_id', 'price_modifier', 'price_prefix', 'sort_order'];
        foreach ($data as $key => $value) {
            if (!in_array($key, $allowed)) {
                continue;
            }
            if ($key == 'sort_order') {
                $value = (int) $value;
            }
            if ($key == 'price_modifier') {
                $value = preformatFloat((string) $value, $this->language->get('decimal_point'));
            }
            if ($key == 'txt_id') {
                $upd[] = $key . " = " . $this->db->stringOrNull($value);
            } else {
                $upd[] = $key . " = '" . $this->db->escape($value) . "'";
            }
        }

        $sql = "INSERT INTO " . $this->db->table("global_attributes_values") . " 
                SET attribute_id = '" . (int) $attributeId . "',
                " . implode(', ', $upd);
        $this->db->query($sql);
        return $this->db->getLastId();
    }

    /**
     * @param int $attributeValueId
     *
     * @return bool
     * @throws AException
     */
    public function deleteAttributeValues($attributeValueId)
    {
        if (empty($attributeValueId)) {
            return false;
        }
        //Delete global_attributes_values that have no values left
        $sql = "DELETE FROM " . $this->db->table("global_attributes_values") . "
                WHERE attribute_value_id = '" . (int) $attributeValueId . "'
                    AND attribute_value_id NOT IN
                        (
                            SELECT attribute_value_id 
                            FROM " . $this->db->table("global_attributes_value_descriptions") . "
                            WHERE attribute_value_id = '" . (int) $attributeValueId . "'
                        )";
        $this->db->query($sql);
        $this->clearCache();
        return true;
    }

    /**
     * @param int $attributeValueId
     * @param array $data
     *
     * @return bool
     * @throws AException
     */
    public function updateAttributeValue($attributeValueId, $data = [])
    {
        if (empty($attributeValueId)) {
            return false;
        }

        $allowed = ['txt_id', 'price_modifier', 'price_prefix', 'sort_order'];
        $sql = "UPDATE " . $this->db->table("global_attributes_values") . " 
                SET ";
        $upd = [];
        foreach ($data as $key => $value) {
            if (!in_array($key, $allowed)) {
                continue;
            }
            if ($key == 'sort_order') {
                $value = (int) $value;
            }
            if ($key == 'price_modifier') {
                $value = preformatFloat((string) $value, $this->language->get('decimal_point'));
            }
            if ($key == 'txt_id') {
                $upd[] = $key . " = " . $this->db->stringOrNull($value);
            } else {
                $upd[] = $key . " = '" . $this->db->escape($value) . "'";
            }
        }
        $sql .= implode(', ', $upd)
            . " WHERE attribute_value_id = '" . (int) $attributeValueId . "'";
        $this->db->query($sql);
        $this->clearCache();
        return true;
    }

    /**
     * @param int $attributeId
     * @param int $attributeValueId
     * @param int $languageId
     * @param string $value
     *
     * @return bool
     * @throws AException
     */
    public function addAttributeValueDescription($attributeId, $attributeValueId, $languageId, $value)
    {
        if (empty($attributeId) || empty($attributeValueId) || empty($languageId)) {
            return false;
        }

        $this->language->replaceDescriptions(
            'global_attributes_value_descriptions',
            ['attribute_id' => (int) $attributeId, 'attribute_value_id' => (int) $attributeValueId],
            [$languageId => ['value' => $value]]
        );

        $this->clearCache();
        return true;
    }

    /**
     * @param int $attributeId
     * @param int $attributeValueId
     * @param int $languageId
     * @param string $value
     *
     * @return bool
     * @throws AException
     */
    public function updateAttributeValueDescription($attributeId, $attributeValueId, $languageId, $value)
    {
        if (empty($attributeId) || empty($attributeValueId) || empty($languageId)) {
            return false;
        }

        //Delete and add operation
        $this->deleteAttributeValueDescription($attributeValueId, $languageId);
        $this->addAttributeValueDescription($attributeId, $attributeValueId, $languageId, $value);

        $this->clearCache();
        return true;
    }

    /**
     * @param int $attributeValueId
     *
     * @return bool
     * @throws AException
     */
    public function deleteAllAttributeValueDescriptions($attributeValueId)
    {
        if (empty($attributeValueId)) {
            return false;
        }
        $this->language->deleteDescriptions(
            'global_attributes_value_descriptions',
            ['attribute_value_id' => (int) $attributeValueId]
        );
        $this->clearCache();
        return true;
    }

    /**
     * @param int $attributeValueId
     * @param int $languageId
     *
     * @return bool
     * @throws AException
     */
    public function deleteAttributeValueDescription($attributeValueId, $languageId)
    {
        if (empty($attributeValueId) || empty($languageId)) {
            return false;
        }

        $this->language->deleteDescriptions(
            'global_attributes_value_descriptions',
            [
                'attribute_value_id' => (int) $attributeValueId,
                'language_id'        => (int) $languageId,
            ]
        );
        $this->clearCache();
        return true;
    }

    /**
     * @param int $groupId
     *
     * @void
     * @throws AException
     */
    public function deleteAttributeGroup($groupId)
    {
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes_groups") . "
                          WHERE attribute_group_id = '" . (int) $groupId . "' "
        );
        $this->db->query(
            "DELETE FROM " . $this->db->table("global_attributes_groups_descriptions") . "
                           WHERE attribute_group_id = '" . (int) $groupId . "' "
        );
        $this->db->query(
            "UPDATE " . $this->db->table("global_attributes") . "
                SET attribute_group_id = ''
                 WHERE attribute_group_id = '" . (int) $groupId . "' "
        );
        $this->clearCache();
    }

    /**
     * @param array $data
     *
     * @return int
     * @throws AException
     */
    public function addAttributeGroup(array $data)
    {
        $this->db->query(
            "INSERT INTO " . $this->db->table("global_attributes_groups") . "
             SET sort_order = '" . (int) $data['sort_order'] . "',
                 status = '" . (int) $data['status'] . "' "
        );

        $groupId = $this->db->getLastId();
        $languageId = $this->language->getContentLanguageID();

        $this->language->replaceDescriptions(
            'global_attributes_groups_descriptions',
            ['attribute_group_id' => (int) $groupId],
            [$languageId => ['name' => $data['name']]]
        );
        $this->clearCache();
        return $groupId;
    }

    /**
     * @param int $groupId
     * @param array $data
     *
     * @throws AException
     */
    public function updateAttributeGroup($groupId, $data)
    {
        $fields = ['sort_order', 'status'];
        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[] = $f . " = '" . (int) $data[$f] . "'";
            }
        }
        if (!empty($update)) {
            $this->db->query(
                "UPDATE " . $this->db->table("global_attributes_groups") . "
                    SET " . implode(',', $update) . "
                    WHERE attribute_group_id = '" . (int) $groupId . "'"
            );
        }

        if (!empty($data['name'])) {
            $languageId = $this->language->getContentLanguageID();
            $this->language->replaceDescriptions(
                'global_attributes_groups_descriptions',
                ['attribute_group_id' => (int) $groupId],
                [$languageId => ['name' => $data['name']]]
            );
        }
        $this->clearCache();
    }

    /**
     * Get details about a given group for attributes
     *
     * @param int $groupId
     * @param int $languageId
     *
     * @return array
     * @throws AException
     */
    public function getAttributeGroup($groupId, $languageId = 0)
    {
        if (!$languageId) {
            $languageId = $this->config->get('storefront_language_id');
        }

        $query = $this->db->query(
            "
            SELECT gag.*, gagd.name
            FROM " . $this->db->table("global_attributes_groups") . " gag
            LEFT JOIN " . $this->db->table("global_attributes_groups_descriptions") . " gagd
                ON ( gag.attribute_group_id = gagd.attribute_group_id 
                    AND gagd.language_id = '" . (int) $languageId . "' )
            WHERE gag.attribute_group_id = '" . (int) $groupId . "'"
        );
        return $query->row;
    }

    /**
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function getAttributeGroups(?array $data = [])
    {
        if (!$data['language_id']) {
            $data['language_id'] = $this->config->get('storefront_language_id');
        }

        $sql = "SELECT gag.*, gagd.name
                FROM " . $this->db->table("global_attributes_groups") . " gag
                LEFT JOIN " . $this->db->table("global_attributes_groups_descriptions") . " gagd
                    ON ( gag.attribute_group_id = gagd.attribute_group_id 
                        AND gagd.language_id = '" . (int) $data['language_id'] . "' )";

        $sort_data = [
            'gagd.name',
            'gag.sort_order',
            'gag.status',
        ];

        if (isset($data['sort']) && in_array($data['sort'], $sort_data)) {
            $sql .= " ORDER BY " . $data['sort'];
        } else {
            $sql .= " ORDER BY gag.sort_order, gagd.name ";
        }

        if (isset($data['order']) && ($data['order'] == 'DESC')) {
            $sql .= " DESC";
        } else {
            $sql .= " ASC";
        }

        if (isset($data['start']) || isset($data['limit'])) {
            if ($data['start'] < 0) {
                $data['start'] = 0;
            }

            if ($data['limit'] < 1) {
                $data['limit'] = 20;
            }

            $sql .= " LIMIT " . (int) $data['start'] . "," . (int) $data['limit'];
        }

        $query = $this->db->query($sql);

        return $query->rows;
    }

    /**
     * @param array $data
     *
     * @return int
     * @throws AException
     */
    public function getTotalAttributeGroups(?array $data = [])
    {
        if (!$data['language_id']) {
            $data['language_id'] = $this->config->get('storefront_language_id');
        }

        $sql = "SELECT gag.*, gagd.name
                FROM " . $this->db->table("global_attributes_groups") . " gag
                LEFT JOIN " . $this->db->table("global_attributes_groups_descriptions") . " gagd
                    ON ( gag.attribute_group_id = gagd.attribute_group_id 
                        AND gagd.language_id = '" . (int) $data['language_id'] . "' )";

        $query = $this->db->query($sql);
        return $query->num_rows;
    }

    /**
     * @param int $attributeId
     * @param int $languageId
     *
     * @return array|null
     * @throws AException
     */
    public function getAttribute($attributeId, $languageId = 0)
    {
        $attributeId = (int) $attributeId;
        if (!$attributeId) {
            return [];
        }
        $languageId = (int) $languageId ? : $this->language->getContentLanguageID();

        $query = $this->db->query(
            "SELECT ga.*, gad.name, gad.error_text, gad.placeholder
            FROM " . $this->db->table("global_attributes") . " ga
            LEFT JOIN " . $this->db->table("global_attributes_descriptions") . " gad
                ON ( ga.attribute_id = gad.attribute_id AND gad.language_id = " . $languageId . " )
            WHERE ga.attribute_id = " . $attributeId
        );
        $output = $query->row;
        //calculate children count by separate SQL because of the extendability of ga table in the future.
        if ($output) {
            $query = $this->db->query(
                "SELECT COUNT(ga.attribute_id) AS children_count
                FROM " . $this->db->table("global_attributes") . " ga
                WHERE ga.attribute_parent_id = " . $attributeId
            );
            $output['children_count'] = (int) $query->row['children_count'];
        }
        return $output;
    }

    /**
     * @param int $attributeId
     *
     * @return array
     * @throws AException
     */
    public function getAttributeDescriptions($attributeId)
    {
        $query = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("global_attributes_descriptions") . "
            WHERE attribute_id = '" . $this->db->escape($attributeId) . "'"
        );
        $result = [];
        foreach ($query->rows as $row) {
            $result[$row['language_id']] = [
                'name'        => $row['name'],
                'error_text'  => $row['error_text'],
                'placeholder' => $row['placeholder'],
            ];
        }
        return $result;
    }

    /**
     * @param int $attributeId
     * @param int $languageId
     *
     * @return array
     * @throws AException
     */
    public function getAttributeValues($attributeId, $languageId = 0)
    {
        if (!$languageId) {
            $languageId = $this->language->getContentLanguageID();
        }
        $query = $this->db->query(
            "SELECT ga.*, gad.value
            FROM " . $this->db->table("global_attributes_values") . " ga
            LEFT JOIN " . $this->db->table("global_attributes_value_descriptions") . " gad
               ON ( ga.attribute_value_id = gad.attribute_value_id AND gad.language_id = '" . (int) $languageId . "' )
            WHERE ga.attribute_id = " . (int) $attributeId . "
            ORDER BY sort_order"
        );
        return $query->rows;
    }

    /**
     * @param int $attributeValueId
     *
     * @return array
     * @throws AException
     */
    public function getAttributeValueDescriptions($attributeValueId)
    {
        $query = $this->db->query(
            "SELECT *
            FROM " . $this->db->table("global_attributes_value_descriptions") . "
            WHERE attribute_value_id = '" . $this->db->escape($attributeValueId) . "'"
        );
        return array_column($query->rows, 'value', 'language_id');
    }

    /**
     * @param array $data
     * @param int $languageId
     * @param null|int $attributeParentId
     * @param string $mode
     *
     * @return array|int
     * @throws AException
     */
    public function getAttributes($data = [], $languageId = 0, ?int $attributeParentId = null, string $mode = 'default')
    {
        $languageId = (int) $languageId ? : $this->language->getContentLanguageID();

        //Prepare filter config
        $filterParams = ['attribute_parent_id', 'status'];
        if (!has_value($data['attribute_type_id'])) {
            $filterParams[] = 'attribute_type_id'; // to prevent ambiguous fields in sql query
        }
        //Build a query string based on GET params first
        $filterForm = new AFilter(['method' => 'get', 'filter_params' => $filterParams]);
        //Build final filter
        $gridFilterParams = ['name' => 'gad.name', 'type_name' => 'gatd.type_name'];
        $filter_grid = new AFilter(
            [
                'method'                   => 'post',
                'grid_filter_params'       => $gridFilterParams,
                'additional_filter_string' => $filterForm->getFilterString(),
            ]
        );
        $filterData = $filter_grid->getFilterData();
        $data = array_merge($filterData, $data);

        if ($mode == 'total_only') {
            $total_sql = 'count(*) as total';
        } else {
            $total_sql =
                $this->db->getSqlCalcTotalRows() . " ga.*, gad.name, gad.error_text, gad.placeholder, gatd.type_name ";
        }

        $sql = "SELECT " . $total_sql . "
                FROM " . $this->db->table("global_attributes") . " ga
                LEFT JOIN " . $this->db->table("global_attributes_descriptions") . " gad
                    ON ( ga.attribute_id = gad.attribute_id AND gad.language_id = '" . (int) $languageId . "' )
                LEFT JOIN " . $this->db->table("global_attributes_type_descriptions") . " gatd
                    ON ( gatd.attribute_type_id = ga.attribute_type_id AND gatd.language_id = '" . (int) $languageId . "' )
                WHERE 1=1 ";
        if (!empty($data['search'])) {
            $sql .= " AND " . $data['search'];
        }
        if (!empty($data['subsql_filter'])) {
            $sql .= " AND " . $data['subsql_filter'];
        }

        if (!$attributeParentId && is_int($attributeParentId)) {
            $sql .= " AND ga.attribute_parent_id IS NULL ";
        } elseif ($attributeParentId) {
            $sql .= " AND ga.attribute_parent_id = " . (int) $attributeParentId;
        }

        if (!empty($data['attribute_type_id'])) {
            $sql .= " AND ga.attribute_type_id = " . (int) $data['attribute_type_id'];
        }

        if ($mode == 'total_only') {
            $query = $this->db->query($sql);
            return $query->row['total'];
        }

        $sort_data = [
            'name'       => 'gad.name',
            'sort_order' => 'ga.sort_order',
            'status'     => 'ga.status',
            'type_name'  => 'gatd.type_name',
        ];

        if (isset($data['sort']) && array_key_exists($data['sort'], $sort_data)) {
            $sql .= " ORDER BY " . $sort_data[$data['sort']];
        } else {
            $sql .= " ORDER BY ga.sort_order, gad.name ";
        }

        if (isset($data['order']) && (strtoupper($data['order']) == 'DESC')) {
            $sql .= " DESC";
        } else {
            $sql .= " ASC";
        }

        if (has_value($data['start']) || has_value($data['limit'])) {
            if ($data['start'] < 0) {
                $data['start'] = 0;
            }

            if ($data['limit'] < 1) {
                $data['limit'] = 20;
            }

            $sql .= " LIMIT " . (int) $data['start'] . "," . (int) $data['limit'];
        }

        $query = $this->db->query($sql);
        $output = $query->rows;
        if ($output) {
            $output[0]['total_num_rows'] = $this->db->getTotalNumRows();
        }
        return $output;
    }

    /**
     * @param array $data
     * @param int $languageId
     * @param null $attributeParentId
     *
     * @return int
     * @throws AException
     */
    public function getTotalAttributes($data = [], $languageId = 0, $attributeParentId = null)
    {
        return $this->getAttributes($data, $languageId, $attributeParentId, 'total_only');
    }

    /**
     * @return array
     * @throws AException
     */
    public function getLeafAttributes()
    {
        $query = $this->db->query(
            "SELECT t1.attribute_id as attribute_id
            FROM " . $this->db->table("global_attributes") . " AS t1
            LEFT JOIN " . $this->db->table("global_attributes") . " as t2
                ON t1.attribute_id = t2.attribute_parent_id
            WHERE t2.attribute_id IS NULL"
        );
        return array_column($query->rows, 'attribute_id', 'attribute_id');
    }

    /**
     * common method for external validation of attribute
     *
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function validateAttributeCommonData(array $data = [])
    {
        $this->error = [];
        $this->load->language('catalog/attribute');
        // required
        if (empty($data['attribute_type_id'])) {
            $this->error['attribute_type'] = $this->language->get('error_required') . ': "attribute_type_id"';
        }
        // required
        if ((mb_strlen($data['name']) < 2) || (mb_strlen($data['name']) > 64)) {
            $this->error['name'] = $this->language->get('error_attribute_name');
        }
        // not required
        if (mb_strlen($data['error_text']) > 255) {
            $this->error['error_text'] = $this->language->get('error_error_text');
        }
        // required
        if (empty($data['element_type'])) {
            $this->error['element_type'] = $this->language->get('error_required') . ': "element_type"';
        }
        if (has_value($data['regexp_pattern'])) {
            if (@preg_match($data['regexp_pattern'], "AbanteCart") === false) {
                $this->error['regexp_pattern'] = $this->language->get('error_regexp_pattern');
            }
        }
        $this->extensions->hk_ValidateData($this, [__FUNCTION__]);
        return $this->error;
    }

    /**
     * @param int $attrId
     * @param array $data
     *
     * @return array
     * @throws AException
     */
    public function validateAttributeValues(int $attrId, array $data)
    {
        $attrId = (int) $attrId;
        $this->error = [];
        $this->load->language('catalog/attribute');

        //txt_id can be absent (for example, download attributes form does not have this field)
        $txtIds = array_map(
            fn($row) => is_array($row) ? (string) ($row['txt_id'] ?? '') : '',
            $data
        );
        $filteredTxtIds = array_filter($txtIds);
        if (count($filteredTxtIds) != count(array_unique($filteredTxtIds))) {
            $this->error['txt_id'] = $this->language->get('error_not_unique');
        }

        if (!$this->error && $txtIds) {
            $escapedTxtIds = array_map([$this->db, 'escape'], $txtIds);
            $sql = "SELECT gv.*, gad.name 
                    FROM `" . $this->db->table("global_attributes_values") . "` gv
                    LEFT JOIN  `" . $this->db->table("global_attributes_descriptions") . "` gad
                        ON (gad.attribute_id = gv.attribute_id 
                            AND gad.language_id = '" . (int) $this->language->getContentLanguageID() . "')
                    WHERE `txt_id` IN ('" . implode("','", $escapedTxtIds) . "')";
            if ($attrId) {
                $sql .= " AND gv.attribute_id <> " . (int) $attrId;
            }
            $exists = $this->db->query($sql);
            if ($exists->num_rows) {
                $this->error['txt_id'] = $this->language->get('error_not_unique') . " (";
                $dd = [];
                foreach ($exists->rows as $row) {
                    $dd[] = '<a target="_blank" href="'
                        . $this->html->getSecureUrl(
                            'catalog/attribute/update',
                            '&attribute_id=' . $row['attribute_id']
                        ) . '">'
                        . $row['name'] . '</a>';
                }
                $this->error['txt_id'] .= implode(', ', $dd) . " )";
            } else {
                $sql = "SELECT gv.* 
                        FROM `" . $this->db->table("global_attributes_values") . "` gv                        
                        WHERE `txt_id` IN ('" . implode("','", $escapedTxtIds) . "') 
                            AND gv.attribute_id = " . (int) $attrId;
                $exists = $this->db->query($sql);
                $saved = array_column($exists->rows, 'txt_id', 'attribute_value_id');
                foreach ($saved as $attrValueId => $txt_id) {
                    foreach ($txtIds as $key => $value) {
                        if (!$value) {
                            continue;
                        }
                        if ($txt_id === $value && $key != $attrValueId) {
                            $this->error['txt_id'] = $this->language->get('error_not_unique');
                            break 2;
                        }
                    }
                }
            }
        }

        $this->extensions->hk_ValidateData($this, [__FUNCTION__]);
        return $this->error;
    }
}
