<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

/**
 * A stream target that accepts only the first $budget bytes (a full disk, a broken connection): the export must never
 * report such a target as a completely produced file.
 */
final class ShortWriteStream
{
    public const string PROTOCOL = 'mi-short-write';

    public static int $budget = 0;
    public static int $written = 0;

    /** @var resource|null set by PHP for stream wrappers */
    public $context;

    public static function register(): void
    {
        if (!\in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }
        self::$written = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$written = 0;

        return true;
    }

    public function stream_write(string $data): int
    {
        $accepted = min(\strlen($data), max(0, self::$budget - self::$written));
        self::$written += $accepted;

        return $accepted;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }
}
