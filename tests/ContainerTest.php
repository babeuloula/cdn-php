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

use Aws\S3\S3Client;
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

    #[Test]
    public function s3WithoutEndpointNorKeysUsesAmazonS3AndTheLambdaRole(): void
    {
        $_ENV['STORAGE_DRIVER'] = 's3';
        $_ENV['S3_REGION'] = 'eu-west-3';
        $_ENV['S3_ENDPOINT'] = '';
        $_ENV['S3_ACCESS_KEY'] = '';
        $_ENV['S3_PATH_STYLE_ENDPOINT'] = '0';
        // What Lambda provides to the function
        $_SERVER['AWS_ACCESS_KEY_ID'] = 'ASIA-role';
        $_SERVER['AWS_SECRET_ACCESS_KEY'] = 'role-secret';
        putenv('AWS_ACCESS_KEY_ID=ASIA-role');
        putenv('AWS_SECRET_ACCESS_KEY=role-secret');

        try {
            /** @var S3Client $client */
            $client = $this->bootContainer()->get(S3Client::class);

            static::assertSame('s3.eu-west-3.amazonaws.com', $client->getEndpoint()->getHost());
            static::assertSame('ASIA-role', $client->getCredentials()->wait()->getAccessKeyId());
        } finally {
            putenv('AWS_ACCESS_KEY_ID');
            putenv('AWS_SECRET_ACCESS_KEY');
            unset($_SERVER['AWS_ACCESS_KEY_ID'], $_SERVER['AWS_SECRET_ACCESS_KEY']);
        }
    }

    #[Test]
    public function s3CompatibleStorageUsesItsEndpointAndKeys(): void
    {
        $_ENV['STORAGE_DRIVER'] = 's3';
        $_ENV['S3_REGION'] = 'fr-par';
        $_ENV['S3_ENDPOINT'] = 'https://s3.fr-par.scw.cloud';
        $_ENV['S3_ACCESS_KEY'] = 'scw-key';
        $_ENV['S3_SECRET_KEY'] = 'scw-secret';

        /** @var S3Client $client */
        $client = $this->bootContainer()->get(S3Client::class);

        static::assertSame('s3.fr-par.scw.cloud', $client->getEndpoint()->getHost());
        static::assertSame('scw-key', $client->getCredentials()->wait()->getAccessKeyId());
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
