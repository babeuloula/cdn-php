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

namespace BaBeuloula\CdnPhp;

use Aws\S3\S3Client;
use BaBeuloula\CdnPhp\Cache\Cache;
use BaBeuloula\CdnPhp\Flysystem\Adapter\UrlFilesystemAdapter;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Processor\StaticAssetProcessor;
use BaBeuloula\CdnPhp\Security\SsrfValidator;
use BaBeuloula\CdnPhp\Security\UrlSigner;
use BaBeuloula\CdnPhp\Source\SourceRegistry;
use BaBeuloula\CdnPhp\Storage\Storage;
use Bref\Logger\StderrLogger as BrefLogger;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter;
use League\Flysystem\Filesystem as LeagueFilesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\Visibility;
use Psr\Log\LoggerInterface;

final class Container
{
    private const string KEY_ALLOWED_DOMAINS = 'allowed_domains';
    private const string KEY_DOMAINS_ALIASES = 'domains_aliases';
    private const string KEY_STORAGE_DRIVER = 'storage_driver';
    private const string KEY_STORAGE_PATH = 'storage_path';
    private const string KEY_CACHE_TTL = 'cache_ttl';
    private const string KEY_AVIF_COMPRESSION = 'avif_compression';
    private const string KEY_JPEG_COMPRESSION = 'jpeg_compression';
    private const string KEY_WEBP_COMPRESSION = 'webp_compression';
    private const string KEY_AVIF_ENABLED = 'avif_enabled';
    private const string KEY_WEBP_ENABLED = 'webp_enabled';
    private const string KEY_FETCH_TIMEOUT = 'fetch_timeout';
    private const string KEY_FETCH_MAX_SIZE = 'fetch_max_size';
    private const string KEY_FETCH_ALLOW_REDIRECTS = 'fetch_allow_redirects';
    private const string KEY_FORCE_TOKEN = 'force_token';
    private const string KEY_CORS_ALLOW_ORIGIN = 'cors_allow_origin';
    private const string DEFAULT_CACHE_TTL = '31536000'; // 1 year

    /** @var array<string, mixed> */
    private array $container = [];

    public function boot(): void
    {
        $this->bootLogger();
        $this->bootDomains();
        $this->bootHttpFetcher();
        $this->bootStorage();
        $this->bootImageProcessor();
        $this->bootStaticAssetProcessor();
        $this->bootCache();

        $this->add(self::KEY_FORCE_TOKEN, $this->getEnv('FORCE_TOKEN') ?? '');

        $signatureSecret = $this->getEnv('SIGNATURE_SECRET') ?? '';
        $urlSigner = ('' !== $signatureSecret)
            ? new UrlSigner(
                $signatureSecret,
                true === filter_var($this->getEnv('SIGNATURE_ACCEPT_LEGACY') ?? '0', \FILTER_VALIDATE_BOOLEAN),
            )
            : null;

        $this->add(
            Cdn::class,
            new Cdn(
                $this->get(self::KEY_ALLOWED_DOMAINS),
                $this->get(self::KEY_DOMAINS_ALIASES),
                $this->get(Storage::class),
                $this->get(ImageProcessor::class),
                $this->get(StaticAssetProcessor::class),
                $this->get(Cache::class),
                $this->get(LoggerInterface::class),
                $this->get(self::KEY_FORCE_TOKEN),
                $urlSigner,
                // Shown on the home page to check which version is deployed
                $this->getEnv('APP_VERSION') ?? '',
                $this->get(self::KEY_AVIF_ENABLED),
                $this->get(self::KEY_WEBP_ENABLED),
            ),
        );
    }

    public function add(string $key, mixed $value): void
    {
        if (true === \array_key_exists($key, $this->container)) {
            return;
        }

        $this->container[$key] = $value;
    }

    public function get(string $key): mixed
    {
        if (false === \array_key_exists($key, $this->container)) {
            throw new \InvalidArgumentException("Key '{$key}' does not exist.");
        }

        return $this->container[$key];
    }

    private function getEnv(string $key, ?string $default = null): ?string
    {
        if (false === \array_key_exists($key, $_ENV)) {
            return $default;
        }

        return (string) $_ENV[$key];
    }

    private function bootLogger(): void
    {
        $this->add(
            LoggerInterface::class,
            new BrefLogger(
                $this->getEnv('LOG_LEVEL') ?? 'debug',
                $this->getEnv('LOG_STREAM') ?? 'php://stderr',
            ),
        );
    }

    private function bootDomains(): void
    {
        $registry = $this->buildSourceRegistry();

        $this->add(SourceRegistry::class, $registry);
        $this->add(self::KEY_DOMAINS_ALIASES, $registry->aliases());
        $this->add(self::KEY_ALLOWED_DOMAINS, $registry->allowedDomains());
    }

    private function buildSourceRegistry(): SourceRegistry
    {
        $sources = trim($this->getEnv('SOURCES') ?? '');
        if ('' !== $sources) {
            return SourceRegistry::fromString($sources);
        }

        $registry = SourceRegistry::fromLegacy(
            $this->getEnv('ALLOWED_DOMAINS') ?? '',
            $this->getEnv('DOMAINS_ALIASES') ?? '',
        );

        if ([] !== $registry->allowedDomains()) {
            /** @var LoggerInterface $logger */
            $logger = $this->get(LoggerInterface::class);
            $logger->notice('ALLOWED_DOMAINS and DOMAINS_ALIASES are deprecated, use SOURCES instead.');
        }

        return $registry;
    }

    private function bootHttpFetcher(): void
    {
        $this->add(self::KEY_FETCH_TIMEOUT, (int) ($this->getEnv('FETCH_TIMEOUT') ?? '10'));
        $this->add(self::KEY_FETCH_MAX_SIZE, (int) ($this->getEnv('FETCH_MAX_SIZE') ?? '52428800'));
        $this->add(
            self::KEY_FETCH_ALLOW_REDIRECTS,
            true === filter_var($this->getEnv('FETCH_ALLOW_REDIRECTS') ?? '0', \FILTER_VALIDATE_BOOLEAN),
        );
        $this->add(SsrfValidator::class, new SsrfValidator());
        $this->add(
            HttpFetcher::class,
            new HttpFetcher(
                $this->get(self::KEY_FETCH_TIMEOUT),
                $this->get(self::KEY_FETCH_MAX_SIZE),
                $this->get(self::KEY_FETCH_ALLOW_REDIRECTS),
                $this->get(SsrfValidator::class),
                $this->isAllowedHost(...),
            ),
        );
    }

    /**
     * Redirect targets must stay on an allowed source (`www.` is ignored, as in SOURCES).
     */
    private function isAllowedHost(string $host): bool
    {
        /** @var string[] $allowedDomains */
        $allowedDomains = $this->get(self::KEY_ALLOWED_DOMAINS);

        return \in_array((string) preg_replace('#^www\.#i', '', $host), $allowedDomains, true);
    }

    private function bootStorage(): void
    {
        $this->add(self::KEY_STORAGE_DRIVER, $this->getEnv('STORAGE_DRIVER'));
        $this->add(self::KEY_STORAGE_PATH, $this->getEnv('STORAGE_PATH'));
        $s3Client = null;
        switch ($this->get(self::KEY_STORAGE_DRIVER)) {
            case 's3':
                $s3Client = new S3Client($this->s3ClientConfig());
                $this->add(S3Client::class, $s3Client);

                $this->add(
                    FilesystemAdapter::class,
                    new AwsS3V3Adapter(
                        client: $s3Client,
                        bucket: $this->getEnv('S3_BUCKET') ?? '',
                        visibility: new PortableVisibilityConverter(Visibility::PRIVATE),
                    ),
                );
                break;

            case 'local':
                $this->add(
                    FilesystemAdapter::class,
                    new LocalFilesystemAdapter(
                        $this->get(self::KEY_STORAGE_PATH),
                    ),
                );
                break;

            default:
                $driver = $this->get(self::KEY_STORAGE_DRIVER);
                throw new \InvalidArgumentException("Unsupported storage driver '{$driver}'.");
        }

        $this->add(
            UrlFilesystemAdapter::class,
            new UrlFilesystemAdapter(
                $this->get(HttpFetcher::class),
            ),
        );
        $this->add(LeagueFilesystem::class, new LeagueFilesystem($this->get(FilesystemAdapter::class)));
        $this->add(
            Storage::class,
            new Storage(
                $this->get(LeagueFilesystem::class),
                $this->get(HttpFetcher::class),
                $this->get(LoggerInterface::class),
                // Direct S3 reads only when the files really are on S3 (an adapter may have been set beforehand)
                ($this->get(FilesystemAdapter::class) instanceof AwsS3V3Adapter) ? $s3Client : null,
                $this->getEnv('S3_BUCKET') ?? '',
            ),
        );
    }

    /**
     * S3_ENDPOINT and the access keys are optional: on Amazon S3, the SDK finds the endpoint from the region and the
     * credentials of the Lambda role, so no key has to be stored.
     *
     * @return array<string, mixed>
     */
    private function s3ClientConfig(): array
    {
        $config = [
            'version' => $this->getEnv('S3_VERSION', 'latest'),
            'region' => $this->getEnv('S3_REGION'),
            'use_path_style_endpoint' => 1 === ((int) $this->getEnv('S3_PATH_STYLE_ENDPOINT', '1')),
        ];

        $endpoint = $this->getEnv('S3_ENDPOINT') ?? '';
        if ('' !== $endpoint) {
            $config['endpoint'] = $endpoint;
        }

        $accessKey = $this->getEnv('S3_ACCESS_KEY') ?? '';
        if ('' !== $accessKey) {
            $config['credentials'] = ['key' => $accessKey, 'secret' => $this->getEnv('S3_SECRET_KEY') ?? ''];
        }

        return $config;
    }

    private function bootCache(): void
    {
        $this->add(self::KEY_CACHE_TTL, (int) ($this->getEnv('CACHE_TTL') ?? self::DEFAULT_CACHE_TTL));
        $this->add(self::KEY_CORS_ALLOW_ORIGIN, $this->getEnv('CORS_ALLOW_ORIGIN') ?? '*');
        $this->add(
            Cache::class,
            new Cache(
                $this->get(Storage::class),
                $this->get(self::KEY_CACHE_TTL),
                $this->get(self::KEY_CORS_ALLOW_ORIGIN),
                $this->get(ImageProcessor::class),
            ),
        );
    }

    private function bootImageProcessor(): void
    {
        $this->add(self::KEY_AVIF_COMPRESSION, (int) ($this->getEnv('AVIF_COMPRESSION') ?? '85'));
        $this->add(self::KEY_JPEG_COMPRESSION, (int) ($this->getEnv('JPEG_COMPRESSION') ?? '75'));
        $this->add(self::KEY_WEBP_COMPRESSION, (int) ($this->getEnv('WEBP_COMPRESSION') ?? '75'));

        $this->add(
            self::KEY_AVIF_ENABLED,
            filter_var($this->getEnv('AVIF_ENABLED') ?? 'true', \FILTER_VALIDATE_BOOLEAN),
        );
        $this->add(
            self::KEY_WEBP_ENABLED,
            filter_var($this->getEnv('WEBP_ENABLED') ?? 'true', \FILTER_VALIDATE_BOOLEAN),
        );

        $this->add(
            ImageProcessor::class,
            new ImageProcessor(
                $this->get(FilesystemAdapter::class),
                $this->get(UrlFilesystemAdapter::class),
                $this->get(LoggerInterface::class),
                $this->get(self::KEY_JPEG_COMPRESSION),
                $this->get(self::KEY_AVIF_COMPRESSION),
                $this->get(self::KEY_WEBP_COMPRESSION),
                (int) ($this->getEnv('AVIF_SPEED') ?? '8'),
            ),
        );
    }

    private function bootStaticAssetProcessor(): void
    {
        $this->add(
            StaticAssetProcessor::class,
            new StaticAssetProcessor(
                $this->get(FilesystemAdapter::class),
                $this->get(LoggerInterface::class),
            ),
        );
    }
}
