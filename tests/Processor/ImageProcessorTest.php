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
use BaBeuloula\CdnPhp\Processor\GlideEncoder;
use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Tests\TestCase;
use League\Flysystem\Config;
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

        $content = $imageProcessor->process('image.jpg', QueryParams::fromArray([]));

        static::assertSame('image/jpeg', new \finfo(\FILEINFO_MIME_TYPE)->buffer($content));
    }

    #[Test]
    public function processingTheSameImageTwiceUsesTheCurrentSource(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);
        $imageProcessor->process('image.jpg', QueryParams::fromArray([]));

        // The source changes (forced re-fetch of an updated original)
        $updated = new \Imagick();
        $updated->newImage(7, 7, new \ImagickPixel('red'), 'jpeg');
        $adapter->write('image.jpg', $updated->getImageBlob(), new Config());
        $updated->clear();

        $result = new \Imagick();
        $result->readImageBlob($imageProcessor->process('image.jpg', QueryParams::fromArray([])));

        static::assertSame(7, $result->getImageWidth(), 'A stale processed image must never be returned');
        $result->clear();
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

        $content = $imageProcessor->process('image.jpg', QueryParams::fromArray([]), outputWebp: true);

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
            $content = $imageProcessor->process('meta.jpg', QueryParams::fromArray([]), $avif, $webp);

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
        $content = $imageProcessor->process('alpha.png', QueryParams::fromArray([]));

        $result = new \Imagick();
        $result->readImageBlob($content);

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

        $content = $imageProcessor->process(static::TEST_GIF_FILENAME, QueryParams::fromArray([]));

        $imagick = new \Imagick();
        $imagick->readImageBlob($content);
        static::assertSame('GIF', $imagick->getImageFormat());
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

        $content = $imageProcessor->process(
            static::TEST_GIF_FILENAME,
            QueryParams::fromArray(['w' => 5])
        );

        $imagick = new \Imagick();
        $imagick->readImageBlob($content);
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

        $content = $imageProcessor->process(static::TEST_GIF_FILENAME, QueryParams::fromArray([]), false, true);

        $imagick = new \Imagick();
        $imagick->readImageBlob($content);
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated WebP must preserve all frames');
        static::assertSame('WEBP', $imagick->getImageFormat());
        $imagick->clear();
    }

    #[Test]
    public function canExtractDominantColor(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $color = $imageProcessor->extractDominantColor(static::getTestImageContent());

        static::assertNotNull($color);
        static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $color);
    }

    #[Test]
    public function extractDominantColorReturnsNullForAnInvalidImage(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        static::assertNull($imageProcessor->extractDominantColor('not-an-image'));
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

        $content = $imageProcessor->process(static::TEST_ANIMATED_WEBP_FILENAME, QueryParams::fromArray([]));

        $imagick = new \Imagick();
        $imagick->readImageBlob($content);
        static::assertGreaterThan(1, $imagick->getNumberImages(), 'Animated WebP must preserve all frames');
        static::assertSame('WEBP', $imagick->getImageFormat());
        $imagick->clear();
    }

    #[Test]
    public function processedImageComesWithItsDominantColor(): void
    {
        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $processed = $imageProcessor->processImage('image.jpg', QueryParams::fromArray(['w' => 50]), outputAvif: true);

        $decoded = new \Imagick();
        $decoded->readImageBlob($processed->content);
        static::assertSame('AVIF', $decoded->getImageFormat());
        static::assertSame(50, $decoded->getImageWidth());
        static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $processed->dominantColor);
    }

    #[Test]
    public function animatedImageComesWithItsDominantColor(): void
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = $this->getContainer(FilesystemAdapter::class);
        $adapter->write(static::TEST_GIF_FILENAME, static::getTestAnimatedGifContent(), new Config());

        /** @var ImageProcessor $imageProcessor */
        $imageProcessor = $this->getContainer(ImageProcessor::class);

        $processed = $imageProcessor->processImage(static::TEST_GIF_FILENAME, QueryParams::fromArray([]));

        static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $processed->dominantColor);
    }

    #[Test]
    public function encoderComputesTheColorOnTheDecodedImageAndSetsTheAvifSpeed(): void
    {
        $image = new \Imagick();
        $image->newImage(4, 4, new \ImagickPixel('#ff0000'));
        $image->setImageFormat('png');
        $intervention = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Imagick\Driver())->decodeBinary($image->getImageBlob());

        $encoder = new GlideEncoder(9);
        $encoded = $encoder->setParams(['fm' => 'avif', 'q' => 50])->run($intervention);

        static::assertSame('#ff0000', $encoder->dominantColor());
        static::assertSame('9', $intervention->core()->native()->getOption('heic:speed'));
        static::assertSame('image/avif', $encoded->mimetype());
    }
}
