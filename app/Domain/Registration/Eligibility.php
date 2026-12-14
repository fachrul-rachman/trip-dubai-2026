<?php

namespace App\Domain\Registration;

use App\Models\Registration;
use App\Models\RewardEligibility;

final class Eligibility
{
    /** @return array{status: 'already_registered'|'self_funded_confirmation'|'reward', reward: RewardEligibility|null} */
    public function lookup(string $fullCode): array
    {
        $code = AgencyCode::fromFullCode($fullCode);

        if (Registration::query()->where('agency_code', $code)->where('active', true)->exists()) {
            return ['status' => 'already_registered', 'reward' => null];
        }

        $reward = RewardEligibility::query()->where('agency_code', $code)->first();

        return [
            'status' => $reward === null ? 'self_funded_confirmation' : 'reward',
            'reward' => $reward,
        ];
    }
}
