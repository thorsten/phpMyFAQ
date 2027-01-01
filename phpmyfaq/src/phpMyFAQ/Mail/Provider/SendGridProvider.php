<?php

/**
 * SendGrid mail provider.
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
 * @since     2026-02-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Mail\Provider;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Mail\MailProviderInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SendGridProvider implements MailProviderInterface
{
    /**
     * The mail API is called synchronously while a user waits: a hanging
     * endpoint must not stall the request, and redirects are never expected
     * from the API host, so they are refused instead of followed.
     */
    public const array HTTP_CLIENT_OPTIONS = ['timeout' => 10, 'max_redirects' => 0];

    private HttpClientInterface $httpClient;

    public function __construct(
        private Configuration $configuration,
        ?HttpClientInterface $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? HttpClient::create(self::HTTP_CLIENT_OPTIONS);
    }

    /**
     * @param array<string, int|string|null> $headers
     * @param string $body Plain text part
     * @param string $htmlBody HTML part, empty for a plain text mail
     * @throws Exception
     * @throws TransportExceptionInterface
     */
    public function send(string $recipients, array $headers, string $body, string $htmlBody = ''): int
    {
        $apiKey = (string) ($this->configuration->get('mail.sendgridApiKey') ?? '');
        if ($apiKey === '') {
            throw new Exception('SendGrid API key is not configured.');
        }

        $fromAddress = $this->extractEmailAddress((string) ($headers['From'] ?? ''));
        if ($fromAddress === '') {
            throw new Exception('Missing valid From header for SendGrid provider.');
        }

        $toAddresses = $this->parseRecipients($recipients);
        if ($toAddresses === []) {
            throw new Exception('No valid recipients for SendGrid provider.');
        }

        // SendGrid rejects an address that appears more than once in a personalization
        $ccAddresses = array_values(array_diff(
            $this->parseRecipients((string) ($headers['CC'] ?? $headers['Cc'] ?? '')),
            $toAddresses,
        ));
        $bccAddresses = array_values(array_diff(
            $this->parseRecipients((string) ($headers['BCC'] ?? $headers['Bcc'] ?? '')),
            $toAddresses,
            $ccAddresses,
        ));
        $toEmailObject = static fn(string $address): array => ['email' => $address];

        $personalization = [
            'to' => array_map($toEmailObject, $toAddresses),
            'subject' => $headers['Subject'] ?? '',
        ];
        if ($ccAddresses !== []) {
            $personalization['cc'] = array_map($toEmailObject, $ccAddresses);
        }

        if ($bccAddresses !== []) {
            $personalization['bcc'] = array_map($toEmailObject, $bccAddresses);
        }

        $content = [['type' => 'text/plain', 'value' => $body]];
        if ($htmlBody !== '') {
            $content[] = ['type' => 'text/html', 'value' => $htmlBody];
        }

        $payload = [
            'personalizations' => [$personalization],
            'from' => [
                'email' => $fromAddress,
            ],
            'content' => $content,
        ];

        $replyToAddress = $this->extractEmailAddress((string) ($headers['Reply-To'] ?? ''));
        if ($replyToAddress !== '') {
            $payload['reply_to'] = ['email' => $replyToAddress];
        }

        $response = $this->httpClient->request('POST', 'https://api.sendgrid.com/v3/mail/send', [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
        ]);

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new Exception(sprintf(
                'SendGrid request failed with status %d: %s',
                $statusCode,
                $response->getContent(false),
            ));
        }

        return count($toAddresses);
    }

    /**
     * @return array<int, string>
     */
    private function parseRecipients(string $recipients): array
    {
        $addresses = [];
        foreach (explode(',', $recipients) as $recipient) {
            $address = $this->extractEmailAddress($recipient);
            if ($address !== '') {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    private function extractEmailAddress(string $rawAddress): string
    {
        $matches = [];
        if (preg_match('/<([^>]+)>/', $rawAddress, $matches) === 1) {
            return trim($matches[1]);
        }

        return trim($rawAddress);
    }
}
