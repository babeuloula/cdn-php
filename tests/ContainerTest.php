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

namespace BaBeuloula\CdnPhp\Tests;

use BaBeuloula\CdnPhp\Container;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ContainerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envBackup = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;

        parent::tearDown();
    }

    #[Test]
    public function allowedDomainsAreTrimmed(): void
    {
        unset($_ENV['SOURCES']);
        $_ENV['ALLOWED_DOMAINS'] = ' example.com , cdn.example.org,, ';

        static::assertSame(['example.com', 'cdn.example.org'], $this->bootContainer()->get('allowed_domains'));
    }

    #[Test]
    public function cacheTtlDefaultsToOneYear(): void
    {
        unset($_ENV['CACHE_TTL']);

        static::assertSame(31536000, $this->bootContainer()->get('cache_ttl'));
    }

    #[Test]
    public function cacheTtlCanBeConfigured(): void
    {
        $_ENV['CACHE_TTL'] = '60';

        static::assertSame(60, $this->bootContainer()->get('cache_ttl'));
    }

    #[Test]
    public function sourcesTakePrecedenceOverLegacyVariables(): void
    {
        $_ENV['SOURCES'] = 'ex=example.com/secret, assets.example.org';
        $_ENV['ALLOWED_DOMAINS'] = 'legacy.example.net';

        $container = $this->bootContainer();

        static::assertSame(['example.com', 'assets.example.org'], $container->get('allowed_domains'));
        static::assertSame(['ex' => 'example.com/secret'], $container->get('domains_aliases'));
    }

    private function bootContainer(): Container
    {
        $container = new Container();
        $container->add(HttpFetcher::class, static::createStub(HttpFetcher::class));
        $container->add(FilesystemAdapter::class, new InMemoryFilesystemAdapter());
        $container->boot();

        return $container;
    }
}
