<?php

/**
 * PDF export.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Peter Beauvain <pbeauvain@web.de>
 * @author    Olivier Plathey <olivier@fpdf.org>
 * @author    Krzysztof Kruszynski <thywolf@wolf.homelinux.net>
 * @author    Matteo Scaramuccia <matteo@phpmyfaq.de>
 * @copyright 2003-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2003-02-12
 */

use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Category;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Export\Pdf;
use phpMyFAQ\Filter;
use phpMyFAQ\Helper\AttachmentHelper;
use phpMyFAQ\Language;
use phpMyFAQ\Strings;
use phpMyFAQ\Tags;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const IS_VALID_PHPMYFAQ = null;

//
// Bootstrapping
//
require __DIR__ . '/src/Bootstrap.php';

//
// Service Containers
//
$container = new ContainerBuilder();
$loader = new PhpFileLoader($container, new FileLocator(__DIR__));
try {
    $loader->load('src/services.php');
} catch (\Exception $exception) {
    echo $exception->getMessage();
}

$faqConfig = $container->get('phpmyfaq.configuration');

// get language (default: English)
$Language = $container->get('phpmyfaq.language');
$faqLangCode = $faqConfig->get('main.languageDetection')
    ? $Language->setLanguageWithDetection($faqConfig->get('main.language'))
    : $Language->setLanguageFromConfiguration($faqConfig->get('main.language'));
$faqConfig->setLanguage($Language);

// Found an article language?
$lang = Filter::filterInput(INPUT_POST, 'artlang', FILTER_SANITIZE_SPECIAL_CHARS);
if (is_null($lang) && !Language::isASupportedLanguage($lang)) {
    $lang = Filter::filterInput(INPUT_GET, 'artlang', FILTER_SANITIZE_SPECIAL_CHARS);
    if (is_null($lang) && !Language::isASupportedLanguage($lang)) {
        $lang = $faqLangCode;
    }
}

if (isset($lang) && Language::isASupportedLanguage($lang)) {
    require_once __DIR__ . '/translations/language_' . strtolower((string) $lang) . '.php';
} else {
    $lang = 'en';
    require_once __DIR__ . '/translations/language_en.php';
}

//
// Set the translation class
//
try {
    Translation::create()
        ->setTranslationsDir(PMF_TRANSLATION_DIR)
        ->setDefaultLanguage('en')
        ->setCurrentLanguage($faqLangCode);
} catch (Exception $exception) {
    echo '<strong>Error:</strong> ' . $exception->getMessage();
}

//
// Initializing the static string wrapper
//
Strings::init($faqLangCode);

// authenticate with session information
$user = $container->get('phpmyfaq.user.current_user');

// This script is reachable directly, so it has to enforce the "Complete secured FAQ"
// mode itself, exactly as index.php and AbstractController::isSecured() do.
if ($user->isBlockedByLoginOnlyMode()) {
    $response = new Response('', Response::HTTP_UNAUTHORIZED);
    $response->send();
    exit();
}

// Get current user and group id - default: -1
[$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($user);

$request = Request::createFromGlobals();
$currentCategory = Filter::filterVar($request->query->get('cat'), FILTER_VALIDATE_INT);
$faqId = Filter::filterVar($request->query->get('id'), FILTER_VALIDATE_INT);
$getAll = Filter::filterVar($request->query->get('getAll'), FILTER_VALIDATE_BOOLEAN, false);

$faq = $container->get('phpmyfaq.faq');
$faq->setUser($currentUser);
$faq->setGroups($currentGroups);

$category = new Category($faqConfig, $currentGroups, true, $currentUser);

try {
    $pdf = new Pdf($faq, $category, $faqConfig);
} catch (Exception) {
    // handle exception
}

$response = new Response();

if (true === $getAll) {
    $category->buildCategoryTree();
}

$tags = new Tags($faqConfig);
$tags->setUser($currentUser)->setGroups($currentGroups);

$response->setExpires(new DateTime());

if (true === $getAll && $user->perm->hasPermission($user->getUserId(), PermissionType::EXPORT)) {
    $filename = 'FAQs.pdf';
    $pdfFile = $pdf->generate(0, true, $lang);
} else {
    if (is_null($currentCategory) || is_null($faqId)) {
        $response->isRedirect($faqConfig->getDefaultUrl());
        $response->send();
        exit();
    }

    $faq->getFaq($faqId);

    // Never export a record the requester may not see: getFaq() also returns non-permitted,
    // inactive, not yet published and expired FAQs, with their metadata left intact.
    if (!$faq->isFaqRecordVisible()) {
        $response->setStatusCode(Response::HTTP_NOT_FOUND);
        $response->send();
        exit();
    }

    $faq->faqRecord['category_id'] = $currentCategory;

    if ($faqConfig->get('records.disableAttachments') && 'yes' === $faq->faqRecord['active']) {
        try {
            $attachmentHelper = new AttachmentHelper();
            $attList = AttachmentFactory::fetchByRecordId($faqConfig, $faqId);
            $faq->faqRecord['attachmentList'] = $attachmentHelper->getAttachmentList($attList);
        } catch (AttachmentException) {
            // handle exception
        }
    }

    $filename = 'FAQ-' . $faqId . '-' . $lang . '.pdf';
    $pdfFile = $pdf->generateFile($faq->faqRecord, $filename);
}

$response->headers->set('Content-Type', 'application/pdf');
$response->setContent($pdfFile);
$response->send();
