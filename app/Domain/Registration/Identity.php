<?php

namespace App\Domain\Registration;

use InvalidArgumentException;
use LogicException;

final class Identity
{
    public static function civilNumber(string $number): string
    {
        $number = trim($number, " \t\r\n");

        if (preg_match('/\A[0-9]{16}\z/', $number) !== 1) {
            throw new InvalidArgumentException('Expected a 16-digit identity number.');
        }

        return $number;
    }

    public static function passport(string $number): string
    {
        $number = strtoupper(trim($number, " \t\r\n"));

        if (preg_match('/\A[A-Z0-9]{1,32}\z/', $number) !== 1) {
            throw new InvalidArgumentException('Invalid passport number.');
        }

        return $number;
    }

    public static function blindIndex(string $field, string $normalized): string
    {
        $configuredKey = config('trip.identity_index_key');
        $key = is_string($configuredKey) ? base64_decode($configuredKey, true) : false;

        if ($key === false || strlen($key) !== 32) {
            throw new LogicException('TRIP_IDENTITY_INDEX_KEY must contain 32 base64-encoded random bytes.');
        }

        return hash_hmac('sha256', $field.':'.$normalized, $key);
    }
}
