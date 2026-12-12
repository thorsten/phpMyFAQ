<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(AttachmentsController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractAdministrationController::class)]
final class AttachmentsControllerWebTest extends ControllerWebTestCase
{
    public function testAttachmentsPageRenders(): void
    {
        $response = $this->requestAdmin('GET', '/attachments');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('id="attachment-table"', $response);
    }

    /**
     * The delete action is asked per row, so a list without any attachment asks nothing: the
     * object check listener must still let the page through.
     */
    public function testAttachmentsPageWithoutAnyAttachmentRenders(): void
    {
        $result = $this->getConfiguration('admin')->getDb()->query('SELECT COUNT(*) AS total FROM faqattachment');
        $row = $this->getConfiguration('admin')->getDb()->fetchObject($result);
        self::assertSame(0, (int) $row->total);

        $response = $this->requestAdmin('GET', '/attachments');

        self::assertSame(200, $response->getStatusCode());
        self::assertResponseContains('id="attachment-table"', $response);
        self::assertStringNotContainsString('id="attachment_', (string) $response->getContent());
    }
}
