<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use InvalidArgumentException;
use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use phpMyFAQ\Security\Fixtures\ObjectCheckFixtureController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(ObjectCheckDeclaration::class)]
#[CoversClass(ObjectAccessLog::class)]
#[CoversClass(ChecksObject::class)]
#[CoversClass(MayCheckObject::class)]
#[UsesNamespace('phpMyFAQ\Security')]
final class ObjectCheckDeclarationTest extends TestCase
{
    public function testReadsBothAttributes(): void
    {
        $declaration = ObjectCheckDeclaration::ofControllerMethod(ObjectCheckFixtureController::class, 'update');

        self::assertSame(ObjectCheckFixtureController::class . '::update', $declaration->controllerMethod);
        self::assertSame([FaqAction::Edit], $declaration->required);
        self::assertSame([FaqAction::Publish], $declaration->optional);
        self::assertTrue($declaration->isDeclared());
    }

    public function testAMethodWithoutAttributeDeclaresNothing(): void
    {
        $declaration = ObjectCheckDeclaration::ofControllerMethod(ObjectCheckFixtureController::class, 'undeclared');

        self::assertFalse($declaration->isDeclared());
        self::assertNull($declaration->violationOf(new ObjectAccessLog()));
    }

    public function testARequiredActionThatWasAskedIsFine(): void
    {
        $log = new ObjectAccessLog();
        $log->record(FaqAction::Edit);
        $log->record(FaqAction::Edit);

        self::assertTrue($log->hasAsked(FaqAction::Edit));
        self::assertSame([FaqAction::Edit], $log->asked());
        self::assertNull(self::declarationOf('update')->violationOf($log));
    }

    public function testARequiredActionThatWasNotAskedIsAViolation(): void
    {
        $log = new ObjectAccessLog();
        $log->record(FaqAction::Publish);

        self::assertSame(
            ObjectCheckFixtureController::class . '::update declares #[ChecksObject(FaqAction::Edit)] but answered '
            . 'without asking for it. Call denyUnlessGranted() or isGranted() with this action.',
            self::declarationOf('update')->violationOf($log),
        );
    }

    public function testAnOptionalActionMayStayUnasked(): void
    {
        self::assertNull(self::declarationOf('listing')->violationOf(new ObjectAccessLog()));
    }

    public function testAnActionNoAttributeNamesIsAViolation(): void
    {
        $log = new ObjectAccessLog();
        $log->record(FaqAction::Delete);

        self::assertSame(
            ObjectCheckFixtureController::class . '::listing asked for FaqAction::Delete without declaring it. '
            . 'Add #[ChecksObject] or #[MayCheckObject] with this action.',
            self::declarationOf('listing')->violationOf($log),
        );
    }

    public function testAnAttributeNeedsAnAction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('#[ChecksObject] needs at least one action.');

        new ChecksObject();
    }

    public function testTheOptionalAttributeNeedsAnActionToo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('#[MayCheckObject] needs at least one action.');

        new MayCheckObject();
    }

    private static function declarationOf(string $method): ObjectCheckDeclaration
    {
        return ObjectCheckDeclaration::ofControllerMethod(ObjectCheckFixtureController::class, $method);
    }
}
