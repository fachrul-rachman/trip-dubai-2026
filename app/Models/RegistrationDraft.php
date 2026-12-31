<?php

namespace App\Models;

use App\Domain\Registration\Position;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $token_digest
 * @property string $agency_code
 * @property string|null $owner_name
 * @property int|null $reward_eligibility_id
 * @property int $reward_allocation
 * @property Position|null $position
 * @property string|null $whatsapp_contact
 * @property int $cursor
 * @property string $step
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $privacy_accepted_at
 * @property CarbonImmutable|null $payment_locked_at
 * @property CarbonImmutable|null $payment_hold_at
 * @property string|null $payment_reference
 * @property CarbonImmutable|null $exception_until
 * @property int|null $exception_admin_id
 * @property array<string, mixed>|null $locked_quote
 * @property string|null $locked_bank_account
 * @property string|null $transfer_sender_name
 * @property string|null $transfer_date
 * @property array<int, string|null>|null $previous_transfer_dates
 * @property int|null $amends_registration_id
 * @property int $original_count
 * @property string|null $original_digest
 */
#[Hidden(['token_digest', 'owner_name', 'whatsapp_contact', 'locked_bank_account', 'transfer_sender_name', 'original_digest'])]
final class RegistrationDraft extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position' => Position::class,
            'whatsapp_contact' => 'encrypted',
            'owner_name' => 'encrypted',
            'locked_bank_account' => 'encrypted',
            'transfer_sender_name' => 'encrypted',
            'previous_transfer_dates' => 'array',
            'locked_quote' => 'array',
            'expires_at' => 'immutable_datetime',
            'payment_locked_at' => 'immutable_datetime',
            'payment_hold_at' => 'immutable_datetime',
            'exception_until' => 'immutable_datetime',
            'privacy_accepted_at' => 'immutable_datetime',
        ];
    }
}
