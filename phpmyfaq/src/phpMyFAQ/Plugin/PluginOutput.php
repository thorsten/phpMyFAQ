<?php

/**
 * Runs plugin code with its output discarded.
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

namespace phpMyFAQ\Plugin;

use Psr\Log\LoggerInterface;

/**
 * Plugin code that echoes at file scope, in a constructor, in register() or in a hook must not
 * write into the response. The output is buffered and discarded, and the output buffer nesting
 * level of the caller is restored even if the plugin closed or opened buffers.
 */
final class PluginOutput
{
    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    public static function discard(string $plugin, LoggerInterface $logger, callable $call): mixed
    {
        $level = ob_get_level();
        ob_start();

        try {
            return $call();
        } finally {
            $bytes = 0;
            while (ob_get_level() > $level) {
                $bytes += strlen((string) ob_get_contents());
                ob_end_clean();
            }

            while (ob_get_level() < $level) {
                ob_start();
            }

            if ($bytes > 0) {
                $logger->warning('Plugin output was discarded.', ['plugin' => $plugin, 'bytes' => $bytes]);
            }
        }
    }
}
