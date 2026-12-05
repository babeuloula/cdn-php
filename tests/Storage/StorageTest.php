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

namespace BaBeuloula\CdnPhp\Tests\Storage;

use BaBeuloula\CdnPhp\Decoder\UriDecoder;
use BaBeuloula\CdnPhp\Exception\FileNotFoundException;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Tests\TestCase;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;

class StorageTest extends TestCase
{
    private UriDecoder $decoder;
    private Storage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->decoder = new UriDecoder(static::TEST_BASE_URI);

        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);

        $this->storage = $storage;
    }

    #[Test]
    public function canFetchAnImage(): void
    {
        static::assertSame(
            static::TEST_ORIGINAL_PATH,
            $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain()),
        );
    }

    #[Test]
    public function canFetchAnExistingImage(): void
    {
        $this->storage->save(static::TEST_ORIGINAL_PATH, 'foo_content');

        static::assertSame(
            static::TEST_ORIGINAL_PATH,
            $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain()),
        );
    }

    #[Test]
    public function canForceFetchAnAlreadyCachedImage(): void
    {
        $this->storage->save(static::TEST_ORIGINAL_PATH, 'stale_content');

        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain(), true);

        static::assertNotSame('stale_content', $this->storage->read(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function newVersionFetchesANewCopyOfTheOriginal(): void
    {
        $this->storage->save(static::TEST_ORIGINAL_PATH, 'stale_content');

        $path = $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain(), version: '2');

        static::assertNotSame(static::TEST_ORIGINAL_PATH, $path);
        static::assertSame(static::TEST_DOMAIN . '/original/' . md5(static::TEST_BASE_URI . ':v=2') . '.jpg', $path);
        static::assertNotSame('stale_content', $this->storage->read($path));
        static::assertSame('stale_content', $this->storage->read(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function cantFetchANotfoundImage(): void
    {
        $decoder = new UriDecoder('http://example.com/not-found.jpg');

        /** @var Storage $storage */
        $storage = $this->getContainer(Storage::class);

        static::expectException(FileNotFoundException::class);
        $storage->fetchFile($decoder->getImageUrl(), $decoder->getDomain());
    }

    #[Test]
    public function canReadAnImage(): void
    {
        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain());

        static::assertIsString($this->storage->read(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function canReadAsStreamAnImage(): void
    {
        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain());

        static::assertIsResource($this->storage->readStream(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function canGetMimetypeOfAnImage(): void
    {
        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain());

        static::assertSame(
            'image/jpeg',
            $this->storage->mimeType(static::TEST_ORIGINAL_PATH),
        );
    }

    #[Test]
    public function canGetFilesizeOfAnImage(): void
    {
        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain());

        static::assertGreaterThan(0, $this->storage->fileSize(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function canGetLastModifiedOfAnImage(): void
    {
        $this->storage->fetchFile($this->decoder->getImageUrl(), $this->decoder->getDomain());

        static::assertGreaterThan(0, $this->storage->lastModified(static::TEST_ORIGINAL_PATH));
    }

    #[Test]
    public function canReadMetadata(): void
    {
        $this->storage->save('example.com/meta.txt', 'hello');

        $metadata = $this->storage->metadata('example.com/meta.txt');

        static::assertSame(5, $metadata['fileSize']);
        static::assertSame('text/plain', $metadata['mimeType']);
        static::assertGreaterThan(0, $metadata['lastModified']);
    }

    #[Test]
    public function metadataUsesASingleRequestWhenTheAdapterReturnsEverything(): void
    {
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter
            ->expects(static::once())
            ->method('fileSize')
            ->with('a.jpg')
            ->willReturn(new FileAttributes('a.jpg', 12, null, 1700000000, 'image/jpeg'));
        $adapter->expects(static::never())->method('mimeType');
        $adapter->expects(static::never())->method('lastModified');

        $storage = new Storage(new Filesystem($adapter), static::createStub(HttpFetcher::class), new NullLogger(), $adapter);

        static::assertSame(
            ['fileSize' => 12, 'mimeType' => 'image/jpeg', 'lastModified' => 1700000000],
            $storage->metadata('a.jpg'),
        );
    }

    #[Test]
    public function metadataWorksWithoutAdapter(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('a.txt', 'abc');

        $storage = new Storage($filesystem, static::createStub(HttpFetcher::class), new NullLogger());

        static::assertSame(3, $storage->metadata('a.txt')['fileSize']);
        static::assertSame('text/plain', $storage->metadata('a.txt')['mimeType']);
    }
}
