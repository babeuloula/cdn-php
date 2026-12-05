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

use BaBeuloula\CdnPhp\Exception\SsrfAttemptException;

final class SsrfValidator
{
    /**
     * Ranges that must never be reached, on top of what PHP flags as private or reserved
     * (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE).
     *
     * @var string[]
     */
    private const array BLOCKED_CIDRS = [
        '0.0.0.0/8',          // Unspecified
        '10.0.0.0/8',         // RFC 1918 private
        '100.64.0.0/10',      // Shared address space (carrier-grade NAT)
        '127.0.0.0/8',        // Loopback
        '169.254.0.0/16',     // Link-local / cloud metadata
        '172.16.0.0/12',      // RFC 1918 private
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // Documentation (TEST-NET-1)
        '192.168.0.0/16',     // RFC 1918 private
        '198.18.0.0/15',      // Benchmarking
        '198.51.100.0/24',    // Documentation (TEST-NET-2)
        '203.0.113.0/24',     // Documentation (TEST-NET-3)
        '224.0.0.0/4',        // Multicast
        '240.0.0.0/4',        // Reserved, broadcast
        '::/128',             // Unspecified
        '::1/128',            // Loopback
        '::ffff:0:0/96',      // IPv4-mapped (checked through the embedded IPv4 address)
        '64:ff9b::/96',       // NAT64: can map to any IPv4 address, private ones included
        '64:ff9b:1::/48',     // Local-use NAT64
        '100::/64',           // Discard
        '2001:db8::/32',      // Documentation
        'fc00::/7',           // Unique local
        'fe80::/10',          // Link-local
        'ff00::/8',           // Multicast
    ];

    /** Only the default HTTPS port can be reached */
    private const array ALLOWED_PORTS = [null, 443];

    /** @var \Closure(string): string[] */
    private readonly \Closure $resolver;

    /**
     * @param ?\Closure(string): string[] $resolver returns the IPv4 and IPv6 addresses of a host name (DNS by default)
     */
    public function __construct(?\Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::resolveWithDns(...);
    }

    public static function isBlocked(string $address): bool
    {
        if (false === filter_var($address, \FILTER_VALIDATE_IP)) {
            return true;
        }

        $packed = (string) inet_pton($address);

        // IPv4-mapped IPv6 (::ffff:a.b.c.d): check the embedded IPv4 address
        if (16 === \strlen($packed) && str_starts_with($packed, str_repeat("\0", 10) . "\xFF\xFF")) {
            return self::isBlocked((string) inet_ntop(substr($packed, 12)));
        }

        if (false === filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE)) {
            return true;
        }

        foreach (self::BLOCKED_CIDRS as $cidr) {
            if (true === self::inCidr($packed, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function inCidr(string $packed, string $cidr): bool
    {
        [$network, $prefix] = explode('/', $cidr);
        $packedNetwork = (string) inet_pton($network);

        if (\strlen($packedNetwork) !== \strlen($packed)) {
            return false;
        }

        $prefix = (int) $prefix;
        $bytes = intdiv($prefix, 8);
        if (substr($packed, 0, $bytes) !== substr($packedNetwork, 0, $bytes)) {
            return false;
        }

        $bits = $prefix % 8;
        if (0 === $bits) {
            return true;
        }

        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (\ord($packed[$bytes]) & $mask) === (\ord($packedNetwork[$bytes]) & $mask);
    }

    /**
     * @return string[]
     *
     * @codeCoverageIgnore network access
     */
    private static function resolveWithDns(string $hostname): array
    {
        set_error_handler(static fn (): bool => true);
        try {
            $records = dns_get_record($hostname, \DNS_A | \DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if (false === $records || [] === $records) {
            return gethostbynamel($hostname) ?: [];
        }

        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (true === \is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * Checks the URL and returns the IP address to connect to: connecting to this address (instead of resolving the
     * host name again) prevents DNS rebinding between the check and the request.
     *
     * @throws SsrfAttemptException
     */
    public function assertSafe(string $url): string
    {
        $parts = parse_url($url);
        $hostname = trim((string) ($parts['host'] ?? ''), '[]');

        if ('' === $hostname || false === \in_array($parts['port'] ?? null, self::ALLOWED_PORTS, true)) {
            throw new SsrfAttemptException($url);
        }

        $addresses = (false !== filter_var($hostname, \FILTER_VALIDATE_IP)) ? [$hostname] : ($this->resolver)($hostname);

        // Every address must be public: a host resolving to both a public and a private address is refused
        if ([] === $addresses) {
            throw new SsrfAttemptException($url);
        }

        foreach ($addresses as $address) {
            if (true === self::isBlocked($address)) {
                throw new SsrfAttemptException($url);
            }
        }

        // IPv4 first: AWS Lambda functions outside a VPC have no IPv6 egress
        usort($addresses, static fn (string $first, string $second): int => (int) str_contains($first, ':') <=> (int) str_contains($second, ':'));

        return $addresses[0];
    }
}
