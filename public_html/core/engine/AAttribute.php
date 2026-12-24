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
 */ /** @noinspection SqlResolve */
/**
 * Class to handle access to global attributes
 *
 * @property ALanguageManager $language
 * @property ADB $db
 * @property ACache $cache
 * @property AConfig $config
 * @property ARequest $request
 * @property ASession $session
 * @property ALoader $load
 */
class AAttribute
{
    /**
     * @var registry - access to application registry
     */
    protected $registry;
    private $attributes = [];
    private $attribute_types = [];
    public $errors = [];
    /**
     * @var array of core attribute types controllers
     */
    private $core_attribute_types_controllers = [
        'responses/catalog/attribute/getProductOptionSubform',
        'responses/catalog/attribute/getDownloadAttributeSubform',
    ];

    /**
     * @param string $attributeType
     * @param int $languageId
     *
     * @throws AException
     */
    public function __construct($attributeType = '', $languageId = 0)
    {
        $this->registry = Registry::getInstance();
        $this->errors = [];
        $this->loadAttributeTypes($languageId);
        //Preload the data with attributes for given $attribute type
        if ($attributeType) {
            $this->loadAttributes($this->getAttributeTypeID($attributeType), $languageId);
        }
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
     * @param string $key - key to save data in registry
     * @param mixed $value - key to save data in registry
     *
     */
    public function __set($key, $value)
    {
        $this->registry->set($key, $value);
    }

    /**
     * @param int $languageId
     *
     * @return void
     * @throws AException
     */
    private function loadAttributeTypes($languageId = 0): void
    {
        //Load attribute types from DB or cache.
        if (!$languageId) {
            $languageId = (int)$this->config->get('storefront_language_id');
        }
        $storeId = (int)$this->config->get('config_store_id');
        $cacheKey = 'attribute.types.store_' . $storeId . '_lang_' . (int)$languageId;
        $attributeTypes = $this->cache->pull($cacheKey);
        if ($attributeTypes !== false) {
            $this->attribute_types = $attributeTypes;
            return;
        }
        $query = $this->db->query(
            "SELECT at.*, gatd.type_name
            FROM " . $this->db->table("global_attributes_types") . " at
            LEFT JOIN " . $this->db->table("global_attributes_type_descriptions") . " gatd
                ON (gatd.attribute_type_id = at.attribute_type_id 
                    AND gatd.language_id = " . (int)$languageId . ")
            WHERE at.status = 1 order by at.sort_order"
        );
        if (!$query->num_rows) {
            return;
        }

        $this->cache->push($cacheKey, $query->rows);

        $this->attribute_types = $query->rows;
    }

    /**
     * load all the attributes for specified type
     *
     * @param int $attributeTypeId
     * @param int $languageId
     *
     * @return void
     * @throws AException
     */
    private function loadAttributes($attributeTypeId, $languageId = 0): void
    {
        //Load attributes from DB or cache. If load from DB, cache.
        // group attribute and sort by attribute_group_id (if any) and sort by attribute inside the group.
        $this->attributes = [];
        if (!$languageId) {
            $languageId = $this->config->get('storefront_language_id');
        }
        $store_id = (int)$this->config->get('config_store_id');

        $cache_key = 'attributes.' . $attributeTypeId;
        $cache_key = preg_replace('/[^a-zA-Z0-9.]/', '', $cache_key)
            . '.store_' . $store_id . '_lang_' . (int)$languageId;
        $attributes = $this->cache->pull($cache_key);
        if ($attributes !== false) {
            $this->attributes = $attributes;
            return;
        }

        $query = $this->db->query(
            "SELECT ga.*, gad.name
            FROM " . $this->db->table("global_attributes") . " ga
            LEFT JOIN " . $this->db->table("global_attributes_descriptions") . " gad
                ON ( ga.attribute_id = gad.attribute_id 
                    AND gad.language_id = '" . (int)$languageId . "' )
            WHERE ga.attribute_type_id = '" . $this->db->escape($attributeTypeId) . "' 
                AND ga.status = 1
            ORDER BY ga.sort_order"
        );
        $this->attributes = array_column($query->rows, null, 'attribute_id');
        $this->cache->push($cache_key, $this->attributes);
    }

    /**
     * @return array
     */
    public function getAttributes()
    {
        return $this->attributes;
    }

    /**
     * Get details about given group for attributes
     *
     * @param int $groupId
     * @param int $languageId
     *
     * @return array
     * @throws AException
     */
    public function getActiveAttributeGroup($groupId, $languageId = 0)
    {
        if (!$languageId) {
            $languageId = $this->config->get('storefront_language_id');
        }

        $query = $this->db->query(
            "SELECT gag.*, gagd.name
            FROM " . $this->db->table("global_attributes_groups") . " gag
            LEFT JOIN " . $this->db->table("global_attributes_groups_descriptions") . " gagd
                ON ( gag.attribute_group_id = gagd.attribute_group_id 
                    AND gagd.language_id = '" . (int)$languageId . "' )
            WHERE gag.attribute_group_id = '" . $this->db->escape($groupId) . "' 
                AND gag.status = 1
            ORDER BY gag.sort_order"
        );

        return $query->row;
    }

    /**
     * Get array of all available attribute types
     *
     * @return array
     */
    public function getAttributeTypes()
    {
        return $this->attribute_types;
    }

    /**
     * Get array of all core attribute types controllers (for recognizing of core attribute types)
     *
     * @return array
     */
    public function getCoreAttributeTypesControllers()
    {
        return $this->core_attribute_types_controllers;
    }

    /**
     * @param string $type
     *
     * @return null | int
     * Get attribute type id based on attribute type_key
     */
    public function getAttributeTypeID($type)
    {
        foreach ($this->attribute_types as $attributeType) {
            if ($attributeType['type_key'] == $type) {
                return $attributeType['attribute_type_id'];
            }
        }
        return null;
    }

    /**
     * @param string $type
     *
     * @return array
     * Get attribute type data based on attribute type_key
     */
    public function getAttributeTypeInfo($type)
    {
        foreach ($this->attribute_types as $attributeType) {
            if ($attributeType['type_key'] == $type) {
                return $attributeType;
            }
        }
        return [];
    }

    /**
     * @param int $typeId
     *
     * @return array
     * Get attribute type data based on attribute type id
     */
    public function getAttributeTypeInfoById($typeId)
    {
        foreach ($this->attribute_types as $attribute_type) {
            if ($attribute_type['attribute_type_id'] == $typeId) {
                return $attribute_type;
            }
        }
        return [];
    }

    /**
     * @param  int $attributeId
     * Returns total count of children for the attribute. No children - return 0
     *
     * @return int
     * @throws AException
     */
    public function totalChildren($attributeId)
    {
        $sql = "SELECT count(*) as total_count
                FROM " . $this->db->table('global_attributes') . "
                WHERE attribute_parent_id = '" . (int)$attributeId . "'";
        $attributeData = $this->db->query($sql);
        return (int)$attributeData->row['total_count'];
    }

    /**
     * load all the attributes for specified type
     *
     * @param string $attributeType
     * @param int $languageId - Language id. default 0 (english)
     * @param int $attributeParentId - Parent attribute ID if any. Default 0 (parent)
     *
     * @return array
     * @throws AException
     */
    public function getAttributesByType($attributeType, $languageId = 0, $attributeParentId = 0)
    {
        if (empty($this->attributes)) {
            $this->loadAttributes($this->getAttributeTypeID($attributeType), $languageId);
        }
        if ($attributeParentId == 0) {
            return $this->attributes;
        } else {
            $children = [];
            foreach ($this->attributes as $attribute) {
                if ($attribute['attribute_parent_id'] == $attributeParentId) {
                    $children[] = $attribute;
                }
            }
            return $children;
        }
    }

    /**
     * get attribute connected to option
     *
     * @param int $optionId
     *
     * @return null
     * @throws AException
     */
    public function getAttributeByProductOptionId($optionId)
    {
        $sql = "SELECT attribute_id
                FROM " . $this->db->table("product_options") . "
                WHERE product_option_id = '" . (int)$optionId . "' 
                    AND attribute_id != 0";
        $attributeId = (int)$this->db->query($sql)->row['attribute_id'];
        if ($attributeId) {
            return $this->getAttribute($attributeId);
        } else {
            return null;
        }
    }

    /**
     * @param $attributeId - load attribute with id=$attribute_id
     *
     * @return array
     */
    public function getAttribute($attributeId)
    {
        if (empty($this->attributes)) {
            return [];
        }

        foreach ($this->attributes as $attribute) {
            if ($attribute['attribute_id'] == $attributeId) {
                if (has_value($attribute['settings'])) {
                    $attribute['settings'] = unserialize($attribute['settings']);
                }
                return $attribute;
            }
        }
        return [];
    }

    /**
     * @param     $attributeId - load all the attribute values and descriptions for specified attribute id
     * @param int $languageId - Language id. default 0 (english)
     *
     * @return array
     * @throws AException
     */
    public function getAttributeValues($attributeId, $languageId = 0)
    {
        if (!(int)$languageId) {
            $languageId = $this->language->getLanguageID();
        }
        $storeId = (int)$this->config->get('config_store_id');
        //get attribute values
        $cacheKey = 'attribute.values.' . $attributeId;
        $cacheKey = preg_replace('/[^a-zA-Z0-9.]/', '', $cacheKey)
            . '.store_' . $storeId
            . '_lang_' . $languageId;
        $attributeValues = $this->cache->pull($cacheKey);
        if ($attributeValues !== false) {
            return $attributeValues;
        }

        $query = $this->db->query(
            "SELECT gav.sort_order, gav.attribute_value_id, gavd.*
            FROM " . $this->db->table("global_attributes_values") . " gav
            LEFT JOIN " . $this->db->table("global_attributes_value_descriptions") . " gavd
                ON ( gav.attribute_value_id = gavd.attribute_value_id 
                    AND gavd.language_id = '" . (int)$languageId . "' )
            WHERE gav.attribute_id = '" . $this->db->escape($attributeId) . "'
            order by gav.sort_order"
        );
        $attributeValues = $query->rows;
        $this->cache->push($cacheKey, $attributeValues);
        return $attributeValues;
    }

    /**
     * method for validation of data based on global attributes requirements
     *
     * @param array $data - usually it's a $_POST
     *
     * @return array - array with error text for each of invalid field data
     * @throws AException
     */
    public function validateAttributeData(?array $data = [])
    {
        $data = $data ?? [];
        $errors = [];
        $this->load->language('catalog/attribute'); // load language for file upload text errors
        foreach ($this->attributes as $attributeData) {
            // for multi-value required fields
            if (in_array($attributeData['element_type'], HtmlElementFactory::getMultivalueElements())
                && !sizeof((array)$data[$attributeData['attribute_id']])
                && $attributeData['required'] == '1'
            ) {
                $errors[$attributeData['attribute_id']] = $this->language->get('entry_required')
                    . ' '
                    . $attributeData['name'];
            }
            // for required string values
            if ($attributeData['required'] == '1' && !in_array($attributeData['element_type'], ['K', 'U'])) {
                if (!is_array($data[$attributeData['attribute_id']])) {
                    $data[$attributeData['attribute_id']] = trim($data[$attributeData['attribute_id']]);
                    if ($data[$attributeData['attribute_id']] == '') {    //if empty string!
                        $errors[$attributeData['attribute_id']] = $this->language->get('entry_required')
                            . ' '
                            . $attributeData['name'];
                    }
                } else {
                    if (!$data[$attributeData['attribute_id']]) {    // if empty array
                        $errors[$attributeData['attribute_id']] = $this->language->get('entry_required')
                            . ' '
                            . $attributeData['name'];
                    }
                }
            }
            // check by regexp
            if (has_value($attributeData['regexp_pattern'])) {
                if (!is_array($data[$attributeData['attribute_id']])) { //for string value
                    if (!preg_match($attributeData['regexp_pattern'], $data[$attributeData['attribute_id']])) {
                        $errors[$attributeData['attribute_id']] .= ' ' . $attributeData['error_text'];
                    }
                } else { // for array's values
                    foreach ($data[$attributeData['attribute_id']] as $dd) {
                        if (!preg_match($attributeData['regexp_pattern'], $dd)) {
                            $errors[$attributeData['attribute_id']] .= ' ' . $attributeData['error_text'];
                            break;
                        }
                    }
                }
            }

            //for captcha
            if ($attributeData['element_type'] == 'K'
                && (!isset($this->session->data['captcha'])
                    || $this->session->data['captcha'] != $data[$attributeData['attribute_id']])
            ) {
                $errors[$attributeData['attribute_id']] = $this->language->get('error_captcha');
            }
            // for file
            if ($attributeData['element_type'] == 'U'
                && ($this->request->files[$attributeData['attribute_id']]['tmp_name']
                    || $attributeData['required'] == '1')
            ) {
                $fm = new AFile();
                $filePathInfo = $fm->getUploadFilePath(
                    $data['settings']['directory'],
                    $this->request->files[$attributeData['attribute_id']]['name']
                );
                $file_data = [
                    'name'     => $filePathInfo['name'],
                    'path'     => $filePathInfo['path'],
                    'type'     => $this->request->files[$attributeData['attribute_id']]['type'],
                    'tmp_name' => $this->request->files[$attributeData['attribute_id']]['tmp_name'],
                    'error'    => $this->request->files[$attributeData['attribute_id']]['error'],
                    'size'     => $this->request->files[$attributeData['attribute_id']]['size'],
                ];

                $file_errors = $fm->validateFileOption($attributeData['settings'], $file_data);

                if ($file_errors) {
                    $errors[$attributeData['attribute_id']] .= implode(' ', $file_errors);
                }
            }
        }
        return $errors;
    }
}
