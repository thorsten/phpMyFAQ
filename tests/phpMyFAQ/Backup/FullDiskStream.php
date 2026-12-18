<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

/**
 * A stream wrapper for a disk that fills up: it accepts $capacity bytes, then writes nothing.
 */
final class FullDiskStream
{
    public const string PROTOCOL = 'pmf-full-disk';

    public static int $capacity = 0;

    public static bool $flushFails = false;

    /** @var resource|null set by PHP */
    public $context;

    private int $written = 0;

    public static function register(int $capacity, bool $flushFails = false): void
    {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$capacity = $capacity;
        self::$flushFails = $flushFails;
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

    public function stream_write(string $data): int
    {
        $accepted = max(0, min(strlen($data), self::$capacity - $this->written));
        $this->written += $accepted;

        return $accepted;
    }

    public function stream_flush(): bool
    {
        return !self::$flushFails;
    }

    public function stream_close(): void {}
}
