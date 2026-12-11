<?php

/**
 * The main phpMyFAQ Setup.
 *
 * This script checks the complete environment, writes the database connection
 * parameters into the file config/database.php and the configuration into the database.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Tom Rochester <tom.rochester@gmail.com>
 * @author    Johannes Schlüter <johannes@php.net>
 * @author    Uwe Pries <uwe.pries@digartis.de>
 * @author    Matteo Scaramuccia <matteo@phpmyfaq.de>
 * @author    Florian Anderiasch <florian@phpmyfaq.de>
 * @copyright 2002-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2002-08-20
 */

use Composer\Autoload\ClassLoader;
use phpMyFAQ\Bootstrap\ConfigDirectoryResolver;
use phpMyFAQ\Controller\Frontend\SetupController;
use phpMyFAQ\Environment;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\SecurityHeadersListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

define('PMF_ROOT_DIR', dirname(__FILE__, 2));

//
// The directory where the translations reside
//
define('PMF_TRANSLATION_DIR', dirname(__DIR__) . '/translations');

const PMF_SRC_DIR = PMF_ROOT_DIR . '/src';

const IS_VALID_PHPMYFAQ = null;

if (version_compare(PHP_VERSION, '8.1.0') < 0) {
    die('Sorry, but you need PHP 8.1.0 or later!');
}

set_time_limit(0);

session_name('phpmyfaq-setup');
session_start();

require PMF_ROOT_DIR . '/src/libs/autoload.php';
require PMF_ROOT_DIR . '/src/constants.php';
require PMF_ROOT_DIR . '/content/core/config/constants.php';
require PMF_ROOT_DIR . '/content/core/config/constants_elasticsearch.php';

$loader = new ClassLoader();
$loader->addPsr4('phpMyFAQ\\', PMF_SRC_DIR . '/phpMyFAQ');
$loader->register();

//
// Define PMF_CONFIG_DIR and PMF_LEGACY_CONFIG_DIR exactly like the application bootstrap, so the
// installer sees every config directory the application would boot from. Without this, an instance
// still running from the legacy phpMyFAQ 3.x config directory looks uninstalled to the installer.
//
ConfigDirectoryResolver::resolve();

//
// Initialize environment configuration
//
Environment::init();

//
// Initialize static string wrapper
//
Strings::init();

//
// Set a translation class
//
try {
    Translation::create()
        ->setTranslationsDir(PMF_LANGUAGE_DIR)
        ->setDefaultLanguage('en')
        ->setCurrentLanguage('en')
        ->setMultiByteLanguage();
} catch (Exception $exception) {
    echo '<strong>Error:</strong> ' . $exception->getMessage();
}

$routes = new RouteCollection();

// The #[Route] attributes of the controller are not evaluated here, so the HTTP methods have to be
// restricted explicitly: the installation is a state-changing action and must not run on a GET.
// Access attributes are not evaluated on this entry point either (no AccessControlListener); the setup
// controllers guard themselves in the method body.
$routeDefinitions = [
    'public.setup.index' => ['/', SetupController::class, 'index', ['GET']],
    'public.setup.install' => ['/install', SetupController::class, 'install', ['POST']],
];

foreach ($routeDefinitions as $name => [$path, $controller, $action, $methods]) {
    $routes->add($name, new Route($path, ['_controller' => [$controller, $action]], methods: $methods));
}

$dispatcher = new EventDispatcher();

$routerListener = new RouterListener($routes);
$dispatcher->addListener(KernelEvents::REQUEST, $routerListener->onKernelRequest(...), 256);

$webExceptionListener = new WebExceptionListener();
$dispatcher->addListener(KernelEvents::EXCEPTION, $webExceptionListener->onKernelException(...), -10);

$securityHeadersListener = new SecurityHeadersListener();
$dispatcher->addListener(KernelEvents::RESPONSE, $securityHeadersListener->onKernelResponse(...), -100);

$kernel = new HttpKernel($dispatcher, new ControllerResolver(), new RequestStack(), new ArgumentResolver());

try {
    $request = Request::createFromGlobals();
    $response = $kernel->handle($request);
    $response->send();
} catch (Exception $exception) {
    echo $exception->getMessage();
}
