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

use BaBeuloula\CdnPhp\Exception\ExpiredUrlException;
use BaBeuloula\CdnPhp\Exception\InvalidSignatureException;
use BaBeuloula\CdnPhp\Security\UrlSigner;
use BaBeuloula\CdnPhp\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class UrlSignerTest extends TestCase
{
    private const string SECRET = 'test-secret';
    private const string IMAGE_URL = 'https://example.com/image.jpg';
    private UrlSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signer = new UrlSigner(self::SECRET);
    }

    #[Test]
    public function acceptsValidSignatureWithoutParameters(): void
    {
        $expires = time() + 3600;
        // Without transformation parameters, the payload is the same as before parameters were signed
        $sig = hash_hmac('sha256', self::IMAGE_URL . ':' . $expires, self::SECRET);

        $this->expectNotToPerformAssertions();
        $this->signer->verify(self::IMAGE_URL, ['expires' => $expires, 'sig' => $sig], $expires, $sig);
    }

    #[Test]
    public function payloadSortsAndEncodesTheSignedParameters(): void
    {
        $payload = UrlSigner::payload(
            self::IMAGE_URL,
            ['w' => '300', 'sig' => 'x', 'expires' => '10', 'force' => '1', 'token' => 't', 'fm' => 'webp', 'wu' => 'example.com/a b.png'],
            10,
        );

        static::assertSame(self::IMAGE_URL . '?fm=webp&w=300&wu=example.com%2Fa%20b.png:10', $payload);
    }

    #[Test]
    public function acceptsValidSignatureWithParameters(): void
    {
        $expires = time() + 3600;
        $params = ['w' => '300', 'h' => '200', 'fm' => 'webp'];
        $sig = hash_hmac('sha256', self::IMAGE_URL . '?fm=webp&h=200&w=300:' . $expires, self::SECRET);

        $this->expectNotToPerformAssertions();
        $this->signer->verify(self::IMAGE_URL, [...$params, 'expires' => $expires, 'sig' => $sig], $expires, $sig);
    }

    #[Test]
    public function rejectsChangedParameters(): void
    {
        $expires = time() + 3600;
        $sig = $this->signer->sign(self::IMAGE_URL, ['w' => '300'], $expires);

        static::expectException(InvalidSignatureException::class);
        $this->signer->verify(self::IMAGE_URL, ['w' => '5000'], $expires, $sig);
    }

    #[Test]
    public function rejectsLegacySignatureWithParametersByDefault(): void
    {
        $expires = time() + 3600;
        $sig = hash_hmac('sha256', self::IMAGE_URL . ':' . $expires, self::SECRET);

        static::expectException(InvalidSignatureException::class);
        $this->signer->verify(self::IMAGE_URL, ['w' => '300'], $expires, $sig);
    }

    #[Test]
    public function acceptsLegacySignatureWhenEnabled(): void
    {
        $expires = time() + 3600;
        $sig = hash_hmac('sha256', self::IMAGE_URL . ':' . $expires, self::SECRET);

        $this->expectNotToPerformAssertions();
        new UrlSigner(self::SECRET, acceptLegacy: true)->verify(self::IMAGE_URL, ['w' => '300'], $expires, $sig);
    }

    #[Test]
    public function rejectsInvalidSignature(): void
    {
        static::expectException(InvalidSignatureException::class);

        $expires = time() + 3600;
        $this->signer->verify(self::IMAGE_URL, [], $expires, 'wrong-sig');
    }

    #[Test]
    public function rejectsInvalidSignatureInLegacyMode(): void
    {
        static::expectException(InvalidSignatureException::class);

        $expires = time() + 3600;
        new UrlSigner(self::SECRET, acceptLegacy: true)->verify(self::IMAGE_URL, [], $expires, 'wrong-sig');
    }

    #[Test]
    public function rejectsMissingSignature(): void
    {
        static::expectException(InvalidSignatureException::class);

        $this->signer->verify(self::IMAGE_URL, [], 0, '');
    }

    #[Test]
    public function rejectsExpiredUrl(): void
    {
        static::expectException(ExpiredUrlException::class);

        $expires = time() - 1;
        $sig = $this->signer->sign(self::IMAGE_URL, [], $expires);

        $this->signer->verify(self::IMAGE_URL, [], $expires, $sig);
    }
}
