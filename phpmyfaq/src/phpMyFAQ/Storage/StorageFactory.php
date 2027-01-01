<?php

/**
 * Storage factory.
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
 * @since     2026-02-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Storage;

use Aws\S3\S3Client;
use phpMyFAQ\Configuration;
use phpMyFAQ\Tenant\TenantContext;

final readonly class StorageFactory
{
    public function __construct(
        private Configuration $configuration,
        private ?TenantContext $tenantContext = null,
    ) {
    }

    public function create(): StorageInterface
    {
        return new TenantScopedStorage($this->createBackend(private: false), $this->tenantFolder('attachments'));
    }

    /**
     * Storage for backup sets: the attachment backend with its own folder, or a separate
     * location when storage.backup.type is set.
     */
    public function createForBackups(): StorageInterface
    {
        $type = strtolower($this->readStringConfig('storage.backup.type') ?? '');
        // phpMyFAQ cannot see a bucket policy, so a bucket for backups has to be named explicitly.
        if ($type === '' && $this->storesAttachmentsInS3()) {
            throw new StorageException(
                'Backups are not written to the attachment bucket, because phpMyFAQ cannot tell whether it is '
                . 'private. Set storage.backup.type to "s3" and storage.backup.s3.bucket to a private bucket, '
                . 'or set storage.backup.type to "filesystem" and storage.backup.filesystem.root.',
            );
        }

        $storage = match ($type) {
            '' => $this->createBackend(private: true),
            'filesystem' => new FilesystemStorage(
                $this->ensureWritableDirectory($this->readRequiredConfig('storage.backup.filesystem.root')),
                private: true,
            ),
            's3' => $this->createS3Storage(
                $this->backupBucket(),
                $this->readStringConfig('storage.backup.s3.prefix') ?? '',
            ),
            default => throw new StorageException('Unsupported backup storage type: ' . $type),
        };

        return new TenantScopedStorage($storage, $this->tenantFolder('backups'));
    }

    private function storesAttachmentsInS3(): bool
    {
        return strtolower((string) ($this->configuration->get('storage.type') ?? 'filesystem')) === 's3';
    }

    /**
     * Naming the attachment bucket as the backup bucket does not make a publicly served bucket private.
     */
    private function backupBucket(): string
    {
        $bucket = $this->readRequiredConfig('storage.backup.s3.bucket');
        $servedPublicly =
            $this->storesAttachmentsInS3()
            && ($this->readStringConfig('storage.s3.publicBaseUrl') ?? '') !== ''
            && $bucket === $this->readStringConfig('storage.s3.bucket');
        if ($servedPublicly) {
            throw new StorageException(
                'Backups are not written to the bucket '
                . $bucket
                . ', because storage.s3.publicBaseUrl serves '
                . 'it publicly. Set storage.backup.s3.bucket to a private bucket.',
            );
        }

        return $bucket;
    }

    private function createBackend(bool $private): StorageInterface
    {
        $type = strtolower((string) ($this->configuration->get('storage.type') ?? 'filesystem'));

        return match ($type) {
            'filesystem' => new FilesystemStorage(
                $this->resolveFilesystemRoot(),
                $this->readStringConfig('storage.filesystem.publicBaseUrl'),
                $private,
            ),
            's3' => $this->createS3Storage(
                $this->readRequiredConfig('storage.s3.bucket'),
                $this->readStringConfig('storage.s3.prefix') ?? '',
            ),
            default => throw new StorageException('Unsupported storage type: ' . $type),
        };
    }

    private function createS3Storage(string $bucket, string $prefix): S3Storage
    {
        $publicBaseUrl = $this->readStringConfig('storage.s3.publicBaseUrl');
        $region = $this->readStringConfig('storage.s3.region') ?? 'us-east-1';

        if (!class_exists(S3Client::class)) {
            throw new StorageException('AWS SDK for PHP is required for S3 storage.');
        }

        $s3Config = [
            'version' => 'latest',
            'region' => $region,
        ];

        $endpoint = $this->readStringConfig('storage.s3.endpoint');
        if ($endpoint !== null && $endpoint !== '') {
            $s3Config['endpoint'] = $endpoint;
        }

        $key = $this->readStringConfig('storage.s3.key');
        $secret = $this->readStringConfig('storage.s3.secret');
        if (($key === null) !== ($secret === null)) {
            throw new StorageException('Both storage.s3.key and storage.s3.secret must be provided together.');
        }

        if ($key !== null && $secret !== null) {
            $s3Config['credentials'] = [
                'key' => $key,
                'secret' => $secret,
            ];
        }

        $usePathStyle = $this->configuration->get('storage.s3.usePathStyle');
        if ($usePathStyle !== null) {
            $s3Config['use_path_style_endpoint'] = filter_var($usePathStyle, FILTER_VALIDATE_BOOL);
        }

        $client = new S3Client($s3Config);

        return new S3Storage($client, $bucket, $prefix, $publicBaseUrl);
    }

    private function resolveFilesystemRoot(): string
    {
        $root = $this->readStringConfig('storage.filesystem.root');
        if ($root === null || $root === '') {
            $root = defined('PMF_ATTACHMENTS_DIR') && PMF_ATTACHMENTS_DIR !== false
                ? (string) PMF_ATTACHMENTS_DIR
                : (string) PMF_ROOT_DIR . '/content/user/attachments';
        }

        return $this->ensureWritableDirectory($root);
    }

    private function ensureWritableDirectory(string $root): string
    {
        /* @mago-expect lint:no-error-control-operator - mkdir may race a concurrent request; the re-check handles it */
        if (!is_dir($root) && !@mkdir($root, permissions: 0o775, recursive: true) && !is_dir($root)) {
            throw new StorageException('Storage root directory could not be created: ' . $root);
        }

        if (!is_writable($root)) {
            throw new StorageException('Storage root directory is not writable: ' . $root);
        }

        return $root;
    }

    private function readRequiredConfig(string $key): string
    {
        $value = $this->readStringConfig($key);
        if ($value === null || $value === '') {
            throw new StorageException('Missing required storage configuration key: ' . $key);
        }

        return $value;
    }

    private function readStringConfig(string $key): ?string
    {
        $value = $this->configuration->get($key);
        if (!is_string($value)) {
            return null;
        }

        return trim($value);
    }

    private function tenantFolder(string $folder): string
    {
        return sprintf('%d/%s', $this->tenantContext?->getTenantId() ?? 0, $folder);
    }
}
