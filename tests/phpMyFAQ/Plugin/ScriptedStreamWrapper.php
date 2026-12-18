<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use RuntimeException;

/**
 * A stream wrapper whose files report what the test says: one size and inode through stat(), other
 * values or a failure through the opened handle. It lets a test reach the races of a file check
 * (a file that grows or is replaced between the check and the read) without a second process.
 */
final class ScriptedStreamWrapper
{
    public const string PROTOCOL = 'pmf-scripted';

    /** @var array{statSize: int, statInode: int, openedInode: int, contents: string, failOpen: bool} */
    public static array $script = [
        'statSize' => 0,
        'statInode' => 1,
        'openedInode' => 1,
        'contents' => '',
        'failOpen' => false,
    ];

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public static function register(): void
    {
        stream_wrapper_register(self::PROTOCOL, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::PROTOCOL);
    }

    /**
     * @param array{statSize?: int, statInode?: int, openedInode?: int, contents?: string, failOpen?: bool} $changes
     */
    public static function script(array $changes): void
    {
        self::$script = [...self::$script, ...$changes];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (self::$script['failOpen']) {
            throw new RuntimeException('the scripted open failed');
        }

        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$script['contents'], $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$script['contents']);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return $this->stat(self::$script['openedInode'], strlen(self::$script['contents']));
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return $this->stat(self::$script['statInode'], self::$script['statSize']);
    }

    public function stream_close(): void {}

    /** @return array<string, int> */
    private function stat(int $inode, int $size): array
    {
        return ['dev' => 1, 'ino' => $inode, 'mode' => 0o100_644, 'size' => $size, 'mtime' => 1, 'ctime' => 1];
    }
}
