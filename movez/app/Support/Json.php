<?php
declare(strict_types=1);

namespace App\Support;

/**
 * JSON encoding for data that must not be lost: it throws instead of
 * returning false (which a cast would turn into an empty file), and replaces
 * stray invalid UTF-8 rather than rejecting a whole bundle because of it.
 */
final class Json
{
    public static function encode(mixed $data, bool $pretty = false): string
    {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | ($pretty ? JSON_PRETTY_PRINT : 0),
        );
    }
}
