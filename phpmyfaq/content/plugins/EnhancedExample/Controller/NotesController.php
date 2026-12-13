<?php

/**
 * Admin page of the Enhanced Example plugin: lists the stored notes.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\EnhancedExample\Controller;

use phpMyFAQ\Controller\Administration\AbstractAdministrationController;
use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The plugin registers this controller as a service under its name, so phpMyFAQ can pass the
 * repository. The page only reads: a form that writes would post to a POST route and verify a
 * CSRF token with Token::getInstance($session)->verifyToken().
 */
final class NotesController extends AbstractAdministrationController
{
    private const int NOTES_SHOWN = 50;

    public function __construct(
        private readonly NoteRepository $noteRepository,
    ) {
        parent::__construct();
    }

    #[Route(path: '/plugins/enhanced-example/notes', name: 'plugin.enhanced-example.notes', methods: ['GET'])]
    #[IsGranted(new PluginPermission('enhanced-example', 'manage_notes'))]
    public function index(Request $request): Response
    {
        return $this->render('@plugin_enhanced-example/notes.twig', [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'notes' => $this->noteRepository->latest(self::NOTES_SHOWN),
            'total' => $this->noteRepository->count(),
        ]);
    }
}
