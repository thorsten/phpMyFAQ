<?php

/**
 * Entry point deciding whether a user may carry out an action on objects.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use LogicException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\AccessOutcome;
use phpMyFAQ\Security\AccessVerdict;
use phpMyFAQ\User\CurrentUser;

/**
 * Decides whether a user may carry out an action on all the given subjects. Neither throws for
 * a denial nor writes anything; AbstractController::denyUnlessGranted() carries the verdict out.
 *
 * One instance lives for one request: it remembers the scope of each right it looked up,
 * because list pages ask once per row.
 */
final class ObjectAccessDecision
{
    /** @var list<ObjectVoter> */
    private readonly array $voters;

    /** @var array<string, RightHolder|null> null: the user does not hold the right */
    private array $holders = [];

    public function __construct(ObjectVoter ...$voters)
    {
        $this->voters = array_values($voters);
    }

    public static function withResolver(ObjectPlacementResolver $resolver): self
    {
        return new self(new FaqVoter($resolver), new CategoryVoter(), new AttachmentVoter($resolver));
    }

    public function decide(CurrentUser $user, ObjectAction $action, object ...$subjects): AccessVerdict
    {
        if ($subjects === []) {
            throw new LogicException('An object access decision needs at least one subject.');
        }

        // Resolved before anything else, so a wrong pairing fails for every caller, guests included.
        $voters = array_map(fn(object $subject): ObjectVoter => $this->voterFor($action, $subject), $subjects);

        if (!$user->isLoggedIn()) {
            return AccessVerdict::unauthenticated('User is not authenticated.');
        }

        $right = $action->permission();
        $holder = $this->holderOf($user, $right);
        if (!$holder instanceof RightHolder) {
            return AccessVerdict::forbidden(sprintf('User has no "%s" permission.', $right->name));
        }

        foreach ($subjects as $index => $subject) {
            $verdict = $voters[$index]->decide($holder, $action, $subject);
            if ($verdict->outcome !== AccessOutcome::Granted) {
                return $verdict;
            }
        }

        return AccessVerdict::granted();
    }

    private function voterFor(ObjectAction $action, object $subject): ObjectVoter
    {
        $voter = array_find($this->voters, static fn(ObjectVoter $voter): bool => $voter->supports($action, $subject));

        if (!$voter instanceof ObjectVoter) {
            throw new LogicException(sprintf(
                'No object voter supports %s::%s on %s.',
                $action::class,
                $action instanceof \UnitEnum ? $action->name : '?',
                $subject::class,
            ));
        }

        return $voter;
    }

    private function holderOf(CurrentUser $user, PermissionType $right): ?RightHolder
    {
        $userId = $user->getUserId();
        $key = $userId . ':' . $right->name;

        if (!array_key_exists($key, $this->holders)) {
            $this->holders[$key] = $user->perm->hasPermission($userId, $right->value)
                ? new RightHolder($right, $user->perm->getScopeForRight($userId, $right->value), $user->isSuperAdmin())
                : null;
        }

        return $this->holders[$key];
    }
}
