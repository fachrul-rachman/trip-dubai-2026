<?php

namespace App\Domain\Admin;

final class AdminPhone
{
    public static function normalize(string $value): ?string
    {
        $phone = str_replace([' ', '-', '(', ')'], '', trim($value));

        if (str_starts_with($phone, '0')) {
            $phone = '+62'.substr($phone, 1);
        } elseif (str_starts_with($phone, '62')) {
            $phone = '+'.$phone;
        }

        return preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone) === 1 ? $phone : null;
    }
}
