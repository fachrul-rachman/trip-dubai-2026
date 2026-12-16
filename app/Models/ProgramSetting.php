<?php

namespace App\Models;

use App\Domain\Registration\Pricing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $dubai_price
 * @property int $umrah_extension_price
 * @property int $reward_umrah_price
 * @property CarbonImmutable|null $opens_at
 * @property CarbonImmutable|null $closes_at
 * @property string|null $bank_name
 * @property string|null $bank_account
 * @property string|null $bank_holder
 * @property string|null $support_contact
 */
#[Hidden(['bank_account'])]
final class ProgramSetting extends Model
{
    public $incrementing = false;

    // Include the offset so PostgreSQL does not interpret a timestamp in the connection's timezone.
    protected $dateFormat = 'Y-m-d H:i:sP';

    public function pricing(): Pricing
    {
        return new Pricing($this->dubai_price, $this->umrah_extension_price, $this->reward_umrah_price);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'dubai_price' => 'integer',
            'umrah_extension_price' => 'integer',
            'reward_subsidy' => 'integer',
            'reward_umrah_price' => 'integer',
            'bank_account' => 'encrypted',
        ];
    }
}
