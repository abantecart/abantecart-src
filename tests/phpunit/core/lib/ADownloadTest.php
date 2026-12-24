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

namespace lib;

use ADownload;
use phpunit\AbanteCartTestBootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use Registry;

/**
 * Access to the files of order. Language, loader and file check are replaced by fakes, database is not used.
 */
class ADownloadTest extends AbanteCartTestBootstrap
{
    private const COMPLETE = 5;
    private const PENDING = 1;

    /** @var array original registry values */
    private array $backup = [];
    private ADownload $download;

    protected function setUp(): void
    {
        if (!defined('ABC_TEST_ROOT_PATH')) {
            parent::bootstrap();
        }
        $this->registry = Registry::getInstance();
        foreach (['load', 'language'] as $key) {
            $this->backup[$key] = $this->registry->get($key);
        }
        $this->registry->set('load', new class {
            public function language($route)
            {
            }
        });
        $this->registry->set('language', new class {
            public function get($key)
            {
                return $key;
            }
        });
        $this->download = new class extends ADownload {
            public function isFileAvailable($resourcePath = '')
            {
                return true;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->backup as $key => $value) {
            $this->registry->set($key, $value);
        }
    }

    private static function info(array $override = []): array
    {
        return $override + [
            'order_download_id'        => 10,
            'order_id'                 => 20,
            'download_id'              => 30,
            'status'                   => 1,
            'order_status_id'          => self::COMPLETE,
            'activate_order_status_id' => serialize([(string)self::COMPLETE]),
            'filename'                 => 'file.zip',
            'mask'                     => 'file.zip',
            'remaining_count'          => null,
            'expire_date'              => null,
        ];
    }

    public static function allowedProvider(): array
    {
        return [
            'order status matches'          => [[]],
            'immediately, confirmed order'  => [
                ['activate_order_status_id' => serialize(0), 'order_status_id' => self::PENDING],
            ],
            'not expired, has remaining'    => [
                ['expire_date' => date('Y-m-d H:i:s', time() + 86400), 'remaining_count' => '1'],
            ],
        ];
    }

    #[DataProvider('allowedProvider')]
    public function testAllowed(array $override): void
    {
        $this->assertSame('', $this->download->getTextStatusForOrderDownload(self::info($override)));
    }

    public static function deniedProvider(): array
    {
        $noStatus = self::info();
        unset($noStatus['order_status_id']);
        return [
            'order status does not match'    => [self::info(['order_status_id' => self::PENDING]), 'text_pending'],
            'not activated manually'         => [
                self::info(['status' => 0, 'activate_order_status_id' => serialize(0)]),
                'text_pending',
            ],
            'immediately, unconfirmed order' => [
                self::info(['order_status_id' => 0, 'activate_order_status_id' => serialize(0)]),
                'text_pending',
            ],
            'expired'                        => [self::info(['expire_date' => '2020-01-01 00:00:00']), 'text_expired'],
            'limit reached'                  => [self::info(['remaining_count' => '0']), 'text_reached_limit'],
            'order status is unknown'        => [$noStatus, 'text_pending'],
        ];
    }

    #[DataProvider('deniedProvider')]
    public function testDenied(array $info, string $expected): void
    {
        $this->assertSame($expected, $this->download->getTextStatusForOrderDownload($info));
        $this->assertFalse($this->download->sendDownload($info));
    }
}
