<?php

/**
 * Signs and verifies backup manifests with HMAC-SHA256.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

final readonly class ManifestSigner
{
    public function __construct(
        private SigningKey $signingKey,
    ) {
    }

    public function hasKey(): bool
    {
        return $this->signingKey->exists();
    }

    public function sign(BackupManifest $manifest): BackupManifest
    {
        return $manifest->withSignature($this->signature($manifest, $this->signingKey->loadOrCreate()));
    }

    public function verify(BackupManifest $manifest): bool
    {
        return hash_equals($this->signature($manifest, $this->signingKey->load()), $manifest->signature);
    }

    private function signature(BackupManifest $manifest, string $key): string
    {
        return hash_hmac('sha256', $manifest->canonicalJson(), $key);
    }
}
