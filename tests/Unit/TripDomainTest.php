<?php

use App\Domain\Registration\AgencyCode;
use App\Domain\Registration\Identity;
use App\Domain\Registration\Pricing;
use App\Domain\Registration\ProgramRules;
use App\Domain\Registration\Trip;

test('calculates all trip prices in integer rupiah', function (array $trips, int $allocation, int $total) {
    $quote = new Pricing(25_750_000, 35_500_000, 25_000_000)->quote($trips, $allocation);

    expect($quote['total'])->toBe($total);
})->with([
    'Dubai reward' => [[Trip::Dubai], 1, 750_000],
    'three Dubai rewards' => [[Trip::Dubai, Trip::Dubai, Trip::Dubai], 3, 2_250_000],
    'Umrah reward' => [[Trip::DubaiUmrah], 1, 10_500_000],
    'Dubai self funded' => [[Trip::Dubai], 0, 25_750_000],
    'Umrah self funded' => [[Trip::DubaiUmrah], 0, 35_500_000],
    'mixed' => [[Trip::DubaiUmrah, Trip::Dubai, Trip::DubaiUmrah, Trip::Dubai, Trip::DubaiUmrah], 3, 83_000_000],
]);

test('derives participant category and subsidy from the reward allocation', function () {
    $quote = new Pricing(25_750_000, 35_500_000, 25_000_000)->quote([Trip::Dubai, Trip::DubaiUmrah, Trip::DubaiUmrah], 2);

    expect($quote['participants'])->toBe([
        ['slot' => 1, 'category' => 'reward', 'trip' => 'dubai', 'full_price' => 25_750_000, 'subsidy' => 25_000_000, 'payable' => 750_000],
        ['slot' => 2, 'category' => 'reward', 'trip' => 'dubai_umrah', 'full_price' => 35_500_000, 'subsidy' => 25_000_000, 'payable' => 10_500_000],
        ['slot' => 3, 'category' => 'self_funded', 'trip' => 'dubai_umrah', 'full_price' => 35_500_000, 'subsidy' => 0, 'payable' => 35_500_000],
    ]);
});

test('rejects missing reward slots and quotes without participants', function (array $trips, int $allocation) {
    expect(fn () => new Pricing(25, 34, 25)->quote($trips, $allocation))->toThrow(InvalidArgumentException::class);
})->with([
    [[], 0],
    [[Trip::Dubai], 2],
    [[Trip::Dubai], -1],
    [[2 => Trip::Dubai], 0],
]);

test('rejects invalid settings and protects integer totals from overflow', function () {
    expect(fn () => new Pricing(25, 24, 25))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Pricing(25, 34, -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Pricing(-1, 34, -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Pricing(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX)->quote([Trip::Dubai, Trip::Dubai], 0))
        ->toThrow(OverflowException::class);
});

test('caps the applied subsidy at the price of each participant without reducing other participants charges', function () {
    $quote = new Pricing(25_750_000, 35_500_000, 30_000_000)->quote([Trip::Dubai, Trip::DubaiUmrah, Trip::Dubai], 2);
    expect($quote['participants'][0]['payable'])->toBe(0)
        ->and($quote['participants'][0]['subsidy'])->toBe(25_750_000)
        ->and($quote['participants'][1]['payable'])->toBe(5_500_000)
        ->and($quote['total'])->toBe(31_250_000);
});

test('normalizes agency and identity input while preserving leading zeros', function () {
    expect(AgencyCode::fromFullCode(' azhr0001 '))->toBe('AZHR0001')
        ->and(AgencyCode::fromSuffix(' 0001 '))->toBe('AZHR0001')
        ->and(AgencyCode::fromSuffix(' azhr 0001 '))->toBe('AZHR0001')
        ->and(fn () => AgencyCode::fromSuffix('AZHRAZHR0001'))->toThrow(InvalidArgumentException::class)
        ->and(Identity::civilNumber(' 0000000000000001 '))->toBe('0000000000000001')
        ->and(Identity::passport(' 00ab1234 '))->toBe('00AB1234')
        ->and(fn () => AgencyCode::fromFullCode('AZHR'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AgencyCode::fromFullCode('AZHR A'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Identity::civilNumber('12345'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Identity::passport('AB 123'))->toThrow(InvalidArgumentException::class);
});

test('creates WhatsApp links only for valid support phone numbers', function () {
    expect(ProgramRules::supportUrl('0812-3456-7890'))->toBe('https://wa.me/6281234567890')
        ->and(ProgramRules::supportUrl('+62 812 3456 7890'))->toBe('https://wa.me/6281234567890')
        ->and(ProgramRules::supportUrl('wa.me/6281234567890'))->toBe('https://wa.me/6281234567890')
        ->and(ProgramRules::supportUrl('help@example.invalid'))->toBeNull();
});
