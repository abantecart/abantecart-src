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

/** @noinspection PhpUndefinedClassInspection */
/** @noinspection PhpMultipleClassDeclarationsInspection */
if (!defined('DIR_CORE')) {
    header('Location: static_pages/');
}

class ModelExtensionBannerManager extends Model
{
    /**
     * @param int $bannerId
     * @param int $languageId
     *
     * @return array
     * @throws AException
     */
    public function getBanner(int $bannerId, int $languageId = 0)
    {
        $bannerId = (int) $bannerId;
        $languageId = (int) $languageId;
        if (!$languageId) {
            $languageId = (int) $this->config->get('storefront_language_id');
        }

        $cache_key = 'banner.banner_id_' . $bannerId
            . '_store_' . (int) $this->config->get('config_store_id')
            . '_lang_' . $languageId;
        $ret_data = $this->cache->pull($cache_key);
        if ($ret_data !== false) {
            //return result 
            return $ret_data;
        }

        // check is description presents
        $sql = "SELECT DISTINCT language_id
                FROM " . $this->db->table("banner_descriptions") . " 
                WHERE banner_id='" . $bannerId . "'
                ORDER BY language_id ASC";
        $result = $this->db->query($sql);
        $counts = [];
        foreach ($result->rows as $row) {
            $counts[] = $row['language_id'];
        }
        if (!in_array($languageId, $counts)) {
            $languageId = $counts[0];
        }

        $sql = "SELECT  *
                FROM " . $this->db->table("banners") . "  b
                LEFT JOIN " . $this->db->table("banner_descriptions") . " bd 
                     ON bd.banner_id = b.banner_id AND bd.language_id = '" . $languageId . "'
                WHERE b.banner_id='" . $bannerId . "'";
        $result = $this->db->query($sql);
        $this->cache->push($cache_key, $result->row);
        return $result->row;
    }

    /**
     * @param int $customBlockId
     *
     * @return array
     * @throws AException
     */
    public function getBanners(int $customBlockId)
    {
        if (!$customBlockId) {
            return [];
        }
        
        $languageId = (int) $this->language->getLanguageID();

        //use the same date for cache key and sql to avoid showing expired banners from cache
        $today = date('Y-m-d');
        $cacheKey = 'banner.group.block_id_' . $customBlockId
            . '_store_' . (int) $this->config->get('config_store_id')
            . '_lang_' . $languageId
            . '_date_' . $today;
        $ret_data = $this->cache->pull($cacheKey);
        if ($ret_data !== false) {
            //return result 
            return $ret_data['banners'];
        }

        // get block info
        $blockInfo = (array) $this->layout->getBlockDescriptions($customBlockId);
        $content = $blockInfo[$languageId]['content'];
        if ($content) {
            $content = unserialize($content);
        } else {
            $content = current($blockInfo);
            $content = unserialize($content['content']);
        }
        $bannerGroupName = $content['banner_group_name'];

        $sql = "SELECT *
                FROM " . $this->db->table("banners") . " b
                LEFT JOIN " . $this->db->table("banner_descriptions") . " bd 
                    ON (b.banner_id = bd.banner_id)
                WHERE bd.language_id = '" . $languageId . "'
                    AND b.status='1'
                    AND ( COALESCE(b.`start_date`,'1970-01-01 00:00:00') <= '" . $this->db->escape($today) . "'
                            AND COALESCE(b.`end_date`,'2200-01-01 00:00:00') > '" . $this->db->escape($today) . "')
                        AND (`banner_group_name` = '" . $this->db->escape($bannerGroupName) . "'
                        OR b.banner_id IN (
                            SELECT DISTINCT id
                            FROM " . $this->db->table("custom_lists") . " 
                            WHERE custom_block_id = '" . $customBlockId . "' 
                                AND data_type='banner_id')
                            )
                ORDER BY `banner_group_name` ASC, b.sort_order ASC";
        $result = $this->db->query($sql);
        $this->cache->push($cacheKey, ['banners' => $result->rows]);
        return $result->rows;
    }

    /**
     * @param int $bannerId
     * @param int $type
     *
     * @return bool
     * @throws AException
     */
    public function writeBannerStat(int $bannerId, int $type = 1)
    {
        $bannerId = (int) $bannerId;
        $type = (int) $type;
        if(!$bannerId || !$type) {
            return false;
        }

        $userInfo = [
            'user_id'   => (is_object($this->user) ? $this->user->getId() : ''),
            'user_ip'   => $this->request->getRemoteIP(),
            'user_host' => $this->request->server['REMOTE_HOST'] ?? '',
            'rt'        => $this->request->get['rt'],
        ];

        $sql = "INSERT INTO " . $this->db->table("banner_stat") . " 
                    (`banner_id`, `type`, `store_id`, `user_info`)
                VALUES ('" . $bannerId . "',
                        '" . $type . "',
                        '" . (int) $this->config->get('config_store_id') . "',
                        '" . $this->db->escape(serialize($userInfo)) . "')";
        $this->db->query($sql);
        return true;
    }
}
