<?php

/**
 * Decides whether a request may use the widget endpoints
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

use InvalidArgumentException;

final readonly class WidgetOriginPolicy
{
    public function __construct(
        private bool $enabled,
        private AllowedOrigins $allowedOrigins,
        private WidgetOrigin $instanceOrigin,
    ) {
    }

    /**
     * Browsers send "Origin" truthfully, other clients send what they like: this decides which
     * pages can embed the widget, it does not keep the (public) content secret.
     */
    public function decide(?string $originHeader, ?string $secFetchSite): OriginDecision
    {
        if (!$this->enabled) {
            return OriginDecision::notFound();
        }

        if ($originHeader === null || trim($originHeader) === '') {
            return $secFetchSite === 'same-origin' ? OriginDecision::allowedSameOrigin() : OriginDecision::refused();
        }

        try {
            $origin = WidgetOrigin::fromString($originHeader);
        } catch (InvalidArgumentException) {
            return OriginDecision::refused();
        }

        if ($origin->equals($this->instanceOrigin) || $this->allowedOrigins->contains($origin)) {
            return OriginDecision::allowedFor($origin);
        }

        return OriginDecision::refused();
    }
}
