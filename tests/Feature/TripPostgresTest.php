<?php

use App\Domain\Registration\Eligibility;
use App\Domain\Registration\Position;
use App\Domain\Registration\Trip;
use App\Models\Participant;
use App\Models\ProgramSetting;
use App\Models\Registration;
use App\Models\RewardEligibility;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useTripPostgres();
});

function tripRegistration(string $code, ?string $connection = null): Registration
{
    $registration = new Registration;
    $registration->setConnection($connection);
    $registration->forceFill([
        'reference' => (string) Str::uuid(),
        'submission_token_digest' => hash('sha256', Str::random(64)),
        'agency_code' => $code,
        'owner_name' => 'Synthetic Registration Owner',
        'position' => Position::MD,
        'whatsapp_contact' => '00000000000',
        'reward_allocation' => 0,
        'payable_total' => 25_000_000,
        'quote' => ['total' => 25_000_000],
        'bank_account' => '000123',
    ])->saveOrFail();

    return $registration;
}

function tripParticipant(Registration $registration, int $slot, string $nik, string $passport): Participant
{
    $participant = new Participant([
        'name' => 'Synthetic Participant',
        'trip' => Trip::Dubai,
        'nik' => $nik,
        'kk_number' => '0000000000000042',
        'passport_number' => $passport,
    ]);
    $participant->setConnection($registration->getConnectionName());
    $participant->forceFill([
        'registration_id' => $registration->getKey(),
        'registration_active' => true,
        'slot' => $slot,
        'category' => 'self_funded',
    ]);
    $participant->saveOrFail();

    return $participant;
}

test('uses database pricing and returns public-safe eligibility outcomes', function () {
    $settings = ProgramSetting::query()->findOrFail(1);
    expect($settings->pricing()->quote([Trip::DubaiUmrah], 1)['total'])->toBe(10_500_000);

    RewardEligibility::query()->create([
        'agency_code' => ' azhr0001 ',
        'owner_name' => 'Synthetic Reward Owner',
        'position' => Position::MD,
        'allocation' => 2,
    ]);

    $eligibility = new Eligibility;
    $reward = $eligibility->lookup('azhr0001');
    expect($reward['status'])->toBe('reward')
        ->and($reward['reward']->allocation)->toBe(2)
        ->and($eligibility->lookup('AZHR0002'))->toBe(['status' => 'self_funded_confirmation', 'reward' => null]);

    tripRegistration('AZHR0001');
    expect($eligibility->lookup(' AZHR0001 '))->toBe(['status' => 'already_registered', 'reward' => null]);
});

test('encrypts identities and hides them from participant serialization', function () {
    $registration = tripRegistration('AZHR0003');
    $first = tripParticipant($registration, 1, '0000000000000001', ' 00ab0001 ')->fresh();
    $second = tripParticipant($registration, 2, '0000000000000002', '00AB0002')->fresh();
    $raw = DB::table('participants')->where('id', $first->getKey())->first();

    expect($first->nik)->toBe('0000000000000001')
        ->and($first->passport_number)->toBe('00AB0001')
        ->and($first->kk_number)->toBe($second->kk_number)
        ->and($raw->nik)->not->toBe($first->nik)
        ->and($raw->passport_number)->not->toBe($first->passport_number)
        ->and($raw->kk_number)->not->toBe($first->kk_number)
        ->and($raw->nik_index)->toHaveLength(64)
        ->and(array_intersect(['nik', 'nik_index', 'kk_number', 'passport_number', 'passport_index'], array_keys($first->toArray())))
        ->toBe([]);

    config(['trip.identity_index_key' => null]);
    expect(fn () => $first->fill(['nik' => '0000000000000003']))->toThrow(LogicException::class);
});

test('rejects active code and participant duplicates and releases them on cancellation', function () {
    $original = tripRegistration('AZHR0004');
    $participant = tripParticipant($original, 1, '0000000000000001', '00AB0001');

    expect(fn () => DB::transaction(fn () => tripRegistration('AZHR0004')))->toThrow(QueryException::class, 'registrations_active_agency_unique')
        ->and(fn () => DB::transaction(fn () => tripParticipant($original, 2, '0000000000000001', '00AB0002')))
        ->toThrow(QueryException::class, 'participants_active_nik_unique');

    expect(fn () => DB::transaction(function (): void {
        $other = tripRegistration('AZHR0005');
        tripParticipant($other, 1, '0000000000000002', '00ab0001');
    }))
        ->toThrow(QueryException::class, 'participants_active_passport_unique');
    expect(Registration::query()->where('agency_code', 'AZHR0005')->exists())->toBeFalse();

    $admin = DB::table('admins')->insertGetId(['phone' => '00000000000', 'password' => 'synthetic-fixture']);
    DB::transaction(function () use ($original, $participant, $admin): void {
        $original->forceFill([
            'active' => false,
            'cancelled_at' => now(),
            'cancelled_by' => $admin,
            'cancellation_reason' => 'Synthetic cancellation',
        ])->saveOrFail();

        expect($participant->fresh()->registration_active)->toBeFalse();
        $replacement = tripRegistration('AZHR0004');
        tripParticipant($replacement, 1, '0000000000000001', '00AB0001');
    });

    expect(Registration::query()->where('agency_code', 'AZHR0004')->count())->toBe(2)
        ->and($participant->fresh()->nik)->toBe('0000000000000001');
});

test('blocks concurrent use of the same active participant identity', function (string $nik, string $passport) {
    $original = tripRegistration('AZHR0006');
    tripParticipant($original, 1, '0000000000000001', '00AB0001');
    $competitor = DB::connection('trip_competitor');

    try {
        $competitor->transaction(function () use ($competitor, $nik, $passport): void {
            $competitor->statement("SET LOCAL lock_timeout = '250ms'");
            $other = tripRegistration('AZHR0007', 'trip_competitor');
            tripParticipant($other, 1, $nik, $passport);
        });
        $this->fail('The second connection did not wait for the active identity reservation.');
    } catch (QueryException $exception) {
        expect($exception->errorInfo[0])->toBe('55P03');
    }
})->with([
    'matching NIK' => ['0000000000000001', '00AB0002'],
    'matching passport' => ['0000000000000002', '00AB0001'],
]);

test('blocks a second connection from inserting the same active code during an open transaction', function () {
    $original = tripRegistration('AZHR0006');
    $competingRow = $original->getAttributes();
    unset($competingRow['id']);
    $competingRow['reference'] = (string) Str::uuid();
    $competingRow['submission_token_digest'] = hash('sha256', Str::random(64));
    $competitor = DB::connection('trip_competitor');

    try {
        $competitor->transaction(function () use ($competitor, $competingRow): void {
            $competitor->statement("SET LOCAL lock_timeout = '250ms'");
            $competitor->table('registrations')->insert($competingRow);
        });
        $this->fail('The second connection did not wait for the first registration transaction.');
    } catch (QueryException $exception) {
        expect($exception->errorInfo[0])->toBe('55P03');
    }
});
