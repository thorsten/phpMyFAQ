#!/usr/bin/env php
<?php

/**
 * phpMyFAQ task scheduler.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-13
 */

declare(strict_types=1);

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

require __DIR__ . '/../phpmyfaq/src/Bootstrap.php';
require __DIR__ . '/../phpmyfaq/src/autoload.php';

$command = $argv[1] ?? '';
$force = ($argv[2] ?? '') === '--force';
if ($command !== 'run' || (isset($argv[2]) && !$force)) {
    fwrite(stream: STDERR, data: "Usage: php bin/scheduler.php run [--force]\n");
    exit(1);
}

$container = new ContainerBuilder();
$loader = new PhpFileLoader($container, new FileLocator(__DIR__));
$loader->load('../phpmyfaq/src/services.php');
$container->compile();

$scheduler = $container->get('phpmyfaq.scheduler.task-scheduler');
$results = $force ? $scheduler->runAll() : $scheduler->runDue();

echo sprintf("Task scheduler finished, %d task(s) ran.\n", count($results));
foreach ($results as $name => $result) {
    echo sprintf("  %s: %s\n", $name, $result->status());
}
