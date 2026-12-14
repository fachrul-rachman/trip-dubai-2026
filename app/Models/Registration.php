<?php

namespace App\Models;

use App\Domain\Registration\Position;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $reference
 * @property string $agency_code
 * @property string $owner_name
 * @property Position $position
 * @property string $whatsapp_contact
 * @property int $reward_allocation
 * @property int $payable_total
 * @property array<string, mixed> $quote
 * @property string|null $bank_account
 * @property string|null $transfer_sender_name
 * @property bool $active
 */
#[Hidden(['owner_name', 'whatsapp_contact', 'bank_account', 'transfer_sender_name', 'submission_token_digest', 'cancellation_reason'])]
final class Registration extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position' => Position::class,
            'owner_name' => 'encrypted',
            'whatsapp_contact' => 'encrypted',
            'bank_account' => 'encrypted',
            'transfer_sender_name' => 'encrypted',
            'quote' => 'array',
            'active' => 'boolean',
            'cancelled_at' => 'immutable_datetime',
            'cancellation_reason' => 'encrypted',
        ];
    }
}
