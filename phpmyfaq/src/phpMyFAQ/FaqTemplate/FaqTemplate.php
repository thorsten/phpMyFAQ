<?php

/**
 * A reusable skeleton for the answer of a FAQ.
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\FaqTemplate;

use InvalidArgumentException;
use phpMyFAQ\Strings;

final readonly class FaqTemplate
{
    /** The name column holds 255 characters. */
    public const int NAME_MAX_LENGTH = 255;

    /** The id of a template that is not stored yet. */
    private const int UNSAVED = 0;

    public string $name;

    /**
     * @param string $content HTML or Markdown, as the answer editor of the installation expects it
     */
    public function __construct(
        public int $id,
        string $name,
        public string $content,
    ) {
        $this->name = trim($name);

        if ($id < self::UNSAVED) {
            throw new InvalidArgumentException('The id of a FAQ template cannot be negative.');
        }

        if ($this->name === '' || Strings::strlen($this->name) > self::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The name of a FAQ template needs 1 to %d characters.',
                self::NAME_MAX_LENGTH,
            ));
        }

        if (trim($content) === '') {
            throw new InvalidArgumentException('A FAQ template needs content.');
        }
    }

    public static function unsaved(string $name, string $content): self
    {
        return new self(self::UNSAVED, $name, $content);
    }
}
