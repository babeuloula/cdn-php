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

use Aws\Api\DateTimeResult;
use Aws\Command;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use BaBeuloula\CdnPhp\Decoder\UriDecoder;
use BaBeuloula\CdnPhp\Exception\FileNotFoundException;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Tests\TestCase;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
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

    private static function s3Error(string $operation, int $status): S3Exception
    {
        return new S3Exception('S3 error', new Command($operation), ['response' => new Response($status)]);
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
    public function canFindAStoredFileWithItsSidecarColor(): void
    {
        $this->storage->save('example.com/a.jpg', 'content', '#abcdef');

        $file = $this->storage->find('example.com/a.jpg');

        static::assertNotNull($file);
        static::assertSame('content', $file->content);
        static::assertSame(7, $file->size);
        static::assertSame('#abcdef', $file->dominantColor);
        static::assertGreaterThan(0, $file->lastModified);
    }

    #[Test]
    public function findReturnsNullForAMissingFile(): void
    {
        static::assertNull($this->storage->find('example.com/missing.jpg'));
    }

    #[Test]
    public function canSaveTheDominantColorOfAStoredFile(): void
    {
        $this->storage->save('example.com/a.jpg', 'content');
        static::assertNull($this->storage->find('example.com/a.jpg')?->dominantColor);

        $this->storage->saveDominantColor('example.com/a.jpg', '#010203');

        static::assertSame('#010203', $this->storage->find('example.com/a.jpg')?->dominantColor);
    }

    #[Test]
    public function readsACachedFileOnS3WithASingleGetObject(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [
            new Result([
                'Body' => Utils::streamFor('image-bytes'),
                'LastModified' => new DateTimeResult('2026-01-02T03:04:05+00:00'),
                'Metadata' => [Storage::COLOR_METADATA => '#112233'],
            ]),
        ]);

        $file = $storage->find('example.com/a.webp');

        static::assertNotNull($file);
        static::assertSame('image-bytes', $file->content);
        static::assertSame('#112233', $file->dominantColor);
        static::assertSame(1767323045, $file->lastModified);
        static::assertSame([['GetObject', 'cdn', 'example.com/a.webp']], array_map(static fn (CommandInterface $command): array => [$command->getName(), $command['Bucket'], $command['Key']], $commands));
    }

    #[Test]
    public function findOnS3ReturnsNullForAMissingObject(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [self::s3Error('GetObject', 404)]);

        static::assertNull($storage->find('example.com/missing.webp'));
    }

    #[Test]
    public function findOnS3RethrowsOtherErrors(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [self::s3Error('GetObject', 403)]);

        static::expectException(S3Exception::class);
        $storage->find('example.com/a.webp');
    }

    #[Test]
    public function findOnS3WithoutColorNorDate(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [new Result(['Body' => Utils::streamFor('x')])]);

        $file = $storage->find('example.com/a.css');

        static::assertNotNull($file);
        static::assertNull($file->dominantColor);
        static::assertGreaterThan(0, $file->lastModified);
    }

    #[Test]
    public function savesTheDominantColorAsS3Metadata(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [new Result([])]);

        $storage->save('example.com/a.webp', 'image-bytes', '#445566');

        static::assertCount(1, $commands);
        static::assertSame('PutObject', $commands[0]->getName());
        static::assertSame([Storage::COLOR_METADATA => '#445566'], $commands[0]['Metadata']);
    }

    #[Test]
    public function addsTheDominantColorToAnExistingS3ObjectWithoutUploadingIt(): void
    {
        $commands = [];
        $storage = $this->s3Storage($commands, [new Result([])]);

        $storage->saveDominantColor('example.com/a b.webp', '#778899');

        static::assertSame('CopyObject', $commands[0]->getName());
        static::assertSame('cdn/example.com/a%20b.webp', $commands[0]['CopySource']);
        static::assertSame('REPLACE', $commands[0]['MetadataDirective']);
        static::assertSame([Storage::COLOR_METADATA => '#778899'], $commands[0]['Metadata']);
    }

    /**
     * @param list<CommandInterface> $commands
     * @param list<Result|S3Exception> $results
     */
    private function s3Storage(array &$commands, array $results): Storage
    {
        $queue = new MockHandler();
        foreach ($results as $result) {
            $queue->append($result);
        }

        $handler = static function (CommandInterface $command, RequestInterface $request) use (&$commands, $queue): PromiseInterface {
            $commands[] = $command;

            return $queue($command, $request);
        };

        $client = new S3Client(['region' => 'fr-par', 'version' => 'latest', 'credentials' => false, 'handler' => $handler]);

        return new Storage(
            new Filesystem(new AwsS3V3Adapter($client, 'cdn')),
            static::createStub(HttpFetcher::class),
            new NullLogger(),
            $client,
            'cdn',
        );
    }
}
