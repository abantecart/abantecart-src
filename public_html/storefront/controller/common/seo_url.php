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

class ControllerCommonSeoUrl extends AController
{
    protected $is_set_canonical = false;

    public $coreRoutes = [
        'product_id'      => 'pages/product/product',
        'path'            => 'pages/product/category',
        'manufacturer_id' => 'pages/product/manufacturer',
        'content_id'      => 'pages/content/content',
        'collection_id'   => 'pages/product/collection',
        'check_seo'       => 'pages/index/check_seo'
    ];

    public function main()
    {
        //init controller data
        $this->extensions->hk_InitData($this, __FUNCTION__);

        // redirect rules are checked before seo keywords
        $rt = $this->processRedirects();
        if ($rt) {
            unset($this->request->get['_route_']);
            $this->request->get['rt'] = str_starts_with($rt, 'pages/') ? substr($rt, 6) : $rt;
            $this->router->resetController($rt);
            return $this->dispatch($rt, $this->request->get);
        }

        if (isset($this->request->get['_route_'])) {
            $parts = array_map('mb_strtolower', array_filter(explode('/', $this->request->get['_route_'])));
            $cacheKey = 'url_aliases.' . implode('_', $parts);
            $seoQueries = $this->cache->pull($cacheKey);
            if($seoQueries === false) {
                $result = $this->db->query(
                    "SELECT query, keyword
                     FROM " . $this->db->table('url_aliases') . "
                     WHERE keyword IN ('" . implode("','", array_map([$this->db, 'escape'], $parts)) . "')"
                );
                $seoQueries = array_column($result->rows, 'query', 'keyword');
                $this->cache->push($cacheKey, $seoQueries);
            }            

            end($parts);
            $part = current($parts);
            if ($seoQueries[$part]) {
                //Note: query is a field containing area=id to identify location
                parse_str($seoQueries[$part], $httpQuery);
                $keys = $this->coreRoutes;
                unset($keys['path']);
                $keys = array_keys($keys);
                foreach($keys as $paramName)
                {
                    if ( isset($httpQuery[$paramName]) ) {
                        $this->request->get[$paramName] = $httpQuery[$paramName];
                        unset($httpQuery[$paramName]);
                    }
                }

                if ( isset($httpQuery['category_id']) ) {
                    /** @var ModelCatalogCategory $mdl */
                    $mdl = $this->loadModel('catalog/category');
                    if (!isset($this->request->get['path'])) {
                        $this->request->get['path'] = $mdl->buildPath($httpQuery['category_id']);
                    } else {
                        $this->request->get['path'] .= '_'.$httpQuery['category_id'];
                    }
                }
                // case for manually added pages
                if (isset($httpQuery['rt'])) {
                    $this->request->get['rt'] = $httpQuery['rt'];
                    unset($httpQuery['rt']);
                    // pass the rest of the stored parameters to the page,
                    // but do not override parameters given in the URL itself
                    foreach ($httpQuery as $name => $value) {
                        if (!isset($this->request->get[$name])) {
                            $this->request->get[$name] = $value;
                        }
                    }
                }
            } else {
                $this->request->get['rt'] = 'pages/error/not_found';
            }

            foreach($this->coreRoutes as $key => $rt){
                if (isset($this->request->get[$key])) {
                    if($key == 'path' && isset($this->request->get['product_id'])) {
                        continue;
                    }
                    $this->request->get['rt'] = $rt;
                }
            }

            $this->extensions->hk_ProcessData($this, 'seo_url');
            if (isset($this->request->get['rt'])) {
                $this->addRouteCanonical($parts);

                $rt = $this->request->get['rt'];
                //remove pages prefix from rt for use in new generated URLs
                if (str_starts_with($this->request->get['rt'],'pages/')) {
                    $this->request->get['rt'] = substr($this->request->get['rt'], 6);
                }
                unset($this->request->get['_route_']);
                //Update router with new RT
                $this->router->resetController($rt);
                return $this->dispatch($rt, $this->request->get);
            }
        } else {
            $this->addCanonicalUrl();
        }

        //init controller data
        $this->extensions->hk_UpdateData($this, __FUNCTION__);
        return null;
    }

    /**
     * @param string|null $mode
     * @param string|null $url
     *
     * @return bool
     * @throws AException
     */
    protected function addCanonicalUrl(?string $mode = 'seo', ?string $url = '')
    {
        if ($this->is_set_canonical || !$this->config->get('enable_seo_url')) {
            return false;
        }
        if (!$url) {
            $method = $mode == 'seo' ? 'getSecureSEOURL' : 'getSecureURL';
            $get = $this->request->get;
            foreach($this->coreRoutes as $key => $rt){
                if (isset($get[$key])) {
                    $impactRt = str_replace("pages/","",$rt);
                    $httpQuery = [$key => $get[$key]];
                    //double seo keyword for content pages
                    if ($mode == 'seo' && $key == 'content_id') {
                        $httpQuery['parent_id'] = $this->getContentParentId((int)$get[$key]);
                    }
                    $url = $this->html->{$method}($impactRt, '&' . http_build_query($httpQuery));
                    break;
                }
            }
        }

        if ($url) {
            $this->document->addLink(['rel' => 'canonical', 'href' => $url]);
            $this->is_set_canonical = true;
            return true;
        }
        return false;
    }

    /**
     * Adds canonical link for the page requested by seo-keywords (_route_).
     * Canonical url does not depend on the requested keyword chain:
     * "/about-us/delivery" and "/delivery" both get the same canonical as built by ASeoUrl.
     *
     * @param array $parts lowercase keywords of the _route_
     *
     * @return bool
     * @throws AException
     */
    protected function addRouteCanonical(array $parts): bool
    {
        // no canonical for the "page not found"
        if (str_ends_with((string)$this->request->get['rt'], 'error/not_found')) {
            return false;
        }
        // seo-url of the product, category, content etc.
        if ($this->addCanonicalUrl()) {
            return true;
        }
        // manually added pages (e.g. "rt=account/login") requested by the keyword chain
        if (count($parts) > 1) {
            return $this->addCanonicalUrl('url', $this->getCanonicalBaseUrl((string)end($parts)));
        }
        return false;
    }

    /**
     * Builds absolute url of the seo-keyword for current store, including store-alias path (seo_prefix)
     *
     * @param string $keyword
     *
     * @return string
     * @throws AException
     */
    protected function getCanonicalBaseUrl(string $keyword): string
    {
        return (HTTPS === true ? HTTPS_SERVER : HTTP_SERVER) . $this->config->get('seo_prefix') . $keyword;
    }

    /**
     * Applies the first matched redirect rule.
     * Redirects and exits, or returns rt of the page to show instead of the requested one.
     *
     * @return string|null
     * @throws AException
     */
    protected function processRedirects(): ?string
    {
        /** @var ModelToolURLRedirect $mdl */
        $mdl = $this->loadModel('tool/url_redirect');
        $storeUrl = (HTTPS === true ? HTTPS_SERVER : HTTP_SERVER) . $this->config->get('seo_prefix');
        $resolver = new AUrlRedirect($mdl->getActiveRules(), $storeUrl);
        // ARequest html-escapes $_GET and $_SERVER ("&" -> "&amp;"), rules are compared with raw values
        $query = $this->unescape($_GET);
        unset($query['_route_']);

        $result = $resolver->resolve(
            (string)REAL_HOST,
            $this->unescape((string)($_SERVER['REQUEST_URI'] ?? '/')),
            $query,
            $this->unescape((string)($_SERVER['HTTP_REFERER'] ?? '')),
            (string)$this->request->getRemoteIP(),
            $this->getRequestHeaders()
        );
        if (!$result) {
            return null;
        }

        $this->data['redirect_rule'] = $result['rule'];
        $this->data['redirect_url'] = $result['url'];
        $this->extensions->hk_ProcessData($this, 'redirect');
        // extension can cancel the rule
        if (!$this->data['redirect_rule']) {
            return null;
        }

        $mdl->registerHit((int)$result['rule']['id']);
        switch ($result['action']) {
            case 301:
            case 302:
                redirect($this->data['redirect_url'], $result['action']);
                break;
            case 404:
                return 'pages/error/not_found';
            default:
                // 403 and 410
                redirect($this->html->getSEOURL('error/not_found'));
        }
        return null;
    }

    /**
     * Reverts ARequest::clean() which html-escapes keys and values.
     *
     * @param array|string $value
     *
     * @return array|string
     */
    protected function unescape($value)
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[is_string($key) ? htmlspecialchars_decode($key, ENT_COMPAT) : $key] = $this->unescape($item);
            }
            return $result;
        }
        return is_string($value) ? htmlspecialchars_decode($value, ENT_COMPAT) : $value;
    }

    /**
     * @return array request headers, name => value
     */
    protected function getRequestHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) && $value !== '') {
                $headers[str_replace('_', '-', $key)] = $value;
            }
        }
        return $this->unescape($headers);
    }

    /**
     * @param int $contentId
     *
     * @return false|int
     * @throws AException
     */
    protected function getContentParentId(int $contentId)
    {
        /** @var ModelCatalogContent $mdl */
        $mdl = $this->loadModel('catalog/content');
        $cntInfo = $mdl->getContent($contentId);
        if (!empty($cntInfo['parent_content_id'])) {
            return (int)$cntInfo['parent_content_id'];
        }
        return false;
    }
}
