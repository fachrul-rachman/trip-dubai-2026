<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $type
 * @property string $object_key
 * @property int $version
 * @property string $ai_status
 * @property string|null $correction_message
 * @property int|null $participant_id
 * @property int|null $registration_draft_id
 * @property int|null $registration_id
 * @property int|null $payment_amount
 * @property string|null $payment_account
 * @property string|null $payment_sender
 * @property string|null $transfer_date
 */
#[Hidden(['object_key', 'payment_account', 'payment_sender'])]
final class TripDocument extends Model
{
    protected $table = 'documents';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['payment_account' => 'encrypted', 'payment_sender' => 'encrypted'];
    }
}
