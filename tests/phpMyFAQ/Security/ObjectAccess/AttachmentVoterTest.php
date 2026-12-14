<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(AttachmentVoter::class)]
#[UsesNamespace('phpMyFAQ')]
final class AttachmentVoterTest extends TestCase
{
    public function testSupportsAttachmentActionsOnAttachmentsTheirFaqAndPlacements(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements());

        self::assertTrue($voter->supports(AttachmentAction::Delete, new StoredAttachment(1)));
        self::assertTrue($voter->supports(AttachmentAction::Add, new StoredFaqInLanguage(1, 'en')));
        self::assertTrue($voter->supports(AttachmentAction::Delete, Placement::in([1], 'en')));
        self::assertFalse($voter->supports(AttachmentAction::Delete, new StoredFaq(1)));
        self::assertFalse($voter->supports(FaqAction::Delete, new StoredAttachment(1)));
    }

    public function testAnAttachmentIsJudgedWhereItsFaqLivesWithTheAttachmentRight(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements(Placement::in([2], 'en')));
        $holder = new RightHolder(
            PermissionType::ATTACHMENT_DELETE,
            RightScope::ofGrants(new RightGrant([1])),
            false,
        );

        self::assertSame(
            'User has no "ATTACHMENT_DELETE" permission for category 2 in language "en".',
            $voter->decide($holder, AttachmentAction::Delete, new StoredAttachment(11))->reason,
        );
        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($holder, AttachmentAction::Delete, Placement::in([1], 'en'))->outcome,
        );
    }

    public function testAnAttachmentWithoutAnyPlacementIsRefusedForARestrictedRight(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements());
        $holder = new RightHolder(PermissionType::ATTACHMENT_DELETE, RightScope::ofGrants(new RightGrant([1])), false);

        self::assertSame(
            'User has no "ATTACHMENT_DELETE" permission for attachment 11.',
            $voter->decide($holder, AttachmentAction::Delete, new StoredAttachment(11))->reason,
        );
        self::assertSame(
            'User has no "ATTACHMENT_DELETE" permission for the attachments of FAQ 7.',
            $voter->decide($holder, AttachmentAction::Delete, new StoredFaqInLanguage(7, 'en'))->reason,
        );
    }

    public function testAnAttachmentWithoutAnyPlacementIsGrantedForAnUnrestrictedRight(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements());
        $holder = new RightHolder(PermissionType::ATTACHMENT_DELETE, RightScope::unrestricted(), false);

        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($holder, AttachmentAction::Delete, new StoredAttachment(11))->outcome,
        );
        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($holder, AttachmentAction::Delete, new StoredFaqInLanguage(7, 'en'))->outcome,
        );
    }

    public function testASubjectTheVoterDoesNotKnowIsForbidden(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements(Placement::in([1], 'en')));
        $holder = new RightHolder(PermissionType::ATTACHMENT_DELETE, RightScope::unrestricted(), false);

        $verdict = $voter->decide($holder, AttachmentAction::Delete, new StoredFaq(1));

        self::assertSame(AccessOutcome::Forbidden, $verdict->outcome);
        self::assertSame('The attachment voter does not judge this subject.', $verdict->reason);
    }

    public function testAnAttachmentIsGrantedWhenEveryPlacementOfItsFaqIsCovered(): void
    {
        $voter = new AttachmentVoter(new FixedPlacements(Placement::in([1], 'en'), Placement::in([1], 'de')));
        $holder = new RightHolder(
            PermissionType::ATTACHMENT_DELETE,
            RightScope::ofGrants(new RightGrant([1], ['en', 'de'])),
            false,
        );

        self::assertSame(
            AccessOutcome::Granted,
            $voter->decide($holder, AttachmentAction::Delete, new StoredAttachment(11))->outcome,
        );
    }
}
