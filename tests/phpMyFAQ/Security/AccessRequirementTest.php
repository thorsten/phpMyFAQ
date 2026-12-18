<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use InvalidArgumentException;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\ApiToken;
use phpMyFAQ\Security\Fixtures\ChildOfClassDeclaredFixtureController;
use phpMyFAQ\Security\Fixtures\ClassDeclaredFixtureController;
use phpMyFAQ\Security\Fixtures\DeclaredFixtureController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccessRequirement::class)]
#[CoversClass(InvalidAccessDeclaration::class)]
#[UsesNamespace('phpMyFAQ\Security\Attribute')]
final class AccessRequirementTest extends TestCase
{
    public function testPublicAccessIsRead(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'open');

        self::assertSame(AccessMode::Public, $requirement->mode);
        self::assertSame([], $requirement->rights);
        self::assertNull($requirement->credential);
    }

    public function testAuthenticatedIsRead(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'loginOnly');

        self::assertSame(AccessMode::Authenticated, $requirement->mode);
    }

    public function testIsGrantedIsRead(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'needsBoth');

        self::assertSame(AccessMode::AllOf, $requirement->mode);
        self::assertSame([PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT], $requirement->rights);
    }

    public function testIsGrantedAnyIsRead(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'needsOne');

        self::assertSame(AccessMode::AnyOf, $requirement->mode);
        self::assertSame([PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT], $requirement->rights);
    }

    public function testCredentialCombinesWithAccess(): void
    {
        $token = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'tokenAndRight');
        $credential = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'credentialAndRight');

        self::assertInstanceOf(ApiToken::class, $token->credential);
        self::assertSame([PermissionType::BACKUP], $token->rights);
        self::assertInstanceOf(ApiCredential::class, $credential->credential);
        self::assertSame(ApiKeyScope::FAQ_WRITE, $credential->credential->scope);
    }

    public function testClassLevelDeclarationAppliesToMethodsWithoutOne(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(ClassDeclaredFixtureController::class, 'inherits');

        self::assertSame(AccessMode::Authenticated, $requirement->mode);
    }

    public function testMethodDeclarationReplacesClassDeclaration(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(ClassDeclaredFixtureController::class, 'overrides');

        self::assertSame(AccessMode::AllOf, $requirement->mode);
        self::assertSame([PermissionType::FAQ_EDIT], $requirement->rights);
    }

    public function testClassLevelDeclarationOfParentClassIsNotInherited(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        AccessRequirement::ofControllerMethod(ChildOfClassDeclaredFixtureController::class, 'ownMethod');
    }

    public function testMissingDeclarationNamesTheControllerMethod(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        $this->expectExceptionMessage(DeclaredFixtureController::class . '::undeclared');
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'undeclared');
    }

    public function testCredentialAloneIsNotADeclaration(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'credentialWithoutAccess');
    }

    public function testTwoAccessAttributesAreAmbiguous(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        $this->expectExceptionMessage('PublicAccess');
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'twoAccessAttributes');
    }

    public function testTwoCredentialAttributesAreAmbiguous(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'twoCredentialAttributes');
    }

    public function testUnknownMethodCountsAsUndeclared(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'doesNotExist');
    }

    public function testInvalidAttributeArgumentsAreAnInvalidDeclaration(): void
    {
        try {
            AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'grantWithoutRight');
            self::fail('An #[IsGranted] without a right must be an invalid declaration.');
        } catch (InvalidAccessDeclaration $exception) {
            self::assertStringContainsString(DeclaredFixtureController::class . '::grantWithoutRight', $exception->getMessage());
            self::assertStringContainsString('needs at least one right', $exception->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
        }
    }

    public function testSuperAdminIsRead(): void
    {
        $requirement = AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'superAdminOnly');

        self::assertSame(AccessMode::SuperAdmin, $requirement->mode);
        self::assertSame([], $requirement->rights);
    }

    public function testSuperAdminTogetherWithARightIsAmbiguous(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        $this->expectExceptionMessage('SuperAdmin');
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'superAdminAndRight');
    }

    public function testSuperAdminTogetherWithPublicAccessIsAmbiguous(): void
    {
        $this->expectException(InvalidAccessDeclaration::class);
        $this->expectExceptionMessage('SuperAdmin');
        AccessRequirement::ofControllerMethod(DeclaredFixtureController::class, 'superAdminAndPublic');
    }
}
