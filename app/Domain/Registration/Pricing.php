<?php

namespace App\Domain\Registration;

use InvalidArgumentException;
use OverflowException;

final readonly class Pricing
{
    public function __construct(
        private int $dubaiPrice,
        private int $umrahExtensionPrice,
        private int $rewardUmrahPrice,
    ) {
        if ($dubaiPrice < 0 || $umrahExtensionPrice < $dubaiPrice || $rewardUmrahPrice < 0 || $rewardUmrahPrice > $umrahExtensionPrice) {
            throw new InvalidArgumentException('Invalid program prices.');
        }
    }

    public function payable(Trip $trip, bool $reward): int
    {
        return match ($trip) {
            Trip::Dubai => $reward ? 0 : $this->dubaiPrice,
            Trip::DubaiUmrah => $reward ? $this->rewardUmrahPrice : $this->umrahExtensionPrice,
        };
    }

    /**
     * Reward slots come first. The reward allocation must come from the eligibility record.
     *
     * @param  array<array-key, Trip>  $trips  Consecutive slots starting at index zero.
     * @return array{participants: list<array{slot: int, category: string, trip: string, full_price: int, subsidy: int, payable: int}>, total: int}
     */
    public function quote(array $trips, int $rewardAllocation): array
    {
        if ($trips === [] || ! array_is_list($trips) || $rewardAllocation < 0 || $rewardAllocation > count($trips)) {
            throw new InvalidArgumentException('Invalid participant allocation.');
        }

        $participants = [];
        $total = 0;

        foreach ($trips as $index => $trip) {
            $reward = $index < $rewardAllocation;
            $fullPrice = $this->payable($trip, reward: false);
            $payable = $this->payable($trip, $reward);
            $subsidy = $fullPrice - $payable;

            if ($payable > PHP_INT_MAX - $total) {
                throw new OverflowException('The quote total exceeds the supported amount.');
            }

            $participants[] = [
                'slot' => $index + 1,
                'category' => $reward ? 'reward' : 'self_funded',
                'trip' => $trip->value,
                'full_price' => $fullPrice,
                'subsidy' => $subsidy,
                'payable' => $payable,
            ];
            $total += $payable;
        }

        return ['participants' => $participants, 'total' => $total];
    }
}
