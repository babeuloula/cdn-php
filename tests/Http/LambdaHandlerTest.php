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

namespace BaBeuloula\CdnPhp\Tests\Http;

use BaBeuloula\CdnPhp\Cache\Cache;
use BaBeuloula\CdnPhp\Cdn;
use BaBeuloula\CdnPhp\Http\HttpFetcher;
use BaBeuloula\CdnPhp\Http\LambdaHandler;
use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Processor\StaticAssetProcessor;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Tests\TestCase;
use Bref\Context\Context;
use Bref\Event\Http\HttpRequestEvent;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class LambdaHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        putenv('BREF_BINARY_RESPONSES=1');
    }

    protected function tearDown(): void
    {
        putenv('BREF_BINARY_RESPONSES');

        parent::tearDown();
    }

    /**
     * API Gateway REST (payload 1.0) event, as Lambda receives it.
     *
     * @param array<string, list<string>> $headers
     *
     * @return array<string, mixed>
     */
    private static function event(string $path, string $query = '', array $headers = []): array
    {
        parse_str($query, $parameters);
        $multiValueParameters = array_map(static fn (mixed $value): array => [(string) $value], $parameters);

        return [
            'resource' => '/{proxy+}',
            'path' => $path,
            'httpMethod' => 'GET',
            'headers' => array_map(static fn (array $values): string => end($values), $headers + ['host' => ['cdn.example.com'], 'x-forwarded-proto' => ['https'], 'x-forwarded-port' => ['443']]),
            'multiValueHeaders' => $headers + ['host' => ['cdn.example.com'], 'x-forwarded-proto' => ['https'], 'x-forwarded-port' => ['443']],
            'queryStringParameters' => [] === $parameters ? null : array_map('strval', $parameters),
            'multiValueQueryStringParameters' => [] === $multiValueParameters ? null : $multiValueParameters,
            'requestContext' => ['httpMethod' => 'GET', 'path' => '/prod' . $path, 'protocol' => 'HTTP/1.1', 'requestId' => 'test'],
            'body' => null,
            'isBase64Encoded' => false,
        ];
    }

    #[Test]
    public function answersAnApiGatewayRequestAndKeepsWorkingForTheNextOne(): void
    {
        $handler = $this->handler();

        foreach (['image/webp', 'image/avif,image/webp'] as $accept) {
            $result = $handler->handle(self::event('/' . static::TEST_BASE_URI, 'w=50', ['accept' => [$accept]]), Context::fake());

            static::assertSame(200, $result['statusCode']);
            static::assertTrue($result['isBase64Encoded']);
            $image = new \Imagick();
            $image->readImageBlob((string) base64_decode((string) $result['body'], true));
            static::assertSame(50, $image->getImageWidth());
            static::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $result['multiValueHeaders']['X-Dominant-Color'][0]);
        }

        static::assertSame(['image/avif'], $result['multiValueHeaders']['Content-Type']);
    }

    #[Test]
    public function answersTheWarmerWithoutHandlingARequest(): void
    {
        static::assertSame(['Lambda is warm'], $this->handler()->handle(['warmer' => true], Context::fake()));
    }

    #[Test]
    public function answersAnErrorWhenTheCdnFails(): void
    {
        $adapter = static::createStub(FilesystemAdapter::class);
        $adapter->method('fileExists')->willThrowException(new \RuntimeException('Storage down'));

        $cdn = new Cdn(
            $this->getContainer('allowed_domains'),
            $this->getContainer('domains_aliases'),
            new Storage(new Filesystem($adapter), static::createStub(HttpFetcher::class), new NullLogger()),
            $this->getContainer(ImageProcessor::class),
            $this->getContainer(StaticAssetProcessor::class),
            $this->getContainer(Cache::class),
            new NullLogger(),
        );

        $result = new LambdaHandler($cdn, new NullLogger())->handle(self::event('/' . static::TEST_BASE_URI), Context::fake());

        static::assertSame(500, $result['statusCode']);
        static::assertSame('Internal Server Error', base64_decode((string) $result['body'], true));
    }

    #[Test]
    public function buildsTheSameRequestAsThePhpFpmRuntime(): void
    {
        $request = LambdaHandler::toRequest(new HttpRequestEvent(self::event('/https://example.com/a%20b.jpg', 'w=10&fm=webp', ['accept' => ['image/webp'], 'x-cdn-force-token' => ['t']])));

        static::assertSame('/https://example.com/a%20b.jpg?w=10&fm=webp', $request->getRequestUri());
        static::assertSame('GET', $request->getMethod());
        static::assertSame('10', $request->query->get('w'));
        static::assertSame('image/webp', $request->headers->get('Accept'));
        static::assertSame('t', $request->headers->get('X-Cdn-Force-Token'));
        static::assertTrue($request->isSecure());
    }

    private function handler(): LambdaHandler
    {
        /** @var Cdn $cdn */
        $cdn = $this->getContainer(Cdn::class);
        /** @var LoggerInterface $logger */
        $logger = $this->getContainer(LoggerInterface::class);

        return new LambdaHandler($cdn, $logger);
    }
}
