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

namespace BaBeuloula\CdnPhp\Http;

use BaBeuloula\CdnPhp\Exception\FileTooLargeException;
use BaBeuloula\CdnPhp\Exception\SsrfAttemptException;
use BaBeuloula\CdnPhp\Security\SsrfValidator;

class HttpFetcher
{
    public function __construct(
        private readonly int $timeout,
        private readonly int $maxBytes,
        private readonly bool $allowRedirects = false,
        private readonly ?SsrfValidator $ssrfValidator = null,
    ) {
    }

    /**
     * Status code of the last response (the final one when redirects are followed).
     *
     * @param string[] $headers
     */
    public static function statusCode(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $header) {
            if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }

    /**
     * @throws \RuntimeException
     * @throws FileTooLargeException
     * @throws SsrfAttemptException
     */
    public function fetch(string $url): string
    {
        if (null !== $this->ssrfValidator) {
            $this->ssrfValidator->assertSafe($url);
        }

        $followLocation = (true === $this->allowRedirects) ? 1 : 0;
        $context = stream_context_create(
            [
                'http' => [
                    'timeout' => $this->timeout,
                    'follow_location' => $followLocation,
                    'max_redirects' => (true === $this->allowRedirects) ? 5 : 0,
                ],
            ],
        );

        set_error_handler(static fn (): bool => true);
        try {
            $content = file_get_contents($url, false, $context, offset: 0, length: max(1, $this->maxBytes + 1));
        } finally {
            restore_error_handler();
        }

        if (false === $content) {
            throw new \RuntimeException("Failed to fetch URL: {$url}");
        }

        $this->assertSuccessfulResponse($url);

        if (\strlen($content) > $this->maxBytes) {
            throw new FileTooLargeException($url, $this->maxBytes);
        }

        return $content;
    }

    /**
     * Without redirects, a 3xx answer is returned as a successful body: never store it as the original.
     *
     * @throws \RuntimeException
     */
    private function assertSuccessfulResponse(string $url): void
    {
        $status = self::statusCode(http_get_last_response_headers() ?? []);
        if (null === $status || $status < 200 || $status >= 300) {
            throw new \RuntimeException(\sprintf('Failed to fetch URL: %s (HTTP status %s)', $url, $status ?? 'unknown'));
        }
    }
}
