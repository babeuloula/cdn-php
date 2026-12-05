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

namespace BaBeuloula\CdnPhp\Processor;

use BaBeuloula\CdnPhp\Dto\QueryParams;
use BaBeuloula\CdnPhp\Exception\UnsupportedImageException;
use BaBeuloula\CdnPhp\Flysystem\Adapter\UrlFilesystemAdapter;
use BaBeuloula\CdnPhp\Security\ImageSignature;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Glide\ServerFactory;
use Psr\Log\LoggerInterface;

final class ImageProcessor
{
    /**
     * Intervention Image switches the WebP encoder to lossless mode when quality is 100,
     * which produces files several times larger than the JPEG fallback. Cap it below that.
     */
    public const int MAX_WEBP_QUALITY = 95;

    public function __construct(
        private readonly FilesystemAdapter $adapter,
        private readonly UrlFilesystemAdapter $urlFilesystemAdapter,
        private readonly LoggerInterface $logger,
        private readonly int $jpegCompression,
        private readonly int $avifCompression,
        private readonly int $webpCompression,
    ) {
    }

    private static function clampQuality(int $quality): int
    {
        return max(1, min(100, $quality));
    }

    /**
     * @return string the encoded image
     */
    public function process(
        string $path,
        QueryParams $params,
        bool $outputAvif = false,
        bool $outputWebp = false,
    ): string {
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $content = $this->adapter->read($path);
        if (false === ImageSignature::isSupported($content)) {
            throw new UnsupportedImageException($path);
        }

        if ('gif' === $extension) {
            return $this->processAnimated($path, $content, $params, $outputWebp);
        }

        // Animated WebP sources always stay WebP regardless of the Accept header
        if ('webp' === $extension) {
            return $this->processAnimated($path, $content, $params, true);
        }

        // Glide's own cache is not used: the result is returned and stored by the caller,
        // so a forced re-fetch always produces a fresh image
        $server = ServerFactory::create(
            [
                'source' => new Filesystem($this->adapter),
                'cache' => new Filesystem($this->adapter),
                'watermarks' => new Filesystem($this->urlFilesystemAdapter),
                // Metadata (EXIF, comments) is stripped by the encoder; ICC profiles are kept
                'driver' => ['driver' => 'imagick', 'strip' => true],
            ],
        );

        $quality = match (true) {
            $outputAvif => self::clampQuality($this->avifCompression),
            $outputWebp => min(self::clampQuality($this->webpCompression), self::MAX_WEBP_QUALITY),
            default => self::clampQuality($this->jpegCompression),
        };
        $glideParams = [...$params->toArray(), 'q' => $quality];

        $glideParams['fm'] = match (true) {
            $outputAvif => 'avif',
            $outputWebp => 'webp',
            // PNG keeps its alpha channel; every other format falls back to JPEG
            'png' === $extension => 'png',
            default => 'jpg',
        };

        $this->logger->info(
            'Process image: {path} with params {params}',
            [
                'path' => $path,
                'params' => json_encode($glideParams, flags: \JSON_THROW_ON_ERROR),
            ]
        );

        return $server->getApi()->run($content, $glideParams);
    }

    /**
     * @param string $image encoded image (use the processed image: it is much smaller than the original)
     */
    public function extractDominantColor(string $image): ?string
    {
        try {
            $imagick = new \Imagick();
            $imagick->readImageBlob($image);
            $imagick->resizeImage(1, 1, \Imagick::FILTER_LANCZOS, 1);
            $pixel = $imagick->getImagePixelColor(0, 0);
            $color = $pixel->getColor();
            $imagick->clear();

            return \sprintf('#%02x%02x%02x', $color['r'], $color['g'], $color['b']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function processAnimated(string $path, string $content, QueryParams $params, bool $outputWebp = false): string
    {
        $imagick = new \Imagick();
        $imagick->readImageBlob($content);
        $animation = $imagick->coalesceImages();

        if ($params->width > 0 || null !== $params->height) {
            $width = $params->width > 0 ? $params->width : 0;
            $height = $params->height ?? 0;
            // bestfit only makes sense when both dimensions are constrained
            $bestfit = false;
            if ($width > 0 && $height > 0) {
                $bestfit = true;
            }

            foreach ($animation as $frame) {
                $frame->thumbnailImage($width, $height, $bestfit);
            }

            $animation = $animation->deconstructImages();
        }

        if (true === $outputWebp) {
            $animation->setFormat('WEBP');
        }

        $animation->stripImage();
        $blob = $animation->getImagesBlob();
        $animation->clear();
        $imagick->clear();

        $this->logger->info(
            'Process animated image: {path} with params {params}',
            [
                'path' => $path,
                'params' => json_encode($params->toArray(), flags: \JSON_THROW_ON_ERROR),
            ]
        );

        return $blob;
    }
}
