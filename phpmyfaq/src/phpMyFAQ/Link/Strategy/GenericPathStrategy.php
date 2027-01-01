<?php

/**
 * Building FAQ URL segments for phpMyFAQ Link rewriting.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-11-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Link\Strategy;

use phpMyFAQ\Link;

/**
 * Einfache Strategy, die nur einen statischen Pfad zurückgibt.
 */
final readonly class GenericPathStrategy implements StrategyInterface
{
    public function __construct(
        private string $path,
    ) {
    }

    /**
     * @param array<string,string> $params
     */
    public function build(array $params, Link $link): string
    {
        return $this->path; // Pfad enthält ggf. .html oder Unterordner
    }
}
