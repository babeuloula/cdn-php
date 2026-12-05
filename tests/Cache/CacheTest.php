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

namespace BaBeuloula\CdnPhp\Tests\Cache;

use BaBeuloula\CdnPhp\Cache\Cache;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Storage\StoredFile;
use BaBeuloula\CdnPhp\Tests\TestCase;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(
            static::TEST_FILENAME,
            static::getTestImageContent(),
            new Config(),
        );
    }

    /** @return \Generator<string, array{string, string, ?string}> */
    public static function staticFileProvider(): \Generator
    {
        $sandbox = "default-src 'none'; sandbox";

        yield 'txt' => ['file.txt', 'text/plain; charset=UTF-8', $sandbox];
        yield 'json' => ['file.json', 'application/json', $sandbox];
        yield 'xml' => ['file.xml', 'application/xml', $sandbox];
        yield 'map' => ['file.map', 'application/json', $sandbox];
        yield 'webmanifest' => ['file.webmanifest', 'application/manifest+json', $sandbox];
        yield 'css' => ['file.css', 'text/css', null];
        yield 'js' => ['file.js', 'text/javascript', null];
        yield 'woff2' => ['file.woff2', 'font/woff2', null];
        yield 'unknown' => ['file.bin', 'application/octet-stream', null];
    }

    #[Test]
    public function canCreateAResponseWithoutWebpSupport(): void
    {
        $defaultTtl = $this->getContainer('cache_ttl');

        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request());

        static::assertSame(static::getTestImageContent(), $response->getContent());
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        static::assertGreaterThan(0, $response->headers->get('Content-Length'));
        static::assertSame('immutable, max-age=' . $defaultTtl . ', public', $response->headers->get('Cache-Control'));
        static::assertNotNull($response->headers->get('Last-Modified'));
        static::assertSame('Accept', $response->headers->get('Vary'));
        static::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        static::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function corsHeaderAbsentWhenCorsAllowOriginIsNull(): void
    {
        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);
        $cache = new Cache($storage, 3600, null);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request());

        static::assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function corsHeaderSetToCustomOrigin(): void
    {
        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);
        $cache = new Cache($storage, 3600, 'https://example.com');

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request());

        static::assertSame('https://example.com', $response->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function canCreateAResponseWithWebpSupport(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, true, new Request());

        static::assertSame('image/webp', $response->headers->get('Content-Type'));
    }

    #[Test]
    public function canCreateAResponseWithAvifSupport(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), true, false, new Request());

        static::assertSame('image/avif', $response->headers->get('Content-Type'));
    }

    #[Test]
    public function canCreateAResponseWithoutVaryAccept(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request(), varyAccept: false);

        static::assertNull($response->headers->get('Vary'));
    }

    #[Test]
    public function canComputeAMissingDominantColor(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);
        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);
        static::assertFalse($storage->exists(static::TEST_FILENAME . '.color'));

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request(), varyAccept: false);

        static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $response->headers->get('X-Dominant-Color'));
        static::assertTrue($storage->exists(static::TEST_FILENAME . '.color'));
    }

    #[Test]
    public function dominantColorAbsentWithoutImageProcessorNorSidecar(): void
    {
        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);
        $cache = new Cache($storage, 3600, null);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request());

        static::assertNull($response->headers->get('X-Dominant-Color'));
        static::assertNull($response->headers->get('Access-Control-Expose-Headers'));
    }

    #[Test]
    public function dominantColorAbsentForAFileThatIsNotAnImage(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write('broken.png', 'not an image', new Config());

        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse('broken.png', $this->stored('broken.png'), false, false, new Request());

        static::assertNull($response->headers->get('X-Dominant-Color'));
    }

    #[Test]
    #[DataProvider('staticFileProvider')]
    public function contentTypeComesFromTheExtensionNotTheContent(string $path, string $contentType, ?string $csp): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write($path, '<html><body><script>alert(1)</script></body></html>', new Config());

        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $response = $cache->createResponse($path, $this->stored($path), false, false, new Request(), varyAccept: false);

        static::assertSame($contentType, $response->headers->get('Content-Type'));
        static::assertSame($csp, $response->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function canCreateANotModifiedResponse(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);

        $firstResponse = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, new Request());
        $etag = $firstResponse->headers->get('ETag');

        $request = new Request();
        $request->headers->set('If-None-Match', $etag);

        $response = $cache->createResponse(static::TEST_FILENAME, $this->stored(static::TEST_FILENAME), false, false, $request);

        static::assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
    }

    #[Test]
    public function usesTheStoredDominantColorWithoutComputingIt(): void
    {
        /** @var Cache $cache */
        $cache = $this->getContainer(Cache::class);
        $file = new StoredFile(static::getTestImageContent(), 1700000000, '#123456');

        $response = $cache->createResponse(static::TEST_FILENAME, $file, false, false, new Request());

        static::assertSame('#123456', $response->headers->get('X-Dominant-Color'));
        static::assertSame((string) $file->size, $response->headers->get('Content-Length'));
    }

    private function stored(string $path): StoredFile
    {
        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);
        $file = $storage->find($path);
        static::assertNotNull($file);

        return $file;
    }
}
