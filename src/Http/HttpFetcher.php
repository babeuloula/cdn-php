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
    private const int MAX_REDIRECTS = 5;

    /**
     * @param ?\Closure(string): bool $isAllowedHost checks the host of every redirect target (e.g. the allowed sources)
     */
    public function __construct(
        private readonly int $timeout,
        private readonly int $maxBytes,
        private readonly bool $allowRedirects = false,
        private readonly ?SsrfValidator $ssrfValidator = null,
        private readonly ?\Closure $isAllowedHost = null,
    ) {
    }

    /**
     * Status code of the last response.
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
     * Value of the last `Location` header, if any.
     *
     * @param string[] $headers
     */
    public static function location(array $headers): ?string
    {
        $location = null;
        foreach ($headers as $header) {
            if (1 === preg_match('#^Location:\s*(\S+)#i', $header, $matches)) {
                $location = $matches[1];
            }
        }

        return $location;
    }

    /**
     * Absolute URL of a redirect target (`Location` may be relative).
     */
    public static function resolveLocation(string $url, string $location): string
    {
        if (1 === preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }

        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

        if (true === str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }

        if (true === str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $directory = rtrim(\dirname($parts['path'] ?? '/') . '/', '/') . '/';

        return $origin . (true === str_starts_with($directory, '/') ? '' : '/') . $directory . $location;
    }

    /**
     * URL to open: the host is replaced by the validated IP address, so that the request goes where the check said.
     */
    public static function connectUrl(string $url, string $ipAddress): string
    {
        $host = (string) parse_url($url, \PHP_URL_HOST);
        $ip = (true === str_contains($ipAddress, ':')) ? "[{$ipAddress}]" : $ipAddress;

        return (string) preg_replace('#^(https?://)([^/@]*@)?' . preg_quote($host, '#') . '#i', '${1}' . $ip, $url, 1);
    }

    /**
     * @throws \RuntimeException
     * @throws FileTooLargeException
     * @throws SsrfAttemptException
     */
    public function fetch(string $url): string
    {
        for ($redirects = 0;; ++$redirects) {
            [$content, $headers] = $this->request($url);

            // Redirects are followed by hand, so that every target goes through the same checks as the first URL
            $target = $this->redirectTarget($url, $headers, $redirects);
            if (null !== $target) {
                $url = $target;
                continue;
            }

            $this->assertSuccessfulResponse($url, self::statusCode($headers));

            if (\strlen($content) > $this->maxBytes) {
                throw new FileTooLargeException($url, $this->maxBytes);
            }

            return $content;
        }
    }

    /**
     * Absolute URL to follow when the response is a redirect that may still be followed.
     *
     * @param string[] $headers
     *
     * @throws SsrfAttemptException
     */
    public function redirectTarget(string $url, array $headers, int $redirects): ?string
    {
        $status = self::statusCode($headers);
        $location = self::location($headers);
        $maxRedirects = (true === $this->allowRedirects) ? self::MAX_REDIRECTS : 0;

        if (null === $status || $status < 300 || $status >= 400 || null === $location || $redirects >= $maxRedirects) {
            return null;
        }

        return $this->assertAllowedRedirect(self::resolveLocation($url, $location));
    }

    /**
     * @throws SsrfAttemptException
     */
    public function assertAllowedRedirect(string $target): string
    {
        $host = parse_url($target, \PHP_URL_HOST);

        if ('https' !== strtolower((string) parse_url($target, \PHP_URL_SCHEME))
            || false === \is_string($host)
            || (null !== $this->isAllowedHost && false === ($this->isAllowedHost)(strtolower($host)))
        ) {
            throw new SsrfAttemptException($target);
        }

        return $target;
    }

    /**
     * Without redirects, a 3xx answer is returned as a successful body: never store it as the original.
     *
     * @throws \RuntimeException
     */
    private function assertSuccessfulResponse(string $url, ?int $status): void
    {
        if (null === $status || $status < 200 || $status >= 300) {
            throw new \RuntimeException(\sprintf('Failed to fetch URL: %s (HTTP status %s)', $url, $status ?? 'unknown'));
        }
    }

    /**
     * @return array{string, string[]} body and response headers
     *
     * @throws \RuntimeException
     * @throws SsrfAttemptException
     *
     * @codeCoverageIgnore network access
     */
    private function request(string $url): array
    {
        $target = $url;
        $options = [
            'http' => [
                'timeout' => $this->timeout,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
            ],
        ];

        if (null !== $this->ssrfValidator) {
            $host = (string) parse_url($url, \PHP_URL_HOST);
            $target = self::connectUrl($url, $this->ssrfValidator->assertSafe($url));
            // The connection goes to the IP address: the host name is still sent and checked against the certificate
            $options['http']['header'] = 'Host: ' . $host;
            $options['ssl'] = ['peer_name' => $host, 'SNI_server_name' => $host];
        }

        set_error_handler(static fn (): bool => true);
        try {
            $content = file_get_contents($target, false, stream_context_create($options), offset: 0, length: max(1, $this->maxBytes + 1));
        } finally {
            restore_error_handler();
        }

        if (false === $content) {
            throw new \RuntimeException("Failed to fetch URL: {$url}");
        }

        return [$content, http_get_last_response_headers() ?? []];
    }
}
