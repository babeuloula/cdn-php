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

// Handler of the Bref function runtime (serverless.yml): loaded once per Lambda process, then reused for every
// invocation (up to BREF_LOOP_MAX). public/index.php remains the entry point for PHP-FPM and local development.

use BaBeuloula\CdnPhp\Cdn;
use BaBeuloula\CdnPhp\Container;
use BaBeuloula\CdnPhp\Http\LambdaHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Dotenv\Dotenv;

require_once __DIR__ . '/vendor/autoload.php';

new Dotenv()->loadEnv(__DIR__ . '/.env');

$container = new Container();
$container->boot();

/** @var Cdn $cdn */
$cdn = $container->get(Cdn::class);
/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);

return new LambdaHandler($cdn, $logger);
