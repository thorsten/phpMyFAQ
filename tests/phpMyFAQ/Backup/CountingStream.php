<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

/**
 * A read-only stream wrapper that serves $size bytes and counts how many were read.
 */
final class CountingStream
{
    public const string PROTOCOL = 'pmf-counting';

    public static int $size = 0;

    public static int $read = 0;

    /** @var resource|null set by PHP */
    public $context;

    public static function register(int $size): void
    {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$size = $size;
        self::$read = 0;
    }

    public static function unregister(): void
    {
        if (in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::PROTOCOL);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $length = max(0, min($count, self::$size - self::$read));
        self::$read += $length;

        return str_repeat('x', $length);
    }

    public function stream_eof(): bool
    {
        return self::$read >= self::$size;
    }

    public function stream_close(): void {}
}
