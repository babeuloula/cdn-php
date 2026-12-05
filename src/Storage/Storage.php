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

use BaBeuloula\CdnPhp\Exception\FileNotFoundException;
use BaBeuloula\CdnPhp\Exception\FileTooLargeException;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use Psr\Log\LoggerInterface;

final class Storage
{
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly HttpFetcher $httpFetcher,
        private readonly LoggerInterface $logger,
        private readonly ?FilesystemAdapter $adapter = null,
    ) {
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

    /** @return resource */
    public function readStream(string $path)
    {
        return $this->filesystem->readStream($path);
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
     * Size, MIME type and last modification date in a single metadata request when the adapter supports it
     * (S3 returns them all in one HeadObject).
     *
     * @return array{fileSize: int, mimeType: string, lastModified: int}
     */
    public function metadata(string $path): array
    {
        $attributes = $this->adapter?->fileSize($path) ?? new FileAttributes($path);

        return [
            'fileSize' => $attributes->fileSize() ?? $this->filesystem->fileSize($path),
            'mimeType' => $attributes->mimeType() ?? $this->filesystem->mimeType($path),
            'lastModified' => $attributes->lastModified() ?? $this->filesystem->lastModified($path),
        ];
    }

    public function save(string $path, string $content): void
    {
        $this->logger->debug('Save file on storage: {path}', ['path' => $path]);

        $this->filesystem->write($path, $content);
    }

    public function exists(string $path): bool
    {
        return $this->filesystem->fileExists($path);
    }
}
