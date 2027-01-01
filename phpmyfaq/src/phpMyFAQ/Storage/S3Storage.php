<?php

/**
 * S3 storage implementation.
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

use ArrayAccess;
use Aws\Exception\MultipartUploadException;
use Psr\Http\Message\StreamInterface;
use Throwable;

final readonly class S3Storage implements StorageInterface
{
    public function __construct(
        private object $client,
        private string $bucket,
        private string $prefix = '',
        private ?string $publicBaseUrl = null,
    ) {
    }

    public function put(string $path, string $contents): bool
    {
        $key = $this->buildKey($path);
        $this->run(fn(): mixed => $this->client->putObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
            'Body' => $contents,
        ]));

        return true;
    }

    public function putStream(string $path, mixed $stream): bool
    {
        if (!is_resource($stream)) {
            throw new StorageException('Stream must be a valid resource.');
        }

        $key = $this->buildKey($path);
        // No ACL, like put(): a bucket with ACLs disabled may refuse the "private" the SDK sends by default.
        $this->run(function () use ($key, $stream): mixed {
            try {
                return $this->client->upload($this->bucket, $key, $stream, null);
            } catch (MultipartUploadException $exception) {
                try {
                    $this->abortMultipartUpload($exception);
                } catch (Throwable) {
                    // The failed upload is the error to report, not the abort that failed after it.
                    throw $exception;
                }

                throw $exception;
            }
        });

        return true;
    }

    /**
     * S3 keeps and bills the parts of a failed multipart upload until the upload is aborted.
     */
    private function abortMultipartUpload(MultipartUploadException $exception): void
    {
        /** @var array<string, string> $upload */
        $upload = $exception->getState()->getId();
        if (!array_key_exists('UploadId', $upload)) {
            return;
        }

        /* @mago-expect analysis:ambiguous-object-method-access - the SDK client is duck-typed, see get() */
        $this->client->abortMultipartUpload($upload);
    }

    public function get(string $path): string
    {
        $key = $this->buildKey($path);
        $result = $this->run(fn(): mixed => $this->client->getObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]));

        if (!$this->hasResultField($result, 'Body')) {
            throw new StorageException('Invalid S3 response while reading object: ' . $key);
        }

        return (string) $this->getResultField($result, 'Body');
    }

    public function delete(string $path): bool
    {
        $key = $this->buildKey($path);
        $this->run(fn(): mixed => $this->client->deleteObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]));

        return true;
    }

    public function exists(string $path): bool
    {
        $key = $this->buildKey($path);

        return (bool) $this->run(fn(): mixed => $this->client->doesObjectExistV2($this->bucket, $key));
    }

    public function url(string $path): string
    {
        $key = $this->buildKey($path);
        if ($this->publicBaseUrl !== null && $this->publicBaseUrl !== '') {
            return rtrim(string: $this->publicBaseUrl, characters: '/') . '/' . $key;
        }

        $result = $this->run(fn(): mixed => $this->client->getObjectUrl($this->bucket, $key));

        return (string) $result;
    }

    public function size(string $path): int
    {
        $key = $this->buildKey($path);
        $result = $this->run(fn(): mixed => $this->client->headObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]));

        if (!$this->hasResultField($result, 'ContentLength')) {
            throw new StorageException('Invalid S3 response while reading object size: ' . $key);
        }

        return (int) $this->getResultField($result, 'ContentLength');
    }

    public function readStream(string $path): mixed
    {
        $key = $this->buildKey($path);
        /* @mago-expect analysis:ambiguous-object-method-access,mixed-assignment - the SDK client is duck-typed, see get() */
        $result = $this->run(fn(): mixed => $this->client->getObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]));

        if (!$this->hasResultField($result, 'Body')) {
            throw new StorageException('Invalid S3 response while reading object: ' . $key);
        }

        /** @var StreamInterface|string $body */
        $body = $this->getResultField($result, 'Body');
        $stream = $body instanceof StreamInterface ? $body->detach() : null;
        if (!is_resource($stream)) {
            $stream = fopen('php://temp', mode: 'rb+');
            if ($stream === false) {
                throw new StorageException('Unable to buffer S3 object: ' . $key);
            }

            fwrite($stream, (string) $body);
        }

        if (stream_get_meta_data($stream)['seekable']) {
            rewind($stream);
        }

        return $stream;
    }

    public function list(string $prefix = ''): array
    {
        $base = $this->prefix === '' ? '' : trim(string: $this->prefix, characters: '/') . '/';
        $keyPrefix = $prefix === '' ? $base : $this->buildKey($prefix) . '/';

        $paths = [];
        $token = null;
        do {
            $arguments = ['Bucket' => $this->bucket, 'Prefix' => $keyPrefix];
            if ($token !== null) {
                $arguments['ContinuationToken'] = $token;
            }

            /* @mago-expect analysis:ambiguous-object-method-access,mixed-assignment - the SDK client is duck-typed, see get() */
            $result = $this->run(fn(): mixed => $this->client->listObjectsV2($arguments));
            /** @var iterable<array{Key: string}> $objects */
            $objects = $this->getResultField($result, 'Contents') ?? [];
            foreach ($objects as $object) {
                $paths[] = substr($object['Key'], strlen($base));
            }

            $token = $this->getResultField($result, 'IsTruncated') === true
                ? (string) $this->getResultField($result, 'NextContinuationToken')
                : null;
        } while ($token !== null && $token !== '');

        sort($paths);

        return $paths;
    }

    /**
     * @param callable(): mixed $callback
     */
    private function run(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $throwable) {
            throw new StorageException(message: $throwable->getMessage(), previous: $throwable);
        }
    }

    private function buildKey(string $path): string
    {
        $normalizedPath = ltrim(string: str_replace(search: '\\', replace: '/', subject: trim($path)), characters: '/');
        if ($normalizedPath === '') {
            throw new StorageException('Invalid storage path.');
        }

        $segments = explode('/', $normalizedPath);
        foreach ($segments as $segment) {
            if ($segment === '..' || $segment === '') {
                throw new StorageException('Invalid storage path.');
            }
        }

        if ($this->prefix === '') {
            return $normalizedPath;
        }

        return trim(string: $this->prefix, characters: '/') . '/' . $normalizedPath;
    }

    private function hasResultField(mixed $result, string $field): bool
    {
        if (is_array($result)) {
            return array_key_exists($field, $result);
        }

        if ($result instanceof ArrayAccess) {
            return $result->offsetExists($field);
        }

        return false;
    }

    private function getResultField(mixed $result, string $field): mixed
    {
        if (is_array($result)) {
            return $result[$field] ?? null;
        }

        return $result instanceof ArrayAccess ? $result->offsetGet($field) : null;
    }
}
