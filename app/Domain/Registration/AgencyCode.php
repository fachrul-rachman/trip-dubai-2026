<?php

namespace App\Domain\Registration;

use InvalidArgumentException;

final class AgencyCode
{
    public static function fromFullCode(string $code): string
    {
        $code = strtoupper(trim($code, " \t\r\n"));

        if (preg_match('/\AAZHR[0-9]{1,251}\z/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid agency code.');
        }

        return $code;
    }

    public static function fromSuffix(string $suffix): string
    {
        $code = trim($suffix, " \t\r\n");
        if (strncasecmp($code, 'AZHR', 4) === 0) {
            $code = ltrim(substr($code, 4), " \t\r\n");
        }

        return self::fromFullCode('AZHR'.$code);
    }
}
