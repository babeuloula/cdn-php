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

namespace BaBeuloula\CdnPhp\Tests\Security;

use BaBeuloula\CdnPhp\Exception\SsrfAttemptException;
use BaBeuloula\CdnPhp\Security\SsrfValidator;
use BaBeuloula\CdnPhp\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SsrfValidatorTest extends TestCase
{
    private SsrfValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new SsrfValidator();
    }

    /** @return \Generator<string, array{string}> */
    public static function privateIpProvider(): \Generator
    {
        yield 'loopback' => ['127.0.0.1'];
        yield 'loopback-other' => ['127.0.0.2'];
        yield 'link-local (AWS metadata)' => ['169.254.169.254'];
        yield 'private-10' => ['10.0.0.1'];
        yield 'private-172' => ['172.16.0.1'];
        yield 'private-192' => ['192.168.1.1'];
        yield 'unspecified' => ['0.0.0.0'];
        yield 'shared address space' => ['100.64.0.1'];
        yield 'ietf assignments' => ['192.0.0.8'];
        yield 'test-net-1' => ['192.0.2.1'];
        yield 'test-net-2' => ['198.51.100.1'];
        yield 'test-net-3' => ['203.0.113.1'];
        yield 'benchmarking' => ['198.19.0.1'];
        yield 'multicast' => ['224.0.0.1'];
        yield 'broadcast' => ['255.255.255.255'];
        yield 'ipv6 loopback' => ['::1'];
        yield 'ipv6 unspecified' => ['::'];
        yield 'ipv6 unique local' => ['fd00::1'];
        yield 'ipv6 link-local' => ['fe80::1'];
        yield 'ipv6 multicast' => ['ff02::1'];
        yield 'ipv6 documentation' => ['2001:db8::1'];
        yield 'ipv4-mapped loopback' => ['::ffff:127.0.0.1'];
        yield 'ipv4-mapped metadata' => ['::ffff:169.254.169.254'];
        yield 'nat64' => ['64:ff9b::a9fe:a9fe'];
        yield 'not an ip' => ['example.com'];
    }

    /** @return \Generator<string, array{string}> */
    public static function publicIpProvider(): \Generator
    {
        yield 'ipv4' => ['93.184.216.34'];
        yield 'ipv4 next to a blocked range' => ['172.32.0.1'];
        yield 'ipv6' => ['2606:2800:220:1:248:1893:25c8:1946'];
        yield 'ipv4-mapped public' => ['::ffff:93.184.216.34'];
    }

    #[DataProvider('privateIpProvider')]
    #[Test]
    public function blocksPrivateIp(string $ip): void
    {
        static::assertTrue(SsrfValidator::isBlocked($ip));
    }

    #[DataProvider('publicIpProvider')]
    #[Test]
    public function allowsPublicIp(string $ip): void
    {
        static::assertFalse(SsrfValidator::isBlocked($ip));
    }

    #[Test]
    public function returnsTheIpLiteralToConnectTo(): void
    {
        static::assertSame('93.184.216.34', $this->validator->assertSafe('https://93.184.216.34/image.jpg'));
        static::assertSame('2606:2800:220:1:248:1893:25c8:1946', $this->validator->assertSafe('https://[2606:2800:220:1:248:1893:25c8:1946]/a.jpg'));
    }

    #[Test]
    public function blocksIpv6Literal(): void
    {
        static::expectException(SsrfAttemptException::class);

        $this->validator->assertSafe('https://[::1]/file.jpg');
    }

    #[Test]
    public function blocksAnExplicitPort(): void
    {
        static::expectException(SsrfAttemptException::class);

        $this->validator->assertSafe('https://93.184.216.34:8443/image.jpg');
    }

    #[Test]
    public function allowsTheDefaultHttpsPort(): void
    {
        static::assertSame('93.184.216.34', $this->validator->assertSafe('https://93.184.216.34:443/image.jpg'));
    }

    #[Test]
    public function blocksEmptyHostname(): void
    {
        static::expectException(SsrfAttemptException::class);

        // http:///path has no host
        $this->validator->assertSafe('http:///secret-file.jpg');
    }

    #[Test]
    public function blocksUnresolvableHost(): void
    {
        static::expectException(SsrfAttemptException::class);

        new SsrfValidator(static fn (): array => [])->assertSafe('https://example.com/file.jpg');
    }

    #[Test]
    public function blocksAHostWithOnePrivateAddress(): void
    {
        static::expectException(SsrfAttemptException::class);

        // An AAAA record pointing to a private address is enough, even with a public A record
        new SsrfValidator(static fn (): array => ['93.184.216.34', 'fd00::1'])->assertSafe('https://example.com/file.jpg');
    }

    #[Test]
    public function prefersIpv4ToConnectTo(): void
    {
        $validator = new SsrfValidator(static fn (): array => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']);

        static::assertSame('93.184.216.34', $validator->assertSafe('https://example.com/file.jpg'));
    }
}
