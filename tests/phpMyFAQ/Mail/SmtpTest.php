<?php

namespace phpMyFAQ\Mail;

use phpMyFAQ\Mail\Smtp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[AllowMockObjectsWithoutExpectations]
class SmtpTest extends TestCase
{
    private Smtp $smtp;
    private MailerInterface $mockMailer;

    protected function setUp(): void
    {
        $this->smtp = new Smtp();
        $this->mockMailer = $this->createMock(MailerInterface::class);

        // Use reflection to inject the mock mailer
        $reflection = new ReflectionClass($this->smtp);
        $mailerProperty = $reflection->getProperty('mailer');
        $mailerProperty->setValue($this->smtp, $this->mockMailer);

        $userProperty = $reflection->getProperty('user');
        $userProperty->setValue($this->smtp, 'test@example.com');
    }

    public function testSetAuthConfigBasic(): void
    {
        $this->smtp->setAuthConfig('smtp.example.com', 'user@example.com', 'password');

        $this->assertInstanceOf(Smtp::class, $this->smtp);
    }

    public function testSetAuthConfigWithPort(): void
    {
        $this->smtp->setAuthConfig('smtp.example.com', 'user@example.com', 'password', 587);

        $this->assertInstanceOf(Smtp::class, $this->smtp);
    }

    public function testSetAuthConfigWithTlsDisabled(): void
    {
        $this->smtp->setAuthConfig('smtp.example.com', 'user@example.com', 'password', 25, true);

        $this->assertInstanceOf(Smtp::class, $this->smtp);
    }

    public function testSendBasicEmail(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Test Subject',
            'From' => 'sender@example.com',
        ];
        $body = 'This is a test email body.';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                return (
                    $email->getSubject() === 'Test Subject'
                    && count($email->getTo()) === 1
                    && $email->getTextBody() === 'This is a test email body.'
                    && $email->getHtmlBody() === null
                );
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendBuildsTextOnlyMessageForPlainTextMail(): void
    {
        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(static function (Email $email): bool {
                return (
                    $email->getTextBody() === "Line one\nLine two"
                    && $email->getHtmlBody() === null
                    && $email->getBody()->getMediaType() === 'text'
                    && $email->getBody()->getMediaSubtype() === 'plain'
                );
            }));

        $this->assertSame(1, $this->smtp->send('test@example.com', ['Subject' => 'Plain'], "Line one\nLine two"));
    }

    public function testSendBuildsAlternativeMessageForHtmlMail(): void
    {
        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(static function (Email $email): bool {
                return (
                    $email->getTextBody() === 'Hello World'
                    && $email->getHtmlBody() === '<p>Hello <b>World</b></p>'
                    && $email->getBody()->getMediaType() === 'multipart'
                    && $email->getBody()->getMediaSubtype() === 'alternative'
                );
            }));

        $this->assertSame(1, $this->smtp->send(
            'test@example.com',
            ['Subject' => 'HTML'],
            'Hello World',
            '<p>Hello <b>World</b></p>',
        ));
    }

    public function testSendEmailWithReturnPath(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Test Subject',
            'Return-Path' => '<bounce@example.com>',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $from = $email->getFrom();
                $this->assertCount(1, $from);
                $this->assertSame('bounce@example.com', $from[0]->getAddress());
                return true;
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailWithCcAndBcc(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Test Subject',
            'Cc' => 'cc@example.com',
            'Bcc' => 'bcc@example.com',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $cc = $email->getCc();
                $bcc = $email->getBcc();
                return (
                    $email->getSubject() === 'Test Subject'
                    && $email->getTextBody() === 'Test body'
                    && $email->getHtmlBody() === null
                    && count($cc) === 1
                    && $cc[0]->getAddress() === 'cc@example.com'
                    && count($bcc) === 1
                    && $bcc[0]->getAddress() === 'bcc@example.com'
                );
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailDeliversEveryAddressOfCcAndBccListsBuiltByMail(): void
    {
        $headers = [
            'Subject' => 'Test Subject',
            'CC' => 'First Copy <first-copy@example.com>,<second-copy@example.com>',
            'BCC' => 'First Blind <first-blind@example.com>,<second-blind@example.com>',
        ];

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(static function (Email $email): bool {
                $addresses = static fn(array $list): array => array_map(
                    static fn($address): string => $address->getAddress(),
                    $list,
                );

                return (
                    $addresses($email->getCc()) === ['first-copy@example.com', 'second-copy@example.com']
                    && $addresses($email->getBcc()) === ['first-blind@example.com', 'second-blind@example.com']
                );
            }));

        $this->assertSame(1, $this->smtp->send('test@example.com', $headers, 'Test body'));
    }

    public function testSendEmailWithReplyTo(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Test Subject',
            'Reply-To' => 'reply@example.com',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $replyTo = $email->getReplyTo();
                $this->assertCount(1, $replyTo);
                $this->assertSame('reply@example.com', $replyTo[0]->getAddress());
                return true;
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailWithAllHeaders(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Complete Test',
            'Return-Path' => '<bounce@example.com>',
            'Cc' => 'cc@example.com',
            'Bcc' => 'bcc@example.com',
            'Reply-To' => 'reply@example.com',
        ];
        $body = 'Complete test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $from = $email->getFrom();
                $cc = $email->getCc();
                $bcc = $email->getBcc();
                $replyTo = $email->getReplyTo();

                return (
                    $email->getSubject() === 'Complete Test'
                    && $email->getTextBody() === 'Complete test body'
                    && $email->getHtmlBody() === null
                    && count($from) === 1
                    && $from[0]->getAddress() === 'bounce@example.com'
                    && count($cc) === 1
                    && $cc[0]->getAddress() === 'cc@example.com'
                    && count($bcc) === 1
                    && $bcc[0]->getAddress() === 'bcc@example.com'
                    && count($replyTo) === 1
                    && $replyTo[0]->getAddress() === 'reply@example.com'
                );
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailUsesUserAsDefaultSender(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Default Sender Test',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $from = $email->getFrom();
                $this->assertCount(1, $from);
                $this->assertSame('test@example.com', $from[0]->getAddress());
                return true;
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailWithMultipleRecipients(): void
    {
        $recipients = 'test1@example.com,test2@example.com';
        $headers = [
            'Subject' => 'Multiple Recipients',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $to = $email->getTo();
                return (
                    $email->getSubject() === 'Multiple Recipients'
                    && count($to) === 2
                    && $to[0]->getAddress() === 'test1@example.com'
                    && $to[1]->getAddress() === 'test2@example.com'
                );
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailThrowsTransportException(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Exception Test',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->willThrowException(new TransportException('SMTP connection failed'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('SMTP connection failed');

        $this->smtp->send($recipients, $headers, $body);
    }

    public function testSendEmailWithEmptySubject(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => '',
        ];
        $body = 'Test body';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                $this->assertSame('', $email->getSubject());
                return true;
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailWithSpecialCharacters(): void
    {
        $recipients = 'test@example.com';
        $headers = [
            'Subject' => 'Special Characters: äöü ßÄÖÜ €',
        ];
        $body = 'Body with special characters: 中文 русский';

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(function (Email $email): bool {
                return (
                    $email->getSubject() === 'Special Characters: äöü ßÄÖÜ €'
                    && $email->getTextBody() === 'Body with special characters: 中文 русский'
                );
            }));

        $result = $this->smtp->send($recipients, $headers, $body);

        $this->assertSame(1, $result);
    }

    public function testSendEmailKeepsTheFromNameAndDecodesDisplayNames(): void
    {
        $headers = [
            'Subject' => 'Names',
            'From' => '"My FAQ" <faq@example.com>',
            'Return-Path' => '<bounce@example.com>',
            'Reply-To' => '=?UTF-8?B?SsO8cmdlbiBNw7xsbGVy?= <juergen@example.com>',
        ];

        $this->mockMailer
            ->expects($this->once())
            ->method('send')
            ->with($this->callback(static function (Email $email): bool {
                $from = $email->getFrom()[0];
                $to = $email->getTo()[0];
                $replyTo = $email->getReplyTo()[0];

                return (
                    $from->getAddress() === 'faq@example.com'
                    && $from->getName() === 'My FAQ'
                    && $email->getReturnPath()?->getAddress() === 'bounce@example.com'
                    && $to->getAddress() === 'juergen@example.com'
                    && $to->getName() === 'Jürgen Müller'
                    && $replyTo->getName() === 'Jürgen Müller'
                );
            }));

        $this->smtp->send('=?UTF-8?B?SsO8cmdlbiBNw7xsbGVy?= <juergen@example.com>', $headers, 'Test body');
    }

    public function testImplementsMailUserAgentInterface(): void
    {
        $this->assertInstanceOf(\phpMyFAQ\Mail\MailUserAgentInterface::class, $this->smtp);
    }

    public function testSendMethodExists(): void
    {
        $this->assertTrue(method_exists($this->smtp, 'send'));
    }

    public function testSetAuthConfigMethodExists(): void
    {
        $this->assertTrue(method_exists($this->smtp, 'setAuthConfig'));
    }

    public function testSendMethodSignature(): void
    {
        $reflection = new \ReflectionMethod($this->smtp, 'send');

        $this->assertSame('send', $reflection->getName());
        $this->assertSame(4, $reflection->getNumberOfParameters());
        $this->assertSame(3, $reflection->getNumberOfRequiredParameters());
        $this->assertEquals('int', $reflection->getReturnType()?->getName());
    }
}
