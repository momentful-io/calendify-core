<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Paging;

use Calendify\Core\Api\Exception\InvalidInput;

/** Lossless nonnegative IEEE score ordering (including native positive infinity) for signed cursors; this does not rescore a native match. */
final class NativeScore
{
    public static function key(float $score): string
    {
        if (is_nan($score) || $score < 0) {
            throw new InvalidInput('search.invalid_native_rank');
        }

        return 'native/2:' . bin2hex(pack('E', $score));
    }

    public static function value(string $key): float
    {
        if (!preg_match('/\Anative\/2:[a-f0-9]{16}\z/', $key)) {
            throw new InvalidInput('cursor.invalid');
        }
        $bytes = hex2bin(substr($key, 9));
        $value = false === $bytes ? false : unpack('Escore', $bytes);
        if (false === $value || is_nan($value['score']) || $value['score'] < 0) {
            throw new InvalidInput('cursor.invalid');
        }

        return $value['score'];
    }
}
