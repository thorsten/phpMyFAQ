<?php

/**
 * The Sticky FAQs Administration Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-12-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

final class StickyFaqsController extends AbstractAdministrationController
{
    public function __construct(
        private readonly Faq $faq,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     * @throws LoaderError
     * @throws \Exception
     */
    #[Route(path: '/sticky-faqs', name: 'admin.content.sticky-faqs', methods: ['GET'])]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    public function index(Request $request): Response
    {
        $customOrdering = $this->configuration->get(item: 'records.orderStickyFaqsCustom');

        return $this->render('@admin/content/sticky-faqs.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'stickyFAQsHeader' => Translation::get(key: 'stickyRecordsHeader'),
            'stickyData' => $this->faq->getStickyFaqsData(),
            'sortableDisabled' => $customOrdering === false ? 'sortable-disabled' : '',
            'orderingStickyFaqsActivated' => $this->configuration->get(item: 'records.orderStickyFaqsCustom'),
            'alertMessageStickyFaqsDeactivated' => Translation::get(key: 'msgOrderStickyFaqsCustomDeactivated'),
            'alertMessageNoStickyRecords' => Translation::get(key: 'msgNoStickyFaqs'),
            'msgRemoveSticky' => Translation::get(key: 'msgTooltipUnstick'),
            'msgConfirmUnstick' => Translation::get(key: 'msgConfirmUnstick'),
            'msgSuccessUnstick' => Translation::get(key: 'msgStickyRemoved'),
            'msgConfirmAction' => Translation::get(key: 'msgConfirmAction'),
            'msgCancel' => Translation::get(key: 'ad_gen_cancel'),
            'msgConfirm' => Translation::get(key: 'ad_gen_save'),
            'csrfToken' => Token::getInstance($this->session)->getTokenString('order-stickyfaqs'),
            'csrfTokenApi' => Token::getInstance($this->session)->getTokenString('pmf-csrf-token'),
        ]);
    }
}
