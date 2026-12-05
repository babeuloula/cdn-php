<?php

/**
 * @author      BaBeuloula <info@babeuloula.fr>
 * @copyright   Copyright (c) BaBeuloula
 * @license     MIT
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace BaBeuloula\CdnPhp\Tests\Http;

use BaBeuloula\CdnPhp\Http\HttpFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class HttpFetcherTest extends TestCase
{
    /** @return \Generator<string, array{string[], ?int}> */
    public static function headersProvider(): \Generator
    {
        yield 'ok' => [['HTTP/1.1 200 OK', 'Content-Type: image/jpeg'], 200];
        yield 'redirect not followed' => [['HTTP/1.1 301 Moved Permanently', 'Location: https://example.com/'], 301];
        yield 'redirect followed' => [['HTTP/1.1 302 Found', 'Location: /a.jpg', 'HTTP/2 200'], 200];
        yield 'no status line' => [['Content-Type: image/jpeg'], null];
        yield 'no headers' => [[], null];
    }

    /** @param string[] $headers */
    #[Test]
    #[DataProvider('headersProvider')]
    public function canReadTheLastStatusCode(array $headers, ?int $expected): void
    {
        static::assertSame($expected, HttpFetcher::statusCode($headers));
    }
}
