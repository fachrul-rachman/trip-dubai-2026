<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Fillable(['admin_id', 'expires_at', 'revoked_at'])]
final class RegistrationExportGrant extends Model
{
    protected $dateFormat = 'Y-m-d H:i:sP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function filename(): string
    {
        return 'pendaftaran-amg-'.$this->created_at->setTimezone('Asia/Jakarta')->format('Y-m-d').'-'.$this->getKey().'.xlsx';
    }

    public function available(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
