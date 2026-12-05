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

namespace BaBeuloula\CdnPhp\Storage;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use BaBeuloula\CdnPhp\Exception\FileNotFoundException;
use BaBeuloula\CdnPhp\Exception\FileTooLargeException;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use League\Flysystem\Filesystem;
use Psr\Log\LoggerInterface;

final class Storage
{
    /** S3 object metadata (`x-amz-meta-dominant-color`) holding the dominant color of a processed image */
    public const string COLOR_METADATA = 'dominant-color';
    /** Sidecar file holding the dominant color when the storage has no object metadata (local driver) */
    private const string COLOR_SIDECAR_SUFFIX = '.color';

    /**
     * @param ?S3Client $s3Client with the S3 driver: cached files are read with a single GetObject (content, size, date
     *                            and dominant color at once) instead of one request per piece of information
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly HttpFetcher $httpFetcher,
        private readonly LoggerInterface $logger,
        private readonly ?S3Client $s3Client = null,
        private readonly string $bucket = '',
    ) {
    }

    /**
     * The stored file, or null when it does not exist.
     */
    public function find(string $path): ?StoredFile
    {
        if (null !== $this->s3Client) {
            return $this->findOnS3($this->s3Client, $path);
        }

        if (false === $this->exists($path)) {
            return null;
        }

        $colorPath = $path . self::COLOR_SIDECAR_SUFFIX;
        $color = (true === $this->exists($colorPath)) ? trim($this->read($colorPath)) : null;

        return new StoredFile($this->read($path), $this->lastModified($path), $color);
    }

    /**
     * Stores the dominant color of an already stored image.
     */
    public function saveDominantColor(string $path, string $dominantColor): void
    {
        if (null === $this->s3Client) {
            $this->filesystem->write($path . self::COLOR_SIDECAR_SUFFIX, $dominantColor);

            return;
        }

        // Copied onto itself with new metadata: S3 does not transfer the content again
        $this->s3Client->copyObject(
            [
                'Bucket' => $this->bucket,
                'Key' => $path,
                'CopySource' => $this->bucket . '/' . str_replace('%2F', '/', rawurlencode($path)),
                'MetadataDirective' => 'REPLACE',
                'Metadata' => [self::COLOR_METADATA => $dominantColor],
            ],
        );
    }

    /**
     * @param ?string $version cache version (`v`): a new version stores and fetches a new copy of the original
     */
    public function fetchFile(string $url, string $domain, bool $force = false, ?string $version = null): string
    {
        $this->logger->debug('Fetching file: {url}', ['url' => $url]);

        $extension = pathinfo($url, \PATHINFO_EXTENSION);
        $hashInput = (null !== $version) ? "{$url}:v={$version}" : $url;
        $filename = md5($hashInput) . '.' . $extension;
        $path = \sprintf(
            '%s/original/%s',
            $domain,
            $filename,
        );

        if (true === $this->exists($path) && false === $force) {
            $this->logger->debug('Original file already saved: {path}', ['path' => $path]);

            return $path;
        }

        try {
            $content = $this->httpFetcher->fetch($url);
        } catch (FileTooLargeException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new FileNotFoundException($url, $e);
        }

        $this->save($path, $content);

        return $path;
    }

    public function read(string $path): string
    {
        return $this->filesystem->read($path);
    }

    public function mimeType(string $path): string
    {
        return $this->filesystem->mimeType($path);
    }

    public function fileSize(string $path): int
    {
        return $this->filesystem->fileSize($path);
    }

    public function lastModified(string $path): int
    {
        return $this->filesystem->lastModified($path);
    }

    /**
     * @param ?string $dominantColor stored with the file: S3 object metadata, or a sidecar file on other drivers
     */
    public function save(string $path, string $content, ?string $dominantColor = null): void
    {
        $this->logger->debug('Save file on storage: {path}', ['path' => $path]);

        if (null === $dominantColor) {
            $this->filesystem->write($path, $content);

            return;
        }

        if (null !== $this->s3Client) {
            $this->filesystem->write($path, $content, ['Metadata' => [self::COLOR_METADATA => $dominantColor]]);

            return;
        }

        $this->filesystem->write($path, $content);
        $this->filesystem->write($path . self::COLOR_SIDECAR_SUFFIX, $dominantColor);
    }

    public function exists(string $path): bool
    {
        return $this->filesystem->fileExists($path);
    }

    private function findOnS3(S3Client $s3Client, string $path): ?StoredFile
    {
        try {
            $result = $s3Client->getObject(['Bucket' => $this->bucket, 'Key' => $path]);
        } catch (S3Exception $exception) {
            if (404 === $exception->getStatusCode()) {
                return null;
            }

            throw $exception;
        }

        $lastModified = $result['LastModified'] ?? null;
        $metadata = $result['Metadata'] ?? [];
        $color = \is_array($metadata) ? ($metadata[self::COLOR_METADATA] ?? null) : null;

        return new StoredFile(
            (string) $result['Body'],
            $lastModified instanceof \DateTimeInterface ? $lastModified->getTimestamp() : time(),
            (true === \is_string($color) && '' !== $color) ? $color : null,
        );
    }
}
