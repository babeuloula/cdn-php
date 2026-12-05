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

use BaBeuloula\CdnPhp\Cache\Cache;
use BaBeuloula\CdnPhp\Decoder\UriDecoder;
use BaBeuloula\CdnPhp\Exception\CdnException;
use BaBeuloula\CdnPhp\Exception\EmptyUriException;
use BaBeuloula\CdnPhp\Exception\InvalidUriException;
use BaBeuloula\CdnPhp\Exception\NotAllowedDomainException;
use BaBeuloula\CdnPhp\Exception\NotSupportedExtensionException;
use BaBeuloula\CdnPhp\Format\OutputFormatResolver;
use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Processor\PathProcessor;
use BaBeuloula\CdnPhp\Processor\StaticAssetProcessor;
use BaBeuloula\CdnPhp\Security\UrlSigner;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Storage\StoredFile;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Cdn
{
    /** Re-fetches the source and regenerates the variant when it carries FORCE_TOKEN */
    public const string FORCE_TOKEN_HEADER = 'X-Cdn-Force-Token';
    /** @var string[] */
    private const array IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'heic'];

    /** @var string[] */
    private const array STATIC_EXTENSIONS = [
        'css', 'js', 'woff', 'woff2', 'ttf', 'eot', 'otf', 'svg', 'ico',
        'xml', 'json', 'webmanifest', 'txt', 'map', 'wasm',
    ];

    private readonly OutputFormatResolver $formatResolver;

    /**
     * @param string[] $allowedDomains
     * @param string[] $domainsAliases
     */
    public function __construct(
        private readonly array $allowedDomains,
        private readonly array $domainsAliases,
        private readonly Storage $storage,
        private readonly ImageProcessor $imageProcessor,
        private readonly StaticAssetProcessor $staticAssetProcessor,
        private readonly Cache $cache,
        private readonly LoggerInterface $logger,
        private readonly string $forceToken = '',
        private readonly ?UrlSigner $urlSigner = null,
        private readonly string $appVersion = '',
        bool $avifEnabled = true,
        bool $webpEnabled = true,
    ) {
        $this->formatResolver = new OutputFormatResolver($avifEnabled, $webpEnabled);
    }

    /**
     * Plain text, so that a browser never renders an error message as HTML on the CDN domain.
     */
    public static function textResponse(string $content, int $status): Response
    {
        return new Response(
            $content,
            $status,
            [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private static function isValidSourceUri(string $uri): bool
    {
        if (false === filter_var($uri, \FILTER_VALIDATE_URL)) {
            return false;
        }

        // Sources are fetched over HTTPS on the default port only
        if (false === \in_array(parse_url($uri, \PHP_URL_PORT), [null, 443], true)) {
            return false;
        }

        // `.` and `..` segments (even encoded) would let `_alias_/../` leave the alias path on the source server
        $segments = explode('/', rawurldecode((string) parse_url($uri, \PHP_URL_PATH)));

        return [] === array_intersect($segments, ['.', '..']);
    }

    public function handleRequest(Request $request): Response
    {
        if (false === $request->isMethod(Request::METHOD_GET)) {
            return self::textResponse('Only GET request is supported.', Response::HTTP_METHOD_NOT_ALLOWED);
        }

        $decoder = new UriDecoder($request->getRequestUri(), $this->domainsAliases);

        try {
            $this->validate($decoder);
        } catch (EmptyUriException) {
            return self::textResponse($this->getWelcomeMessage(), Response::HTTP_OK);
        } catch (CdnException $e) {
            return $this->errorResponse($e);
        }

        $signatureError = $this->validateSignature($request, $decoder);
        if (null !== $signatureError) {
            return $signatureError;
        }

        $extension = mb_strtolower(pathinfo($decoder->getImageUrl(), \PATHINFO_EXTENSION));
        $isImage = \in_array($extension, self::IMAGE_EXTENSIONS, true);

        $pathProcessor = new PathProcessor($decoder, $isImage);

        $format = $decoder->getParams()->format;
        [$supportAvif, $supportWebp] = $this->formatResolver->resolve($request, $extension, $isImage, $format);

        $cachedPath = $pathProcessor->getPath($supportAvif, $supportWebp);
        $force = $this->resolveForce($request);

        // One storage request for a cached file: its content, size, date and color come together
        $file = (true === $force) ? null : $this->storage->find($cachedPath);

        if (null === $file) {
            if (true === $force) {
                $this->logger->info('Force re-fetch: {url}', ['url' => $decoder->getImageUrl()]);
            }

            // The processed file is answered from memory: no need to read back what was just stored
            $file = $this->fetchAndCache(
                $decoder,
                $extension,
                $isImage,
                $supportAvif,
                $supportWebp,
                $cachedPath,
                $force,
            );
            if ($file instanceof Response) {
                return $file;
            }
        }

        $this->logger->debug('Serve: {cachedPath}', ['cachedPath' => $cachedPath]);

        return $this->cache->createResponse(
            $cachedPath,
            $file,
            $supportAvif,
            $supportWebp,
            $request,
            varyAccept: $this->formatResolver->variesOnAccept($extension, $isImage, $format),
        );
    }

    private function validateSignature(Request $request, UriDecoder $decoder): ?Response
    {
        if (null === $this->urlSigner) {
            return null;
        }

        try {
            $this->urlSigner->verify(
                $decoder->getImageUrl(),
                $request->query->all(),
                $request->query->getInt('expires'),
                (string) $request->query->get('sig', ''),
            );
        } catch (CdnException $e) {
            return $this->errorResponse($e);
        }

        return null;
    }

    private function fetchAndCache(
        UriDecoder $decoder,
        string $extension,
        bool $isImage,
        bool $supportAvif,
        bool $supportWebp,
        string $cachedPath,
        bool $force,
    ): StoredFile|Response {
        try {
            $originalPath = $this->storage->fetchFile(
                $decoder->getImageUrl(),
                $decoder->getDomain(),
                $force,
                $decoder->getParams()->version,
            );
        } catch (CdnException $e) {
            return $this->errorResponse($e);
        }

        if (true === $isImage) {
            return $this->cacheImage($originalPath, $decoder, $supportAvif, $supportWebp, $cachedPath);
        }

        return $this->cacheStaticAsset($originalPath, $extension, $cachedPath);
    }

    private function cacheImage(
        string $originalPath,
        UriDecoder $decoder,
        bool $supportAvif,
        bool $supportWebp,
        string $cachedPath,
    ): StoredFile|Response {
        try {
            $processedImage = $this->imageProcessor->process(
                $originalPath,
                $decoder->getParams(),
                $supportAvif,
                $supportWebp,
            );
            $dominantColor = $this->imageProcessor->extractDominantColor($processedImage);
            $this->storage->save($cachedPath, $processedImage, $dominantColor);

            return new StoredFile($processedImage, time(), $dominantColor);
        } catch (CdnException $e) {
            return $this->errorResponse($e);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Image processing failed: {message}',
                ['message' => $e->getMessage(), 'exception' => $e],
            );

            return self::textResponse('Image processing failed.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function cacheStaticAsset(string $originalPath, string $extension, string $cachedPath): StoredFile|Response
    {
        try {
            $processedContent = $this->staticAssetProcessor->process($originalPath, $extension);
            $this->storage->save($cachedPath, $processedContent);

            return new StoredFile($processedContent, time());
        } catch (\Throwable $e) {
            $this->logger->error(
                'Static asset processing failed: {message}',
                ['message' => $e->getMessage(), 'exception' => $e],
            );

            return self::textResponse('Static asset processing failed.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function errorResponse(CdnException $exception): Response
    {
        $this->logger->notice('Request rejected: {message}', ['message' => $exception->getMessage()]);

        return self::textResponse($exception->getPublicMessage(), $exception->getCode());
    }

    private function resolveForce(Request $request): bool
    {
        // Without a token, force would let anyone re-download and re-process images on every request
        if ('' === $this->forceToken) {
            return false;
        }

        // Header: the token never ends up in access logs, caches or browser history
        $headerToken = $request->headers->get(self::FORCE_TOKEN_HEADER);
        if (null !== $headerToken) {
            return hash_equals($this->forceToken, $headerToken);
        }

        if (false === $request->query->getBoolean('force')) {
            return false;
        }

        $this->logger->notice('force=1&token=… in the query string is deprecated, send the {header} header instead.', ['header' => self::FORCE_TOKEN_HEADER]);

        return hash_equals($this->forceToken, (string) $request->query->get('token', ''));
    }

    /**
     * @throws EmptyUriException
     * @throws CdnException
     */
    private function validate(UriDecoder $decoder): void
    {
        if ('https://' === $decoder->getUri()) {
            throw new EmptyUriException();
        }

        if (false === self::isValidSourceUri($decoder->getUri())) {
            throw new InvalidUriException($decoder->getUri());
        }

        if (false === \in_array($decoder->getDomain(), $this->allowedDomains, true)) {
            throw new NotAllowedDomainException($decoder->getDomain());
        }

        $extension = mb_strtolower(pathinfo($decoder->getImageUrl(), \PATHINFO_EXTENSION));
        $allExtensions = [...self::IMAGE_EXTENSIONS, ...self::STATIC_EXTENSIONS];
        if (false === \in_array($extension, $allExtensions, true)) {
            throw new NotSupportedExtensionException($extension);
        }

        if (true === \in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            $this->validateWatermark($decoder->getParams()->watermarkUrl);
        }
    }

    /**
     * @throws NotAllowedDomainException
     */
    private function validateWatermark(?string $watermarkUrl): void
    {
        if (null === $watermarkUrl) {
            return;
        }

        $watermarkDomain = parse_url('https://' . $watermarkUrl, \PHP_URL_HOST);
        if (false === \is_string($watermarkDomain) || false === \in_array($watermarkDomain, $this->allowedDomains, true)) {
            throw new NotAllowedDomainException($watermarkUrl);
        }
    }

    private function getWelcomeMessage(): string
    {
        $welcome = 'Welcome to your CDN PHP (https://github.com/babeuloula/cdn-php)';
        if ('' !== $this->appVersion) {
            $welcome .= " (v{$this->appVersion})";
        }

        return $welcome;
    }
}
