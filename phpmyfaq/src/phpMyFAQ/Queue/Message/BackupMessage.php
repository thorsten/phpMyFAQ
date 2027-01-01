<?php

/**
 * Message for a resumable database backup job.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue\Message;

use InvalidArgumentException;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\RetryPolicy;
use SensitiveParameter;

final readonly class BackupMessage implements QueueMessageInterface, HasRetryPolicy
{
    public const string QUEUE = 'backup';

    public function __construct(
        public BackupType $type,
        #[SensitiveParameter]
        public string $token,
    ) {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new InvalidArgumentException('A backup job token must be 32 lowercase hexadecimal characters.');
        }

        if ($type === BackupType::BACKUP_TYPE_CONTENT) {
            throw new InvalidArgumentException('Backups of type "content" cannot run as a queued job.');
        }
    }

    public static function create(BackupType $type): self
    {
        return new self($type, bin2hex(random_bytes(16)));
    }

    public function toArray(): array
    {
        return ['type' => $this->type->value, 'token' => $this->token];
    }

    public static function fromArray(array $payload): self
    {
        $type = BackupType::tryFrom((string) ($payload['type'] ?? ''));
        if ($type === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown backup type "%s" in a queued backup job.',
                (string) ($payload['type'] ?? ''),
            ));
        }

        return new self($type, (string) ($payload['token'] ?? ''));
    }

    public function retryPolicy(): RetryPolicy
    {
        // Short backoff: an administrator may be watching the progress bar.
        return new RetryPolicy(maxAttempts: 3, backoffSeconds: 5);
    }
}
