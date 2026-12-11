<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\Fixtures\DeclaredFixtureController;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccessDecision::class)]
#[CoversClass(AccessVerdict::class)]
#[UsesClass(AccessRequirement::class)]
#[UsesNamespace('phpMyFAQ\Security\Attribute')]
final class AccessDecisionTest extends TestCase
{
    /**
     * @param list<PermissionType> $held
     */
    #[DataProvider('decisionProvider')]
    public function testDecision(
        string $method,
        bool $loggedIn,
        array $held,
        AccessOutcome $expectedOutcome,
        string $expectedReason,
    ): void {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, $method);

        $verdict = new AccessDecision()->decide($requirement, $this->user($loggedIn, ...$held));

        self::assertSame($expectedOutcome, $verdict->outcome);
        self::assertSame($expectedReason, $verdict->reason);
    }

    /**
     * @return iterable<string, array{string, bool, list<PermissionType>, AccessOutcome, string}>
     */
    public static function decisionProvider(): iterable
    {
        $add = PermissionType::FAQ_ADD;
        $edit = PermissionType::FAQ_EDIT;
        $guest = 'User is not authenticated.';

        yield 'public, guest' => ['open', false, [], AccessOutcome::Granted, ''];
        yield 'public, user' => ['open', true, [], AccessOutcome::Granted, ''];

        yield 'login only, guest' => ['loginOnly', false, [], AccessOutcome::Unauthenticated, $guest];
        yield 'login only, user without rights' => ['loginOnly', true, [], AccessOutcome::Granted, ''];

        yield 'all of, guest' => ['needsBoth', false, [], AccessOutcome::Unauthenticated, $guest];
        yield 'all of, no right' => [
            'needsBoth', true, [], AccessOutcome::Forbidden, 'User has no "FAQ_ADD" permission.',
        ];
        yield 'all of, first right only' => [
            'needsBoth', true, [$add], AccessOutcome::Forbidden, 'User has no "FAQ_EDIT" permission.',
        ];
        yield 'all of, both rights' => ['needsBoth', true, [$add, $edit], AccessOutcome::Granted, ''];

        yield 'any of, guest' => ['needsOne', false, [], AccessOutcome::Unauthenticated, $guest];
        yield 'any of, no right' => [
            'needsOne',
            true,
            [],
            AccessOutcome::Forbidden,
            'User has none of the required permissions: FAQ_ADD, FAQ_EDIT.',
        ];
        yield 'any of, second right only' => ['needsOne', true, [$edit], AccessOutcome::Granted, ''];
    }

    public function testGuestIsNeverAskedForRights(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->expects($this->never())->method('hasPermission');
        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('isLoggedIn')->willReturn(false);

        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'needsBoth');

        self::assertSame(AccessOutcome::Unauthenticated, new AccessDecision()->decide($requirement, $user)->outcome);
    }

    private function user(bool $loggedIn, PermissionType ...$held): CurrentUser
    {
        $heldValues = array_map(static fn(PermissionType $right): string => $right->value, $held);

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(
                static fn(int $userId, mixed $right): bool => $userId === 42 && in_array($right, $heldValues, true),
            );

        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('isLoggedIn')->willReturn($loggedIn);
        $user->method('getUserId')->willReturn(42);

        return $user;
    }
}
