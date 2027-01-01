<?php

/**
 * The queue message that carries a domain event to an asynchronous listener.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue\Message;

final readonly class DomainEventMessage implements QueueMessageInterface
{
    /**
     * @param array<string, mixed> $payload the event as returned by DomainEvent::toArray()
     */
    public function __construct(
        public string $eventClass,
        public array $payload,
        public string $subscriberClass,
        public string $method,
    ) {
    }

    public function toArray(): array
    {
        return [
            'eventClass' => $this->eventClass,
            'payload' => $this->payload,
            'subscriberClass' => $this->subscriberClass,
            'method' => $this->method,
        ];
    }

    public static function fromArray(array $payload): self
    {
        return new self(
            eventClass: (string) ($payload['eventClass'] ?? ''),
            payload: self::eventPayloadFrom($payload),
            subscriberClass: (string) ($payload['subscriberClass'] ?? ''),
            method: (string) ($payload['method'] ?? ''),
        );
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    private static function eventPayloadFrom(array $payload): array
    {
        if (!is_array($payload['payload'] ?? null)) {
            return [];
        }

        $eventPayload = [];
        foreach (array_keys($payload['payload']) as $key) {
            if (!is_string($key)) {
                continue;
            }

            $eventPayload[$key] = $payload['payload'][$key];
        }

        return $eventPayload;
    }
}
