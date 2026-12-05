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

namespace BaBeuloula\CdnPhp\Source;

/**
 * Allowed source domains and their aliases, built from a single list such as
 * `ex=example.com/secret, blog=blog.example.com, assets.example.org`.
 *
 * - `alias=domain[/path]`: the alias maps to the domain (and optional path); the domain is allowed.
 * - `domain`: the domain is allowed, without alias.
 */
final class SourceRegistry
{
    private const string ALIAS_PATTERN = '/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?$/i';

    /**
     * @param string[] $allowedDomains
     * @param array<string, string> $aliases alias => domain[/path]
     */
    private function __construct(
        private readonly array $allowedDomains,
        private readonly array $aliases,
    ) {
    }

    /** @throws \InvalidArgumentException */
    public static function fromString(string $sources): self
    {
        $allowedDomains = [];
        $aliases = [];

        foreach (self::entries($sources) as $entry) {
            [$alias, $target] = self::parseEntry($entry);
            $target = self::normalizeTarget($target, $entry);

            if (null !== $alias) {
                if (true === \array_key_exists($alias, $aliases)) {
                    throw new \InvalidArgumentException("Source alias '{$alias}' is defined more than once.");
                }
                $aliases[$alias] = $target;
            }

            $allowedDomains[] = explode('/', $target, 2)[0];
        }

        return new self(array_values(array_unique($allowedDomains)), $aliases);
    }

    /**
     * Builds the registry from the former ALLOWED_DOMAINS and DOMAINS_ALIASES (`domain[/path]=alias`) variables.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromLegacy(string $allowedDomains, string $domainsAliases): self
    {
        $entries = self::entries($allowedDomains);
        foreach (self::entries($domainsAliases) as $entry) {
            if (false === str_contains($entry, '=')) {
                throw new \InvalidArgumentException("Domain alias '{$entry}' must use the format 'domain=alias'.");
            }
            $entries[] = $entry;
        }

        return self::fromString(implode(',', $entries));
    }

    /** @return string[] */
    private static function entries(string $list): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $list)), static fn (string $entry) => '' !== $entry));
    }

    /**
     * Accepts `alias=domain` and `domain=alias` (the former DOMAINS_ALIASES order): the alias is the side
     * without dot nor slash.
     *
     * @return array{?string, string}
     *
     * @throws \InvalidArgumentException
     */
    private static function parseEntry(string $entry): array
    {
        if (false === str_contains($entry, '=')) {
            return [null, $entry];
        }

        [$left, $right] = array_map(trim(...), explode('=', $entry, 2));
        $leftIsAlias = 1 === preg_match(self::ALIAS_PATTERN, $left);
        $rightIsAlias = 1 === preg_match(self::ALIAS_PATTERN, $right);

        return match (true) {
            $leftIsAlias && !$rightIsAlias => [$left, $right],
            $rightIsAlias && !$leftIsAlias => [$right, $left],
            default => throw new \InvalidArgumentException("Source '{$entry}' must use the format 'alias=domain[/path]' (alias: letters, digits, '-' and '_')."),
        };
    }

    /** @throws \InvalidArgumentException */
    private static function normalizeTarget(string $target, string $entry): string
    {
        $target = (string) preg_replace('#^https?://#i', '', trim($target));
        $target = rtrim((string) preg_replace('#^www\.#i', '', $target), '/');

        [$domain] = explode('/', $target, 2);
        $domain = strtolower($domain);

        if (false === str_contains($domain, '.')
            || false === filter_var($domain, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME)
        ) {
            throw new \InvalidArgumentException("Source '{$entry}' does not contain a valid domain.");
        }

        return $domain . substr($target, \strlen($domain));
    }

    /** @return string[] */
    public function allowedDomains(): array
    {
        return $this->allowedDomains;
    }

    /** @return array<string, string> alias => domain[/path] */
    public function aliases(): array
    {
        return $this->aliases;
    }
}
