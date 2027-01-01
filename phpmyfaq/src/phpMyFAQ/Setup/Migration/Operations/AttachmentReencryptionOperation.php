<?php

/**
 * Encrypts attachments again that were stored with an IV derived from the key.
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

namespace phpMyFAQ\Setup\Migration\Operations;

use phpMyFAQ\Attachment\AttachmentCollection;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Configuration;
use Throwable;

/**
 * phpMyFAQ 4.1.9 to 4.2.0-RC.3 encrypted every attachment chunk with the same IV derived from
 * the key, so identical chunks got identical ciphertext across all files. This operation
 * encrypts those files again with a random IV per chunk.
 *
 * An attachment that cannot be encrypted again (no usable key, missing file, content that does
 * not decrypt) keeps its file and is logged. It stays readable, so it does not fail the update;
 * the operation skips files that are already in the new format and can be run again.
 */
final readonly class AttachmentReencryptionOperation implements OperationInterface
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function getType(): string
    {
        return 'attachment_reencryption';
    }

    public function getDescription(): string
    {
        return 'Encrypt attachments stored with a key-derived IV again with a random IV per chunk';
    }

    public function execute(): bool
    {
        $attachmentIds = new AttachmentCollection($this->configuration)->getEncryptedAttachmentIds();
        if ($attachmentIds === []) {
            return true;
        }

        $key = (string) $this->configuration->get('records.defaultAttachmentEncKey');
        if (!AttachmentFactory::isSupportedKey($key)) {
            $this->configuration
                ->getLogger()
                ->warning(sprintf(
                    'Update to 4.2.0-RC.3: %d encrypted attachments were not encrypted again because '
                    . 'records.defaultAttachmentEncKey is not 16, 24 or 32 bytes long. Configure the key '
                    . 'the attachments were stored with and run the update again.',
                    count($attachmentIds),
                ));

            return true;
        }

        foreach ($attachmentIds as $attachmentId) {
            $this->renewEncryption($attachmentId, $key);
        }

        return true;
    }

    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'description' => $this->getDescription(),
        ];
    }

    private function renewEncryption(int $attachmentId, string $key): void
    {
        try {
            AttachmentFactory::create($attachmentId, $key)->renewEncryption();
        } catch (Throwable $throwable) {
            $this->configuration
                ->getLogger()
                ->warning(sprintf(
                    'Update to 4.2.0-RC.3: attachment %d was not encrypted again: %s',
                    $attachmentId,
                    $throwable->getMessage(),
                ));
        }
    }
}
