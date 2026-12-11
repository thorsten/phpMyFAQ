<?php

namespace phpMyFAQ\Storage;

use Aws\Exception\MultipartUploadException;
use Aws\Multipart\UploadState;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(S3Storage::class)]
class S3StorageTest extends TestCase
{
    public function testPutGetDeleteExistsUrlAndSize(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant/attachments', 'https://cdn.example.com');

        $this->assertTrue($storage->put('docs/readme.txt', 'hello'));
        $this->assertSame('tenant/attachments/docs/readme.txt', $client->lastPutObject['Key']);

        $this->assertSame('hello', $storage->get('docs/readme.txt'));
        $this->assertTrue($storage->exists('docs/readme.txt'));
        $this->assertSame(5, $storage->size('docs/readme.txt'));
        $this->assertSame(
            'https://cdn.example.com/tenant/attachments/docs/readme.txt',
            $storage->url('docs/readme.txt'),
        );
        $this->assertTrue($storage->delete('docs/readme.txt'));
    }

    public function testPutStreamWritesObject(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant/attachments');
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, 'stream-data');
        rewind($stream);

        $this->assertTrue($storage->putStream('stream.txt', $stream));
        $this->assertSame('stream-data', (string) $client->objects['tenant/attachments/stream.txt']);

        fclose($stream);
    }

    public function testReadStreamReturnsTheObjectBody(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant');
        $storage->put('a.txt', 'hello');

        $stream = $storage->readStream('a.txt');

        $this->assertSame('hello', stream_get_contents($stream));
        fclose($stream);
    }

    public function testListFollowsContinuationTokensAndStripsThePrefix(): void
    {
        $client = new FakeS3Client();
        $client->pageSize = 2;
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant');
        $storage->put('sets/1/a', 'x');
        $storage->put('sets/1/b', 'x');
        $storage->put('sets/2/c', 'x');
        $storage->put('other/d', 'x');

        $this->assertSame(['sets/1/a', 'sets/1/b', 'sets/2/c'], $storage->list('sets'));
        $this->assertSame(['other/d', 'sets/1/a', 'sets/1/b', 'sets/2/c'], $storage->list());
    }

    public function testPutStreamUsesTheMultipartCapableUpload(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant');
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, 'stream-data');
        rewind($stream);

        $storage->putStream('stream.txt', $stream);

        $this->assertSame(['tenant/stream.txt'], $client->uploadedKeys);
        // Without an ACL, like put(): a bucket with ACLs disabled may refuse the SDK default "private".
        $this->assertSame([null], $client->uploadedAcls);
        fclose($stream);
    }

    public function testPutStreamAbortsAFailedMultipartUpload(): void
    {
        $client = new FailingMultipartS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');
        $stream = fopen('php://memory', 'rb+');

        try {
            $storage->putStream('big.bin', $stream);
            $this->fail('The failed upload must be reported.');
        } catch (StorageException $exception) {
            $this->assertInstanceOf(MultipartUploadException::class, $exception->getPrevious());
        } finally {
            fclose($stream);
        }

        $this->assertSame([['Bucket' => 'pmf-bucket', 'Key' => 'big.bin', 'UploadId' => 'upload-1']], $client->aborted);
    }

    public function testPutStreamReportsTheFailedUploadWhenTheAbortFailsToo(): void
    {
        $client = new FailingMultipartS3Client(abortFails: true);
        $storage = new S3Storage($client, 'pmf-bucket');
        $stream = fopen('php://memory', 'rb+');

        try {
            $storage->putStream('big.bin', $stream);
            $this->fail('The failed upload must be reported.');
        } catch (StorageException $exception) {
            $this->assertInstanceOf(MultipartUploadException::class, $exception->getPrevious());
            $this->assertStringNotContainsString('abort failed', $exception->getMessage());
        } finally {
            fclose($stream);
        }
    }

    public function testPutStreamDoesNotAbortAnUploadThatWasNeverStarted(): void
    {
        $client = new FailingMultipartS3Client(uploadId: null);
        $storage = new S3Storage($client, 'pmf-bucket');
        $stream = fopen('php://memory', 'rb+');

        try {
            $storage->putStream('big.bin', $stream);
            $this->fail('The failed upload must be reported.');
        } catch (StorageException) {
            $this->assertSame([], $client->aborted);
        } finally {
            fclose($stream);
        }
    }

    public function testReadStreamDetachesAStreamBodyAndRewindsIt(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant');
        $body = Utils::streamFor('hello');
        $body->read(1);
        $client->objects['tenant/a.txt'] = $body;

        $stream = $storage->readStream('a.txt');

        $this->assertIsResource($stream);
        $this->assertSame('hello', stream_get_contents($stream));
        fclose($stream);
    }

    public function testGetAndSizeAcceptArrayAccessResults(): void
    {
        $client = new ArrayAccessS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $storage->put('array-access.txt', 'content');
        $this->assertSame('content', $storage->get('array-access.txt'));
        $this->assertSame(7, $storage->size('array-access.txt'));
    }

    public function testDoubleDotInFilenameIsAllowed(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $this->assertTrue($storage->put('backups/file..backup.txt', 'data'));
        $this->assertSame('data', $storage->get('backups/file..backup.txt'));
    }

    public function testTraversalPathThrowsException(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $this->expectException(StorageException::class);
        $storage->put('../escape.txt', 'x');
    }

    public function testEmptySegmentPathThrowsException(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $this->expectException(StorageException::class);
        $storage->put('foo//bar.txt', 'x');
    }

    public function testPutStreamThrowsForInvalidStream(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $this->expectException(StorageException::class);
        $storage->putStream('stream.txt', 'not-a-stream');
    }

    public function testGetThrowsWhenResponseBodyIsMissing(): void
    {
        $storage = new S3Storage(new MissingBodyS3Client(), 'pmf-bucket');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Invalid S3 response while reading object');
        $storage->get('missing-body.txt');
    }

    public function testGetThrowsWhenResponseIsNeitherArrayNorArrayAccess(): void
    {
        $storage = new S3Storage(new ObjectResultS3Client(), 'pmf-bucket');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Invalid S3 response while reading object: plain-object.txt');
        $storage->get('plain-object.txt');
    }

    public function testUrlUsesClientUrlWhenNoPublicBaseUrlIsConfigured(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket', 'tenant/attachments');

        $this->assertSame(
            'https://pmf-bucket.s3.local/tenant/attachments/docs/readme.txt',
            $storage->url('docs/readme.txt'),
        );
    }

    public function testSizeThrowsWhenContentLengthIsMissing(): void
    {
        $storage = new S3Storage(new MissingContentLengthS3Client(), 'pmf-bucket');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Invalid S3 response while reading object size');
        $storage->size('missing-length.txt');
    }

    public function testRunWrapsClientExceptions(): void
    {
        $storage = new S3Storage(new ThrowingS3Client(), 'pmf-bucket');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('boom');
        $storage->delete('docs/readme.txt');
    }

    public function testEmptyPathThrowsException(): void
    {
        $client = new FakeS3Client();
        $storage = new S3Storage($client, 'pmf-bucket');

        $this->expectException(StorageException::class);
        $storage->url('');
    }
}

final class FakeS3Client
{
    public array $objects = [];

    public array $lastPutObject = [];

    public int $pageSize = 1000;

    /** @var list<string> */
    public array $uploadedKeys = [];

    /** @var list<string|null> */
    public array $uploadedAcls = [];

    public function upload(string $bucket, string $key, mixed $body, ?string $acl = 'private'): array
    {
        $this->uploadedKeys[] = $key;
        $this->uploadedAcls[] = $acl;

        return $this->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => $body]);
    }

    public function listObjectsV2(array $args): array
    {
        $keys = array_values(array_filter(
            array_keys($this->objects),
            static fn(string $key): bool => str_starts_with($key, (string) ($args['Prefix'] ?? '')),
        ));
        sort($keys);
        $offset = (int) ($args['ContinuationToken'] ?? 0);
        $page = array_slice($keys, $offset, $this->pageSize);
        $next = $offset + $this->pageSize;

        return [
            'Contents' => array_map(static fn(string $key): array => ['Key' => $key], $page),
            'IsTruncated' => $next < count($keys),
            'NextContinuationToken' => (string) $next,
        ];
    }

    public function putObject(array $args): array
    {
        $this->lastPutObject = $args;
        $body = $args['Body'];
        if (is_resource($body)) {
            $body = stream_get_contents($body) ?: '';
        }

        $this->objects[$args['Key']] = $body;

        return ['ObjectURL' => $this->getObjectUrl($args['Bucket'], $args['Key'])];
    }

    public function getObject(array $args): array
    {
        return ['Body' => $this->objects[$args['Key']] ?? ''];
    }

    public function deleteObject(array $args): array
    {
        unset($this->objects[$args['Key']]);
        return [];
    }

    public function doesObjectExistV2(string $bucket, string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function getObjectUrl(string $bucket, string $key): string
    {
        return sprintf('https://%s.s3.local/%s', $bucket, $key);
    }

    public function headObject(array $args): array
    {
        return ['ContentLength' => strlen((string) ($this->objects[$args['Key']] ?? ''))];
    }
}

/**
 * S3 client that returns ArrayAccess results, mimicking Aws\Result.
 */
final class ArrayAccessS3Client
{
    public array $objects = [];

    public function putObject(array $args): ArrayAccessResult
    {
        $body = $args['Body'];
        if (is_resource($body)) {
            $body = stream_get_contents($body) ?: '';
        }

        $this->objects[$args['Key']] = $body;

        return new ArrayAccessResult([]);
    }

    public function upload(string $bucket, string $key, mixed $body): ArrayAccessResult
    {
        if (is_resource($body)) {
            $body = stream_get_contents($body) ?: '';
        }

        $this->objects[$key] = $body;

        return new ArrayAccessResult([]);
    }

    public function getObject(array $args): ArrayAccessResult
    {
        return new ArrayAccessResult(['Body' => $this->objects[$args['Key']] ?? '']);
    }

    public function headObject(array $args): ArrayAccessResult
    {
        return new ArrayAccessResult([
            'ContentLength' => strlen((string) ($this->objects[$args['Key']] ?? '')),
        ]);
    }

    public function doesObjectExistV2(string $bucket, string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function deleteObject(array $args): ArrayAccessResult
    {
        unset($this->objects[$args['Key']]);
        return new ArrayAccessResult([]);
    }

    public function getObjectUrl(string $bucket, string $key): string
    {
        return sprintf('https://%s.s3.local/%s', $bucket, $key);
    }
}

/**
 * Minimal ArrayAccess implementation mimicking Aws\Result behavior.
 */
final class ArrayAccessResult implements \ArrayAccess
{
    public function __construct(
        private array $data,
    ) {
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->data);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->data[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[$offset]);
    }
}

/**
 * S3 client whose results are plain objects, neither arrays nor ArrayAccess.
 */
final class ObjectResultS3Client
{
    public function getObject(array $args): object
    {
        return (object) ['Body' => 'ignored'];
    }
}

final class MissingBodyS3Client
{
    public function getObject(array $args): array
    {
        return [];
    }
}

final class MissingContentLengthS3Client
{
    public function headObject(array $args): array
    {
        return [];
    }
}

/**
 * S3 client whose multipart upload fails the way the SDK reports it.
 */
final class FailingMultipartS3Client
{
    /** @var list<array<string, string>> */
    public array $aborted = [];

    public function __construct(
        private readonly ?string $uploadId = 'upload-1',
        private readonly bool $abortFails = false,
    ) {
    }

    public function upload(string $bucket, string $key, mixed $body, ?string $acl = 'private'): never
    {
        $id = ['Bucket' => $bucket, 'Key' => $key];
        if ($this->uploadId !== null) {
            $id['UploadId'] = $this->uploadId;
        }

        throw new MultipartUploadException(new UploadState($id));
    }

    public function abortMultipartUpload(array $args): void
    {
        if ($this->abortFails) {
            throw new \RuntimeException('abort failed');
        }

        $this->aborted[] = $args;
    }
}

final class ThrowingS3Client
{
    public function deleteObject(array $args): void
    {
        throw new \RuntimeException('boom');
    }
}
