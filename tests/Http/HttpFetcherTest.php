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

use BaBeuloula\CdnPhp\Exception\SsrfAttemptException;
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

    /** @return \Generator<string, array{string, string}> */
    public static function locationProvider(): \Generator
    {
        yield 'absolute' => ['https://cdn.example.org/a.jpg', 'https://cdn.example.org/a.jpg'];
        yield 'protocol relative' => ['//cdn.example.org/a.jpg', 'https://cdn.example.org/a.jpg'];
        yield 'root relative' => ['/media/a.jpg', 'https://example.com/media/a.jpg'];
        yield 'path relative' => ['b.jpg', 'https://example.com/images/b.jpg'];
    }

    /** @return \Generator<string, array{string}> */
    public static function forbiddenRedirectProvider(): \Generator
    {
        yield 'other host' => ['https://evil.example.org/b.jpg'];
        yield 'plain http' => ['http://example.com/b.jpg'];
        yield 'other scheme' => ['file:///etc/passwd'];
        yield 'no host' => ['https:///b.jpg'];
    }

    /** @param string[] $headers */
    #[Test]
    #[DataProvider('headersProvider')]
    public function canReadTheLastStatusCode(array $headers, ?int $expected): void
    {
        static::assertSame($expected, HttpFetcher::statusCode($headers));
    }

    #[Test]
    public function canReadTheLastLocation(): void
    {
        static::assertSame('/b.jpg', HttpFetcher::location(['HTTP/1.1 301', 'Location: /a.jpg', 'HTTP/1.1 302', 'location: /b.jpg']));
        static::assertNull(HttpFetcher::location(['HTTP/1.1 200 OK']));
    }

    #[Test]
    #[DataProvider('locationProvider')]
    public function canResolveARedirectTarget(string $location, string $expected): void
    {
        static::assertSame($expected, HttpFetcher::resolveLocation('https://example.com/images/a.jpg', $location));
    }

    #[Test]
    public function canResolveARelativeTargetAtTheRoot(): void
    {
        static::assertSame('https://example.com/b.jpg', HttpFetcher::resolveLocation('https://example.com/a.jpg', 'b.jpg'));
    }

    #[Test]
    public function connectsToTheValidatedAddress(): void
    {
        static::assertSame('https://93.184.216.34/a.jpg?w=1', HttpFetcher::connectUrl('https://example.com/a.jpg?w=1', '93.184.216.34'));
        static::assertSame('https://[2606:2800::1]/a.jpg', HttpFetcher::connectUrl('https://user@example.com/a.jpg', '2606:2800::1'));
    }

    #[Test]
    public function acceptsARedirectToAnAllowedHost(): void
    {
        $fetcher = new HttpFetcher(1, 1, true, null, static fn (string $host): bool => 'example.com' === $host);

        static::assertSame('https://EXAMPLE.com/b.jpg', $fetcher->assertAllowedRedirect('https://EXAMPLE.com/b.jpg'));
    }

    #[Test]
    #[DataProvider('forbiddenRedirectProvider')]
    public function refusesARedirectOutsideTheAllowedHosts(string $target): void
    {
        $fetcher = new HttpFetcher(1, 1, true, null, static fn (string $host): bool => 'example.com' === $host);

        static::expectException(SsrfAttemptException::class);
        $fetcher->assertAllowedRedirect($target);
    }

    #[Test]
    public function followsARedirectOnlyWhenAllowed(): void
    {
        $headers = ['HTTP/1.1 301 Moved Permanently', 'Location: /b.jpg'];
        $allowed = static fn (string $host): bool => 'example.com' === $host;

        static::assertSame(
            'https://example.com/b.jpg',
            new HttpFetcher(1, 1, true, null, $allowed)->redirectTarget('https://example.com/a.jpg', $headers, 0),
        );
        static::assertNull(new HttpFetcher(1, 1, true, null, $allowed)->redirectTarget('https://example.com/a.jpg', $headers, 5));
        static::assertNull(new HttpFetcher(1, 1, false, null, $allowed)->redirectTarget('https://example.com/a.jpg', $headers, 0));
        static::assertNull(new HttpFetcher(1, 1, true, null, $allowed)->redirectTarget('https://example.com/a.jpg', ['HTTP/1.1 200 OK'], 0));
    }
}
