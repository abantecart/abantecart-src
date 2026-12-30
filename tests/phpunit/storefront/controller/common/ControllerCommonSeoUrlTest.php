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

namespace storefront\controller\common;

use AConfig;
use ADocument;
use AHtml;
use ARequest;
use ControllerCommonSeoUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use phpunit\AbanteCartTestBootstrap;

/**
 * Canonical link of the storefront pages: ControllerCommonSeoUrl::_add_canonical_url().
 *
 * Html and document objects of the registry are replaced, so every test runs in its own php process.
 *
 * @property AConfig $config
 * @property ARequest $request
 * @property ADocument $document
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ControllerCommonSeoUrlTest extends AbanteCartTestBootstrap
{
    private const URL = 'https://example.com/canonical-page';

    /** @var AHtml|MockObject */
    private $html;

    protected function setUp(): void
    {
        parent::bootstrap();
        require_once ABC_TEST_ROOT_PATH . '/storefront/controller/common/seo_url.php';

        $this->html = $this->createMock(AHtml::class);
        $this->registry->set('html', $this->html);
        $this->registry->set('document', new ADocument());
        $this->config->set('enable_seo_url', 1);
        $this->config->set('seo_prefix', '');
        $this->request->get = [];
    }

    private function controller(int $contentParentId = 0): ControllerCommonSeoUrl
    {
        return new class($this->registry, 0, 'common/seo_url', '', $contentParentId) extends ControllerCommonSeoUrl {
            private $parentId;

            public function __construct($registry, $instance_id, $controller, $parent_controller, $parentId)
            {
                parent::__construct($registry, $instance_id, $controller, $parent_controller);
                $this->parentId = $parentId;
            }

            public function addCanonical(?string $mode = 'seo', ?string $url = '')
            {
                return $this->addCanonicalUrl($mode, $url);
            }

            public function routeCanonical(array $parts): bool
            {
                return $this->addRouteCanonical($parts);
            }

            public function baseUrl(string $keyword): string
            {
                return $this->getCanonicalBaseUrl($keyword);
            }

            protected function getContentParentId(int $contentId)
            {
                return $this->parentId ?: false;
            }
        };
    }

    private function canonicalLinks(): array
    {
        return array_values(
            array_filter(
                (array)$this->document->getLinks(),
                fn($link) => ($link['rel'] ?? '') == 'canonical'
            )
        );
    }

    public function testSeoUrlsDisabled()
    {
        $this->config->set('enable_seo_url', 0);
        $this->html->expects($this->never())->method('getSecureSEOURL');

        $this->assertFalse($this->controller()->addCanonical('url', self::URL));
        $this->assertSame([], $this->canonicalLinks());
    }

    public function testGivenUrl()
    {
        $this->html->expects($this->never())->method('getSecureSEOURL');
        $this->html->expects($this->never())->method('getSecureURL');

        $this->assertTrue($this->controller()->addCanonical('url', self::URL));
        $this->assertSame([['rel' => 'canonical', 'href' => self::URL]], $this->canonicalLinks());
    }

    public function testCanonicalIsAddedOnce()
    {
        $controller = $this->controller();
        $this->assertTrue($controller->addCanonical('url', self::URL));
        $this->assertFalse($controller->addCanonical('url', self::URL . '-second'));
        $this->assertSame([['rel' => 'canonical', 'href' => self::URL]], $this->canonicalLinks());
    }

    public static function coreRoutesProvider(): array
    {
        return [
            'product'      => [['product_id' => 10], 'product/product', ['product_id' => 10]],
            // product page opened from category: category path is not a part of canonical url
            'product+path' => [['path' => '1_2', 'product_id' => 10], 'product/product', ['product_id' => 10]],
            'category'     => [['path' => '1_2'], 'product/category', ['path' => '1_2']],
            'manufacturer' => [['manufacturer_id' => 3], 'product/manufacturer', ['manufacturer_id' => 3]],
            'collection'   => [['collection_id' => 4], 'product/collection', ['collection_id' => 4]],
        ];
    }

    #[DataProvider('coreRoutesProvider')]
    public function testSeoModeByRequestParameters(array $get, string $rt, array $params)
    {
        $this->request->get = $get;
        $this->html->expects($this->once())
            ->method('getSecureSEOURL')
            ->with($rt, '&' . http_build_query($params))
            ->willReturn(self::URL);
        $this->html->expects($this->never())->method('getSecureURL');

        $this->assertTrue($this->controller()->addCanonical());
        $this->assertSame([['rel' => 'canonical', 'href' => self::URL]], $this->canonicalLinks());
    }

    public function testUrlModeUsesNonSeoUrl()
    {
        $this->request->get = ['product_id' => 10];
        $this->html->expects($this->never())->method('getSecureSEOURL');
        $this->html->expects($this->once())
            ->method('getSecureURL')
            ->with('product/product', '&product_id=10')
            ->willReturn(self::URL);

        $this->assertTrue($this->controller()->addCanonical('url'));
        $this->assertSame([['rel' => 'canonical', 'href' => self::URL]], $this->canonicalLinks());
    }

    public function testContentPageSeoModeAddsParent()
    {
        $this->request->get = ['content_id' => 7];
        $this->html->expects($this->once())
            ->method('getSecureSEOURL')
            ->with('content/content', '&content_id=7&parent_id=5')
            ->willReturn(self::URL);

        $this->assertTrue($this->controller(5)->addCanonical());
    }

    public function testContentPageUrlModeWithoutParent()
    {
        $this->request->get = ['content_id' => 7];
        $this->html->expects($this->once())
            ->method('getSecureURL')
            ->with('content/content', '&content_id=7')
            ->willReturn(self::URL);

        $this->assertTrue($this->controller(5)->addCanonical('url'));
    }

    public function testNoCoreRouteParameters()
    {
        $this->request->get = ['rt' => 'account/login'];
        $this->html->expects($this->never())->method('getSecureSEOURL');

        $controller = $this->controller();
        $this->assertFalse($controller->addCanonical());
        $this->assertSame([], $this->canonicalLinks());

        // flag is not set, so canonical can be added later
        $this->assertTrue($controller->addCanonical('url', self::URL));
        $this->assertSame([['rel' => 'canonical', 'href' => self::URL]], $this->canonicalLinks());
    }

    public function testEmptyGeneratedUrl()
    {
        $this->request->get = ['product_id' => 10];
        $this->html->method('getSecureSEOURL')->willReturn('');

        $this->assertFalse($this->controller()->addCanonical());
        $this->assertSame([], $this->canonicalLinks());
    }

    public function testBaseUrlContainsSeoPrefix()
    {
        $server = HTTPS === true ? HTTPS_SERVER : HTTP_SERVER;
        $this->assertSame($server . 'phpunit-product', $this->controller()->baseUrl('phpunit-product'));

        $this->config->set('seo_prefix', 'store2/');
        $this->assertSame($server . 'store2/phpunit-product', $this->controller()->baseUrl('phpunit-product'));
    }

    public static function contentKeywordChainsProvider(): array
    {
        return [
            'child keyword only'   => [['delivery']],
            'parent/child chain'   => [['about-us', 'delivery']],
            'any/child chain'      => [['anything', 'delivery']],
        ];
    }

    /**
     * "/delivery" and "/about-us/delivery" must point to the same canonical url (with parent keyword)
     */
    #[DataProvider('contentKeywordChainsProvider')]
    public function testRouteCanonicalOfContentPageDoesNotDependOnKeywordChain(array $parts)
    {
        $this->request->get = ['rt' => 'pages/content/content', 'content_id' => 7];
        $this->html->expects($this->once())
            ->method('getSecureSEOURL')
            ->with('content/content', '&content_id=7&parent_id=4')
            ->willReturn('https://shop.com/about-us/delivery');
        $this->html->expects($this->never())->method('getSecureURL');

        $this->assertTrue($this->controller(4)->routeCanonical($parts));
        $this->assertSame(
            [['rel' => 'canonical', 'href' => 'https://shop.com/about-us/delivery']],
            $this->canonicalLinks()
        );
    }

    public function testRouteCanonicalOfProductInCategoryChain()
    {
        $this->request->get = ['rt' => 'pages/product/product', 'product_id' => 10];
        $this->html->expects($this->once())
            ->method('getSecureSEOURL')
            ->with('product/product', '&product_id=10')
            ->willReturn('https://shop.com/iphone-15');

        $this->assertTrue($this->controller()->routeCanonical(['phones', 'smartphones', 'iphone-15']));
        $this->assertSame([['rel' => 'canonical', 'href' => 'https://shop.com/iphone-15']], $this->canonicalLinks());
    }

    public static function notFoundProvider(): array
    {
        return [
            'single unknown keyword'          => [['no-such-page'], []],
            'unknown keyword in chain'        => [['phones', 'no-such-page'], []],
            'unknown keyword with product_id' => [['phones', 'no-such-page'], ['product_id' => 10]],
        ];
    }

    #[DataProvider('notFoundProvider')]
    public function testRouteCanonicalIsNotAddedToNotFoundPage(array $parts, array $get)
    {
        $this->request->get = ['rt' => 'pages/error/not_found'] + $get;
        $this->html->expects($this->never())->method('getSecureSEOURL');
        $this->html->expects($this->never())->method('getSecureURL');

        $this->assertFalse($this->controller()->routeCanonical($parts));
        $this->assertSame([], $this->canonicalLinks());
    }

    public function testRouteCanonicalOfManualPageInChain()
    {
        $this->request->get = ['rt' => 'account/login'];
        $this->config->set('seo_prefix', 'store2/');
        $server = HTTPS === true ? HTTPS_SERVER : HTTP_SERVER;

        $this->assertTrue($this->controller()->routeCanonical(['account', 'login']));
        $this->assertSame([['rel' => 'canonical', 'href' => $server . 'store2/login']], $this->canonicalLinks());
    }

    public function testRouteCanonicalOfManualPageSingleKeyword()
    {
        $this->request->get = ['rt' => 'account/login'];

        $this->assertFalse($this->controller()->routeCanonical(['login']));
        $this->assertSame([], $this->canonicalLinks());
    }
}
