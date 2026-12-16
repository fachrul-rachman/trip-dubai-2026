<?php

namespace App\Models;

use App\Domain\Registration\Identity;
use App\Domain\Registration\Trip;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * @property int $slot
 * @property string $category
 * @property Trip|null $trip
 * @property array<string, string>|null $draft_input
 * @property string|null $name
 * @property string|null $nik
 * @property string|null $kk_number
 * @property string|null $passport_number
 * @property string|null $gender
 * @property int|null $registration_draft_id
 * @property int|null $registration_id
 */
#[Fillable(['trip', 'name', 'nik', 'kk_number', 'passport_number', 'gender'])]
#[Hidden(['name', 'nik', 'nik_index', 'kk_number', 'passport_number', 'passport_index', 'gender', 'draft_input'])]
final class Participant extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'name' => 'encrypted',
            'gender' => 'encrypted',
            'draft_input' => 'encrypted:array',
            'registration_active' => 'boolean',
            'trip' => Trip::class,
        ];
    }

    /** @return Attribute<?string, ?string> */
    protected function nik(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Crypt::decryptString($value),
            set: function (?string $value): array {
                $number = $value === null ? null : Identity::civilNumber($value);

                return [
                    'nik' => $number === null ? null : Crypt::encryptString($number),
                    'nik_index' => $number === null ? null : Identity::blindIndex('nik', $number),
                ];
            },
        );
    }

    /** @return Attribute<?string, ?string> */
    protected function kkNumber(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Crypt::decryptString($value),
            set: fn (?string $value) => $value === null ? null : Crypt::encryptString(Identity::civilNumber($value)),
        );
    }

    /** @return Attribute<?string, ?string> */
    protected function passportNumber(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Crypt::decryptString($value),
            set: function (?string $value): array {
                $number = $value === null ? null : Identity::passport($value);

                return [
                    'passport_number' => $number === null ? null : Crypt::encryptString($number),
                    'passport_index' => $number === null ? null : Identity::blindIndex('passport', $number),
                ];
            },
        );
    }
}
