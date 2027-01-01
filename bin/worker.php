#!/usr/bin/env php
<?php

/**
 * phpMyFAQ background worker.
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
 * @since     2026-02-11
 */

declare(strict_types=1);

use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\WorkerArguments;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

require __DIR__ . '/../phpmyfaq/src/Bootstrap.php';
require __DIR__ . '/../phpmyfaq/src/autoload.php';

// Usage: php bin/worker.php [--queues=a,b] [--max-jobs=N] [--time-limit=SECONDS]
// Without options every due job in every queue is processed. The 4.2 form
// "php bin/worker.php [maxJobs] [queue]" is still accepted.
try {
    $budget = WorkerArguments::toBudget(array_slice($argv, 1));
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

$container = new ContainerBuilder();
$loader = new PhpFileLoader($container, new FileLocator(__DIR__));
$loader->load('../phpmyfaq/src/services.php');
$container->compile();

$runner = $container->get('phpmyfaq.queue.runner');
$result = $runner->run(RunnerType::Worker, $budget);

echo sprintf("Processed %d job(s).\n", $result->jobs);
