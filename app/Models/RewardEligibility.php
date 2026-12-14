<?php

namespace App\Models;

use App\Domain\Registration\AgencyCode;
use App\Domain\Registration\Position;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $agency_code
 * @property string $owner_name
 * @property Position $position
 * @property int $allocation
 */
#[Fillable(['agency_code', 'owner_name', 'position', 'allocation'])]
final class RewardEligibility extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => Position::class, 'allocation' => 'integer'];
    }

    /** @return Attribute<never, string> */
    protected function agencyCode(): Attribute
    {
        return Attribute::make(set: AgencyCode::fromFullCode(...));
    }
}
