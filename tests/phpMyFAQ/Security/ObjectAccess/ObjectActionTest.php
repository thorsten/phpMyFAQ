<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FaqAction::class)]
#[CoversClass(CategoryAction::class)]
#[CoversClass(AttachmentAction::class)]
final class ObjectActionTest extends TestCase
{
    #[DataProvider('actionProvider')]
    public function testEveryActionNamesTheRightItNeeds(ObjectAction $action, PermissionType $expected): void
    {
        self::assertSame($expected, $action->permission());
    }

    /**
     * @return iterable<string, array{ObjectAction, PermissionType}>
     */
    public static function actionProvider(): iterable
    {
        yield 'faq create' => [FaqAction::Create, PermissionType::FAQ_ADD];
        yield 'faq edit' => [FaqAction::Edit, PermissionType::FAQ_EDIT];
        yield 'faq translate' => [FaqAction::Translate, PermissionType::FAQ_TRANSLATE];
        yield 'faq delete' => [FaqAction::Delete, PermissionType::FAQ_DELETE];
        yield 'faq publish' => [FaqAction::Publish, PermissionType::FAQ_PUBLISH];
        yield 'category create' => [CategoryAction::Create, PermissionType::CATEGORY_ADD];
        yield 'category edit' => [CategoryAction::Edit, PermissionType::CATEGORY_EDIT];
        yield 'category delete' => [CategoryAction::Delete, PermissionType::CATEGORY_DELETE];
        yield 'attachment add' => [AttachmentAction::Add, PermissionType::ATTACHMENT_ADD];
        yield 'attachment delete' => [AttachmentAction::Delete, PermissionType::ATTACHMENT_DELETE];
    }

    public function testTheProviderListsEveryCase(): void
    {
        $cases = count(FaqAction::cases()) + count(CategoryAction::cases()) + count(AttachmentAction::cases());

        self::assertCount($cases, iterator_to_array(self::actionProvider()));
    }
}
