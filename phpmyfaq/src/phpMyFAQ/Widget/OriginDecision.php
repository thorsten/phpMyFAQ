<?php

/**
 * The outcome of the origin policy for one widget request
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

final readonly class OriginDecision
{
    private function __construct(
        public OriginVerdict $verdict,
        public ?string $corsOrigin,
    ) {
    }

    public static function notFound(): self
    {
        return new self(OriginVerdict::NotFound, null);
    }

    public static function refused(): self
    {
        return new self(OriginVerdict::Refused, null);
    }

    public static function allowedFor(WidgetOrigin $origin): self
    {
        return new self(OriginVerdict::Allowed, $origin->toString());
    }

    public static function allowedSameOrigin(): self
    {
        return new self(OriginVerdict::Allowed, null);
    }
}
