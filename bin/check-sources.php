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

// Validates a SOURCES value and prints what it allows.
// Usage: php bin/check-sources.php 'ex=example.com/secret, assets.example.org'

use BaBeuloula\CdnPhp\Source\SourceRegistry;

require \dirname(__DIR__) . '/vendor/autoload.php';

$sources = $argv[1] ?? (string) getenv('SOURCES');

try {
    $registry = SourceRegistry::fromString($sources);
} catch (InvalidArgumentException $exception) {
    fwrite(\STDERR, "Invalid SOURCES: {$exception->getMessage()}\n");
    exit(1);
}

echo "Allowed domains:\n";
foreach ($registry->allowedDomains() as $domain) {
    echo "  - {$domain}\n";
}

echo "Aliases:\n";
foreach ($registry->aliases() as $alias => $target) {
    echo "  - /_{$alias}_/… → https://{$target}/…\n";
}
if ([] === $registry->aliases()) {
    echo "  (none)\n";
}
