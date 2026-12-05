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

namespace BaBeuloula\CdnPhp\Http;

use BaBeuloula\CdnPhp\Cdn;
use Bref\Context\Context;
use Bref\Event\Http\HttpHandler;
use Bref\Event\Http\HttpRequestEvent;
use Bref\Event\Http\HttpResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lambda handler of the Bref function runtime: the PHP process, the container, the S3 client and its open connection
 * are kept between invocations (BREF_LOOP_MAX), instead of being created again for every request as with PHP-FPM.
 */
final class LambdaHandler extends HttpHandler
{
    public function __construct(
        private readonly Cdn $cdn,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Same server variables as Bref's PHP-FPM runtime (FpmHandler::eventToFastCgiRequest()).
     */
    public static function toRequest(HttpRequestEvent $event): Request
    {
        $server = [
            'REQUEST_METHOD' => $event->getMethod(),
            'REQUEST_URI' => $event->getUri(),
            'PATH_INFO' => $event->getPath(),
            'QUERY_STRING' => $event->getQueryString(),
            'SERVER_NAME' => $event->getServerName(),
            'SERVER_PORT' => $event->getServerPort(),
            'SERVER_PROTOCOL' => $event->getProtocol(),
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        if (true === $event->isHttps()) {
            $server['HTTPS'] = 'on';
        }

        foreach ($event->getHeaders() as $name => $values) {
            $value = end($values);
            if (false !== $value) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', (string) $name))] = $value;
            }
        }

        return new Request($event->getQueryParameters(), [], [], $event->getCookies(), [], $server, $event->getBody());
    }

    public function handleRequest(HttpRequestEvent $event, Context $context): HttpResponse
    {
        $request = self::toRequest($event);

        try {
            $response = $this->cdn->handleRequest($request);
        } catch (\Throwable $exception) {
            $this->logger->error(
                'An error occurred: {message}',
                ['message' => $exception->getMessage(), 'exception' => $exception],
            );

            $response = Cdn::textResponse('Internal Server Error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new HttpResponse(
            (string) $response->getContent(),
            $response->headers->allPreserveCaseWithoutCookies(),
            $response->getStatusCode(),
        );
    }
}
