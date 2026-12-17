<?php

use App\Domain\Admin\RewardImport;
use App\Models\Admin;
use App\Models\ProgramSetting;
use App\Models\RewardEligibility;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->useTripPostgres();
});

function adminFoundationAccount(): Admin
{
    return Admin::query()->create(['phone' => '+6280000000000', 'password' => 'SyntheticPassword123!']);
}

/** @param list<list<int|string>> $rows */
function adminRewardWorkbook(array $rows): UploadedFile
{
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([['Kode AZHR', 'Nama pemilik', 'Posisi', 'Jatah reward'], ...$rows]);
    $file = tmpfile();

    try {
        new Xlsx($book)->save(stream_get_meta_data($file)['uri']);

        return UploadedFile::fake()->createWithContent('synthetic-reward.xlsx', stream_get_contents($file));
    } finally {
        fclose($file);
        $book->disconnectWorksheets();
    }
}

test('creates an admin through the private prompt and refuses duplicate accounts', function () {
    $command = fn () => $this->artisan('admin:create')
        ->expectsQuestion('Phone number', '0800 0000 0000')
        ->expectsQuestion('Password (at least 12 characters)', 'SyntheticPassword123!')
        ->expectsQuestion('Confirm password', 'SyntheticPassword123!');

    $command()->expectsOutput('Admin account created.')->assertSuccessful()->run();
    $admin = Admin::query()->sole();
    expect($admin->phone)->toBe('+6280000000000')
        ->and(Hash::check('SyntheticPassword123!', $admin->password))->toBeTrue();

    $command()->expectsOutput('An admin already uses that phone number.')->assertFailed()->run();
    // PostgreSQL marks the surrounding transaction aborted after the duplicate insert.
});

test('protects admin pages and authenticates only the admin guard with a normalized phone', function () {
    $admin = adminFoundationAccount();
    $this->get(route('admin.settings.edit'))->assertRedirect(route('admin.login'));
    $this->get(route('admin.rewards.template'))->assertRedirect(route('admin.login'));
    $this->actingAs(User::factory()->make(['id' => 91000]), 'web');
    $this->get(route('admin.rewards.index'))->assertRedirect(route('admin.login'));

    $this->post(route('admin.login.store'), ['phone' => '0800 0000 0000', 'password' => 'WrongPassword'])
        ->assertSessionHasErrors('phone');
    $this->assertGuest('admin');

    $this->post(route('admin.login.store'), ['phone' => '0800 0000 0000', 'password' => 'SyntheticPassword123!'])
        ->assertRedirect();
    $this->assertAuthenticatedAs($admin, 'admin');
    $this->get(route('admin.dashboard'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/dashboard'))
        ->assertHeader('Cache-Control', 'no-store, private');

    $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
    $this->assertGuest('admin');
});

test('limits repeated attempts for the same phone from the same address', function () {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post(route('admin.login.store'), ['phone' => '080000000000', 'password' => 'WrongPassword'])->assertStatus(302);
    }

    $this->post(route('admin.login.store'), ['phone' => '+62 80000000000', 'password' => 'WrongPassword'])
        ->assertStatus(303)->assertHeader('Retry-After');
});

test('saves audited Jakarta settings and keeps the existing payment snapshot', function () {
    $this->actingAs(adminFoundationAccount(), 'admin');
    $draft = DB::table('registration_drafts')->insertGetId([
        'agency_code' => 'AZHR0100',
        'token_digest' => str_repeat('a', 64),
        'expires_at' => now()->addDay(),
        'payment_locked_at' => now(),
        'locked_quote' => '{"total":25000000}',
        'locked_bank_account' => 'synthetic-snapshot',
    ]);
    $settings = [
        'opens_at' => '2027-01-01T09:00',
        'closes_at' => '2027-01-02T09:00',
        'dubai_price' => '26000000',
        'umrah_extension_price' => '35000000',
        'reward_subsidy' => '25000000',
        'bank_name' => 'Synthetic Bank',
        'bank_account' => '000123456',
        'bank_holder' => 'Synthetic Account',
        'support_contact' => 'help@example.invalid',
    ];

    $this->from(route('admin.dashboard'))->put(route('admin.settings.update'), [...$settings, 'reward_subsidy' => '-1'])
        ->assertRedirect(route('admin.settings.edit'))->assertSessionHasErrors('reward_subsidy');
    $this->assertDatabaseCount('audit_events', 0);

    $this->put(route('admin.settings.update'), $settings)->assertRedirect(route('admin.settings.edit'));
    expect(ProgramSetting::query()->sole()->bank_account)->toBe('000123456')
        ->and(DB::table('program_settings')->value('bank_account'))->not->toBe('000123456')
        ->and(DB::table('program_settings')->selectRaw("opens_at AT TIME ZONE 'UTC' AS utc")->value('utc'))->toBe('2027-01-01 02:00:00')
        ->and(DB::table('registration_drafts')->where('id', $draft)->value('locked_bank_account'))->toBe('synthetic-snapshot');
    $this->get(route('admin.settings.edit'))->assertInertia(fn (Assert $page) => $page->component('admin/settings')
        ->where('settings.opens_at', '2027-01-01T09:00'));
    $this->getJson('/daftar/status')->assertJsonPath('prices.reward', ['dubai' => 1000000, 'dubai_umrah' => 10000000])
        ->assertJsonPath('prices.self_funded', ['dubai' => 26000000, 'dubai_umrah' => 35000000]);
    $this->assertDatabaseHas('audit_events', ['action' => 'program_settings.updated']);
    expect(DB::table('audit_events')->value('details'))->not->toContain('000123456');
});

test('downloads the XLSX template and imports new reward data only after confirmation', function () {
    $this->actingAs(adminFoundationAccount(), 'admin');
    $download = $this->get(route('admin.rewards.template'))->assertDownload('templat-data-reward.xlsx');
    expect($download->streamedContent())->toStartWith('PK');

    $workbook = adminRewardWorkbook([[' azhr0101 ', 'Synthetic Owner', 'md', 2]]);
    $this->post(route('admin.rewards.preview'), ['workbook' => $workbook])->assertRedirect(route('admin.rewards.index'));
    $this->assertDatabaseCount('reward_eligibilities', 0);
    $page = $this->get(route('admin.rewards.index'))->assertInertia(fn (Assert $page) => $page->component('admin/rewards')
        ->where('preview.rows.0.status', 'add')->where('preview.rows.0.data.agency_code', 'AZHR0101'));
    $token = $page->inertiaProps('preview.token');

    $this->post(route('admin.rewards.commit'), ['preview_token' => str_repeat('x', 40), 'confirm_updates' => false])
        ->assertSessionHasErrors('preview_token');
    $this->assertDatabaseCount('reward_eligibilities', 0);

    $this->post(route('admin.rewards.commit'), ['preview_token' => $token, 'confirm_updates' => false])
        ->assertRedirect(route('admin.rewards.index'));
    $this->assertDatabaseHas('reward_eligibilities', ['agency_code' => 'AZHR0101', 'allocation' => 2]);
    $this->assertDatabaseHas('audit_events', ['action' => 'reward.add']);
    $this->get(route('admin.rewards.index', ['search' => 'synthetic']))
        ->assertInertia(fn (Assert $page) => $page->has('rewards.data', 1)->where('preview', null));
});

test('adds a numeric reward code manually with its leading zeros and rejects duplicates', function () {
    $this->actingAs(adminFoundationAccount(), 'admin');
    $payload = ['suffix' => '000041', 'owner_name' => 'Synthetic Manual Owner', 'position' => 'MD', 'allocation' => '2'];

    $this->post(route('admin.rewards.store'), [...$payload, 'suffix' => '00A41'])->assertSessionHasErrors('suffix');
    $this->assertDatabaseCount('reward_eligibilities', 0);
    $this->post(route('admin.rewards.store'), $payload)->assertRedirect(route('admin.rewards.index'));
    $this->assertDatabaseHas('reward_eligibilities', ['agency_code' => 'AZHR000041', 'allocation' => 2]);
    $this->assertDatabaseHas('audit_events', ['action' => 'reward.add']);
    $this->post(route('admin.rewards.store'), [...$payload, 'allocation' => '4'])->assertSessionHasErrors('suffix');
    $this->assertDatabaseHas('reward_eligibilities', ['agency_code' => 'AZHR000041', 'allocation' => 2]);
});

test('edits a reward manually and rejects duplicate codes and stale changes', function () {
    $reward = RewardEligibility::query()->create(['agency_code' => 'AZHR000071', 'owner_name' => 'Synthetic Before Edit', 'position' => 'MD', 'allocation' => 1]);
    RewardEligibility::query()->create(['agency_code' => 'AZHR000072', 'owner_name' => 'Another Synthetic Owner', 'position' => 'RD', 'allocation' => 1]);
    $url = route('admin.rewards.update', $reward);
    $payload = ['suffix' => 'AZHR000073', 'owner_name' => 'Synthetic After Edit', 'position' => 'BDD', 'allocation' => '3', 'revision' => RewardImport::revision($reward)];
    $this->patch($url, $payload)->assertRedirect(route('admin.login'));

    $this->actingAs(adminFoundationAccount(), 'admin')->from(route('admin.dashboard'));
    $this->patch($url, [...$payload, 'suffix' => '000072'])->assertRedirect(route('admin.rewards.index'))->assertSessionHasErrors('revision');
    $this->patch($url, [...$payload, 'allocation' => '0'])->assertSessionHasErrors('allocation');
    $this->patch($url.'?search=Synthetic', $payload)->assertRedirect(route('admin.rewards.index', ['search' => 'Synthetic']));
    $this->assertDatabaseHas('reward_eligibilities', ['id' => $reward->id, 'agency_code' => 'AZHR000073', 'owner_name' => 'Synthetic After Edit', 'position' => 'BDD', 'allocation' => 3]);
    $this->assertDatabaseHas('audit_events', ['action' => 'reward.update', 'subject_id' => $reward->id]);
    $this->patch($url, [...$payload, 'owner_name' => 'Synthetic Stale Edit'])->assertSessionHasErrors('revision');
    expect($reward->fresh()->owner_name)->toBe('Synthetic After Edit');
    $this->assertDatabaseCount('reward_eligibilities', 2);
    $this->assertDatabaseCount('audit_events', 1);
});

test('protects payment drafts and submitted rewards when editing either the original or new agency code', function () {
    $this->actingAs(adminFoundationAccount(), 'admin')->from(route('admin.rewards.index'));
    $reward = RewardEligibility::query()->create(['agency_code' => 'AZHR000074', 'owner_name' => 'Synthetic Protected Reward', 'position' => 'MD', 'allocation' => 2]);
    $other = RewardEligibility::query()->create(['agency_code' => 'AZHR000075', 'owner_name' => 'Synthetic Other Reward', 'position' => 'MD', 'allocation' => 1]);
    DB::table('registration_drafts')->insert([
        'agency_code' => $reward->agency_code, 'token_digest' => str_repeat('c', 64), 'expires_at' => now()->addDay(),
        'payment_locked_at' => now(), 'locked_quote' => '{}', 'locked_bank_account' => 'synthetic',
    ]);

    $payload = ['suffix' => '000076', 'owner_name' => 'Synthetic Changed Reward', 'position' => 'MD', 'allocation' => 1];
    $this->patch(route('admin.rewards.update', $reward), [...$payload, 'revision' => RewardImport::revision($reward)])
        ->assertSessionHasErrors('revision');
    $this->patch(route('admin.rewards.update', $other), [...$payload, 'suffix' => '000074', 'revision' => RewardImport::revision($other)])
        ->assertSessionHasErrors('revision');
    DB::table('registrations')->insert([
        'reference' => 'AMG-TEST76', 'agency_code' => $other->agency_code, 'reward_eligibility_id' => $other->id,
        'submission_token_digest' => str_repeat('d', 64), 'owner_name' => 'synthetic', 'position' => 'MD',
        'whatsapp_contact' => 'synthetic', 'reward_allocation' => 1, 'payable_total' => 0, 'quote' => '{"total":0}',
    ]);
    $this->patch(route('admin.rewards.update', $other), [...$payload, 'revision' => RewardImport::revision($other)])
        ->assertSessionHasErrors('revision');
    expect($reward->fresh()->allocation)->toBe(2)->and($other->fresh()->agency_code)->toBe('AZHR000075');
    $this->assertDatabaseCount('audit_events', 0);
});

test('marks malformed rows, workbook formulas, duplicate codes and locked drafts in the preview', function () {
    $this->actingAs(adminFoundationAccount(), 'admin');
    DB::table('registration_drafts')->insert([
        'agency_code' => 'AZHR0100', 'token_digest' => str_repeat('b', 64), 'expires_at' => now()->addDay(),
        'payment_locked_at' => now(), 'locked_quote' => '{}', 'locked_bank_account' => 'synthetic',
    ]);
    $workbook = adminRewardWorkbook([
        ['AZHR0102', 'Synthetic Owner', 'MD', 2],
        ['azhr0102', 'Synthetic Owner', 'MD', 2],
        ['UNKNOWN', '', 'OTHER', -1],
        ['AZHR0100', 'Synthetic Owner', 'MD', 2],
        ['AZHR0103', 'Synthetic Owner', 'MD', '=1+1'],
    ]);
    $this->post(route('admin.rewards.preview'), ['workbook' => $workbook])->assertRedirect();
    $page = $this->get(route('admin.rewards.index'))->assertInertia(fn (Assert $page) => $page
        ->where('preview.rows.0.errors.0', 'Kode AZHR muncul lebih dari satu kali di berkas.')
        ->where('preview.rows.1.status', 'invalid')->has('preview.rows.2.errors', 4)
        ->where('preview.rows.3.errors.0', 'Kode terhubung ke draf pembayaran atau pendaftaran yang sudah dikirim.')
        ->where('preview.rows.4.status', 'invalid'));

    $this->post(route('admin.rewards.commit'), ['preview_token' => $page->inertiaProps('preview.token'), 'confirm_updates' => true])
        ->assertSessionHasErrors('preview_token');
    $this->assertDatabaseCount('reward_eligibilities', 0);
});

test('requires approval of updates and rejects a stale preview without saving the other rows', function () {
    $this->actingAs(adminFoundationAccount(), 'admin');
    $reward = RewardEligibility::query()->create(['agency_code' => 'AZHR0104', 'owner_name' => 'Before', 'position' => 'MD', 'allocation' => 1]);
    $workbook = fn () => adminRewardWorkbook([['AZHR0104', 'After', 'RD', 2], ['AZHR0105', 'Second', 'MP', 1]]);
    $this->post(route('admin.rewards.preview'), ['workbook' => $workbook()])->assertRedirect();
    $page = $this->get(route('admin.rewards.index'))->assertInertia(fn (Assert $page) => $page
        ->where('preview.rows.0.status', 'update')->where('preview.rows.0.previous.owner_name', 'Before'));
    $token = $page->inertiaProps('preview.token');

    $this->post(route('admin.rewards.commit'), ['preview_token' => $token, 'confirm_updates' => false])->assertSessionHasErrors('preview_token');
    expect($reward->fresh()->owner_name)->toBe('Before');

    $reward->update(['owner_name' => 'Changed Independently']);
    $this->post(route('admin.rewards.commit'), ['preview_token' => $token, 'confirm_updates' => true])->assertSessionHasErrors('preview_token');
    $this->assertDatabaseCount('reward_eligibilities', 1);

    $this->post(route('admin.rewards.preview'), ['workbook' => $workbook()])->assertRedirect();
    $latest = $this->get(route('admin.rewards.index'))->inertiaProps('preview.token');
    $this->post(route('admin.rewards.commit'), ['preview_token' => $latest, 'confirm_updates' => true])->assertRedirect();
    $this->assertDatabaseCount('reward_eligibilities', 2);
    expect($reward->fresh()->owner_name)->toBe('After');
    $this->assertDatabaseHas('audit_events', ['action' => 'reward.update']);
});
