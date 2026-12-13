<?php

/**
 * The result of comparing a plugin's files with its manifest.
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

final readonly class IntegrityResult
{
    /**
     * @param list<string> $violations
     */
    private function __construct(
        private array $violations,
    ) {
    }

    public static function intact(): self
    {
        return new self([]);
    }

    public static function violated(string ...$violations): self
    {
        return new self(array_values($violations));
    }

    public function passed(): bool
    {
        return $this->violations === [];
    }

    /**
     * @return list<string>
     */
    public function violations(): array
    {
        return $this->violations;
    }
}
