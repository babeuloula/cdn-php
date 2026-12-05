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

namespace BaBeuloula\CdnPhp\Security;

use BaBeuloula\CdnPhp\Exception\ExpiredUrlException;
use BaBeuloula\CdnPhp\Exception\InvalidSignatureException;

final class UrlSigner
{
    /** Query parameters that are not signed: the signature itself and the force re-fetch switch */
    private const array UNSIGNED_PARAMS = ['sig', 'expires', 'force', 'token'];

    /**
     * @param bool $acceptLegacy also accept the former signature, which only covers the source URL: a signed URL can
     *                           then be reused with any transformation parameters (transition only)
     */
    public function __construct(
        private readonly string $secret,
        private readonly bool $acceptLegacy = false,
    ) {
    }

    /**
     * String covered by the signature: `<source_url>:<expires>` without parameters, or
     * `<source_url>?<parameters>:<expires>` with the query parameters (except sig, expires, force and token) sorted by
     * name and encoded as RFC 3986.
     *
     * @param array<string, mixed> $params query parameters of the request
     */
    public static function payload(string $imageUrl, array $params, int $expires): string
    {
        $params = array_diff_key($params, array_flip(self::UNSIGNED_PARAMS));
        ksort($params, \SORT_STRING);
        $query = http_build_query($params, '', '&', \PHP_QUERY_RFC3986);

        return $imageUrl . ('' !== $query ? '?' . $query : '') . ':' . $expires;
    }

    /** @param array<string, mixed> $params */
    public function sign(string $imageUrl, array $params, int $expires): string
    {
        return hash_hmac('sha256', self::payload($imageUrl, $params, $expires), $this->secret);
    }

    /**
     * @param array<string, mixed> $params query parameters of the request
     *
     * @throws ExpiredUrlException
     * @throws InvalidSignatureException
     */
    public function verify(string $imageUrl, array $params, int $expires, string $sig): void
    {
        if (0 === $expires || '' === $sig) {
            throw new InvalidSignatureException();
        }

        if ($expires < time()) {
            throw new ExpiredUrlException();
        }

        if (true === hash_equals($this->sign($imageUrl, $params, $expires), $sig)) {
            return;
        }

        if (true === $this->acceptLegacy
            && true === hash_equals(hash_hmac('sha256', $imageUrl . ':' . $expires, $this->secret), $sig)
        ) {
            return;
        }

        throw new InvalidSignatureException();
    }
}
