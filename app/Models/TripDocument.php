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
 */
#[Hidden(['object_key'])]
final class TripDocument extends Model
{
    protected $table = 'documents';

    protected $dateFormat = 'Y-m-d H:i:sP';
}
