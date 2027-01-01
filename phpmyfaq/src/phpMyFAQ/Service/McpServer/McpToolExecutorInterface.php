<?php

/**
 * phpMyFAQ MCP Tool Executor Interface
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
 * @since     2026-03-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Service\McpServer;

interface McpToolExecutorInterface
{
    public function getDefinition(): McpToolDefinition;

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: string, type: string, mimeType: string}
     */
    public function execute(array $arguments): array;
}
