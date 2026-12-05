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

namespace BaBeuloula\CdnPhp\Tests\Processor;

use BaBeuloula\CdnPhp\Dto\QueryParams;
use BaBeuloula\CdnPhp\Flysystem\Adapter\UrlFilesystemAdapter;
use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Tests\TestCase;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;

class ImageProcessorTest extends TestCase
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

    #[Test]
    public function canProcessImage(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        static::assertSame(
            static::TEST_CACHE_PATH,
            $imageProcessor->process('image.jpg', QueryParams::fromArray([]))
        );
    }

    #[Test]
    public function webpQualityOfOneHundredStaysLossy(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);

        $imageProcessor = new ImageProcessor(
            $adapter,
            $this->getContainer(UrlFilesystemAdapter::class),
            $this->getContainer(LoggerInterface::class),
            100,
            100,
            100,
        );

        $resultPath = $imageProcessor->process('image.jpg', QueryParams::fromArray([]), outputWebp: true);
        $content = new Filesystem($adapter)->read($resultPath);

        static::assertSame('WEBP', substr($content, 8, 4));
        static::assertStringNotContainsString('VP8L', $content, 'WebP output must never be lossless');
        static::assertStringContainsString('VP8 ', $content);
    }

    #[Test]
    public function processedImageHasNoMetadata(): void
    {
        $source = new \Imagick();
        $source->readImageBlob(static::getTestImageContent());
        $source->setImageFormat('jpeg');
        $source->commentImage('secret-comment');
        $source->setImageProperty('exif:Artist', 'secret-artist');

        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write('meta.jpg', $source->getImageBlob(), new Config());
        $source->clear();

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        foreach ([[false, false], [false, true], [true, false]] as [$avif, $webp]) {
            $resultPath = $imageProcessor->process('meta.jpg', QueryParams::fromArray([]), $avif, $webp);
            $content = new Filesystem($adapter)->read($resultPath);

            static::assertStringNotContainsString('secret-comment', $content);
            static::assertStringNotContainsString('secret-artist', $content);
        }
    }

    #[Test]
    public function pngFallbackKeepsTransparency(): void
    {
        $source = new \Imagick();
        $source->newImage(20, 20, new \ImagickPixel('transparent'), 'png');
        $source->setImageFormat('png');

        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write('alpha.png', $source->getImageBlob(), new Config());
        $source->clear();

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);
        $resultPath = $imageProcessor->process('alpha.png', QueryParams::fromArray([]));

        $result = new \Imagick();
        $result->readImageBlob(new Filesystem($adapter)->read($resultPath));

        static::assertSame('PNG', $result->getImageFormat());
        static::assertTrue($result->getImageAlphaChannel());
        static::assertSame(0.0, $result->getImagePixelColor(0, 0)->getColorValue(\Imagick::COLOR_ALPHA));
        $result->clear();
    }

    #[Test]
    public function canProcessAnimatedGif(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(
            static::TEST_GIF_FILENAME,
            static::getTestAnimatedGifContent(),
            new Config(),
        );

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $resultPath = $imageProcessor->process(static::TEST_GIF_FILENAME, QueryParams::fromArray([]));

        static::assertSame(static::TEST_GIF_CACHE_PATH, $resultPath);

        $imagick = new \Imagick();
        $imagick->readImageBlob($adapter->read($resultPath));
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated GIF must preserve all frames');
        $imagick->clear();
    }

    #[Test]
    public function canProcessAnimatedGifWithResize(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(
            static::TEST_GIF_FILENAME,
            static::getTestAnimatedGifContent(),
            new Config(),
        );

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $resultPath = $imageProcessor->process(
            static::TEST_GIF_FILENAME,
            QueryParams::fromArray(['w' => 5])
        );

        static::assertSame(static::TEST_GIF_CACHE_PATH, $resultPath);

        $imagick = new \Imagick();
        $imagick->readImageBlob($adapter->read($resultPath));
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated GIF must preserve all frames after resize');
        static::assertLessThanOrEqual(5, $imagick->getImageWidth(), 'Width must be resized');
        $imagick->clear();
    }

    #[Test]
    public function canProcessAnimatedGifAsWebp(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(
            static::TEST_GIF_FILENAME,
            static::getTestAnimatedGifContent(),
            new Config(),
        );

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $resultPath = $imageProcessor->process(static::TEST_GIF_FILENAME, QueryParams::fromArray([]), false, true);

        static::assertSame(static::TEST_GIF_WEBP_CACHE_PATH, $resultPath);

        $imagick = new \Imagick();
        $imagick->readImageBlob($adapter->read($resultPath));
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated WebP must preserve all frames');
        static::assertSame('WEBP', $imagick->getImageFormat());
        $imagick->clear();
    }

    #[Test]
    public function canExtractDominantColor(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $color = $imageProcessor->extractDominantColor(static::TEST_FILENAME);

        static::assertNotNull($color);
        static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $color);
    }

    #[Test]
    public function extractDominantColorReturnsNullForNonExistentFile(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        static::assertNull($imageProcessor->extractDominantColor('nonexistent.jpg'));
    }

    #[Test]
    public function canProcessAnimatedWebp(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(
            static::TEST_ANIMATED_WEBP_FILENAME,
            static::getTestAnimatedWebpContent(),
            new Config(),
        );

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $resultPath = $imageProcessor->process(static::TEST_ANIMATED_WEBP_FILENAME, QueryParams::fromArray([]));

        static::assertSame(static::TEST_ANIMATED_WEBP_CACHE_PATH, $resultPath);

        $imagick = new \Imagick();
        $imagick->readImageBlob($adapter->read($resultPath));
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated WebP must preserve all frames');
        static::assertSame('WEBP', $imagick->getImageFormat());
        $imagick->clear();
    }
}
