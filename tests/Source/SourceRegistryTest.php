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

namespace BaBeuloula\CdnPhp\Tests\Source;

use BaBeuloula\CdnPhp\Source\SourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SourceRegistryTest extends TestCase
{
    /** @return \Generator<string, array{string, string}> */
    public static function invalidSourcesProvider(): \Generator
    {
        yield 'duplicate alias' => ['ex=example.com, ex=example.org', "Source alias 'ex' is defined more than once."];
        yield 'two domains' => ['example.com=example.org', "Source 'example.com=example.org' must use the format"];
        yield 'two aliases' => ['foo=bar', "Source 'foo=bar' must use the format"];
        yield 'no dot' => ['localhost', "Source 'localhost' does not contain a valid domain."];
        yield 'invalid domain' => ['ex=exa mple.com', "Source 'ex=exa mple.com' does not contain a valid domain."];
    }

    #[Test]
    public function aliasedDomainsAreAllowedAutomatically(): void
    {
        $registry = SourceRegistry::fromString('ex=example.com/secret, blog=blog.example.com, assets.example.org');

        static::assertSame(['example.com', 'blog.example.com', 'assets.example.org'], $registry->allowedDomains());
        static::assertSame(['ex' => 'example.com/secret', 'blog' => 'blog.example.com'], $registry->aliases());
    }

    #[Test]
    public function acceptsTheFormerDomainEqualsAliasOrder(): void
    {
        $registry = SourceRegistry::fromString('example.com/secret=ex_ample');

        static::assertSame(['ex_ample' => 'example.com/secret'], $registry->aliases());
    }

    #[Test]
    public function normalizesDomains(): void
    {
        $registry = SourceRegistry::fromString('ex=https://www.Example.com/Secret/, www.example.com, example.com');

        static::assertSame(['example.com'], $registry->allowedDomains());
        static::assertSame(['ex' => 'example.com/Secret'], $registry->aliases());
    }

    #[Test]
    public function emptyListAllowsNothing(): void
    {
        $registry = SourceRegistry::fromString(' , ');

        static::assertSame([], $registry->allowedDomains());
        static::assertSame([], $registry->aliases());
    }

    #[Test]
    public function canBuildFromLegacyVariables(): void
    {
        $registry = SourceRegistry::fromLegacy('example.com, cdn.example.org', 'example.com/secret=ex');

        static::assertSame(['example.com', 'cdn.example.org'], $registry->allowedDomains());
        static::assertSame(['ex' => 'example.com/secret'], $registry->aliases());
    }

    #[Test]
    public function legacyAliasWithoutEqualsSignIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Domain alias 'example.com' must use the format 'domain=alias'.");

        SourceRegistry::fromLegacy('', 'example.com');
    }

    #[Test]
    #[DataProvider('invalidSourcesProvider')]
    public function invalidSourcesAreRejected(string $sources, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        SourceRegistry::fromString($sources);
    }
}
