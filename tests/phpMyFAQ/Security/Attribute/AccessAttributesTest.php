<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Attribute;

use InvalidArgumentException;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\AccessMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PublicAccess::class)]
#[CoversClass(Authenticated::class)]
#[CoversClass(SuperAdmin::class)]
#[CoversClass(IsGranted::class)]
#[CoversClass(IsGrantedAny::class)]
#[CoversClass(ApiToken::class)]
#[CoversClass(ApiCredential::class)]
final class AccessAttributesTest extends TestCase
{
    public function testPublicAccessNeedsNoRight(): void
    {
        $attribute = new PublicAccess();

        self::assertSame(AccessMode::Public, $attribute->mode());
        self::assertSame([], $attribute->rights());
    }

    public function testAuthenticatedNeedsNoRight(): void
    {
        $attribute = new Authenticated();

        self::assertSame(AccessMode::Authenticated, $attribute->mode());
        self::assertSame([], $attribute->rights());
    }

    public function testSuperAdminNeedsNoRight(): void
    {
        $attribute = new SuperAdmin();

        self::assertSame(AccessMode::SuperAdmin, $attribute->mode());
        self::assertSame([], $attribute->rights());
    }

    public function testIsGrantedNeedsEveryRight(): void
    {
        $attribute = new IsGranted(PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT);

        self::assertSame(AccessMode::AllOf, $attribute->mode());
        self::assertSame([PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT], $attribute->rights());
    }

    public function testIsGrantedAnyNeedsOneRight(): void
    {
        $attribute = new IsGrantedAny(PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT);

        self::assertSame(AccessMode::AnyOf, $attribute->mode());
        self::assertSame([PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT], $attribute->rights());
    }

    public function testIsGrantedWithoutRightIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new IsGranted();
    }

    public function testIsGrantedAnyWithoutRightIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new IsGrantedAny();
    }

    public function testCredentialAttributesBelongToTheCredentialFamily(): void
    {
        self::assertInstanceOf(CredentialAttribute::class, new ApiToken());
        self::assertSame(ApiKeyScope::FAQ_WRITE, new ApiCredential(ApiKeyScope::FAQ_WRITE)->scope);
    }
}
