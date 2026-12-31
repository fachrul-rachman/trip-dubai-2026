<?php

use App\Domain\Admin\RewardImport;
use App\Domain\Registration\DraftAccess;
use App\Domain\Registration\Screening;
use App\Jobs\ScreenTripDocument;
use App\Models\Admin;
use App\Models\Participant;
use App\Models\ProgramSetting;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\RegistrationExportGrant;
use App\Models\RewardEligibility;
use App\Models\TripDocument;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

beforeEach(function () {
    $this->useTripPostgres();
    $this->withCredentials();
    Storage::fake('local');
    Bus::fake([ScreenTripDocument::class]);
    Http::preventStrayRequests();
    config([
        'trip.document_disk' => 'local', 'trip.openai_identity_approved' => false,
        'trip.turnstile_secret_key' => null, 'trip.turnstile_site_key' => null,
        'trip.participant_limit' => 10, 'trip.agency_suffix' => '[0-9]+',
    ]);
    ProgramSetting::query()->findOrFail(1)->forceFill([
        'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'bank_account' => '00000023',
        'bank_name' => 'Synthetic Bank', 'bank_holder' => 'Synthetic Account', 'support_contact' => 'help@example.invalid',
    ])->saveOrFail();
});

function createPublicDraft(TestCase $test, string $suffix, bool $reward = false, int $allocation = 1): string
{
    if ($reward) {
        RewardEligibility::query()->create(['agency_code' => 'AZHR'.$suffix, 'owner_name' => 'Synthetic Reward Owner', 'position' => 'MD', 'allocation' => $allocation]);
    }

    $result = $test->postJson('/daftar/draf', [
        'suffix' => $suffix, 'confirm_self_funded' => ! $reward,
        'confirmed_reward' => $reward ? ['owner' => 'Synthetic Reward Owner', 'position' => 'MD', 'allocation' => $allocation] : null,
    ])->assertCreated();
    $cookie = $result->getCookie(DraftAccess::COOKIE);
    expect($cookie->isHttpOnly())->toBeTrue()->and($cookie->getExpiresTime())->toBeGreaterThan(time());
    $test->withCookie(DraftAccess::COOKIE, $cookie->getValue());
    if (! $reward) {
        $test->patchJson('/daftar/peserta', ['count' => 1, 'position' => 'MP', 'confirm_removal' => false])->assertOk();
    }

    return $cookie->getValue();
}

function publicSlotInput(string $trip = 'dubai'): array
{
    return ['name' => 'Synthetic Owner', 'trip' => $trip, 'contact' => '080000000031',
        'nik' => '0000000000000031', 'kk_number' => '0000000000000042', 'passport_number' => '00ABC031', 'gender' => 'female'];
}

function uploadPublicPhoto(TestCase $test, int $slot, string $type): void
{
    $test->post("/daftar/dokumen/$slot/$type", ['image' => UploadedFile::fake()->image('synthetic.jpg', 300, 300)], ['Accept' => 'application/json'])->assertOk();
}

function completePublicSlot(TestCase $test, string $trip = 'dubai'): void
{
    $test->patchJson('/daftar/peserta/1', publicSlotInput($trip))->assertOk();
    $test->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
        uploadPublicPhoto($test, 1, $type);
    }
    $test->patchJson('/daftar/langkah', ['slot' => 1, 'step' => 'summary'])->assertOk();
}

function runDocumentCheck(TripDocument $document): void
{
    new ScreenTripDocument((int) $document->getKey(), $document->version)->handle(new Screening);
}

test('isolates drafts and photos by persistent browser token and resumes their saved progress', function () {
    $this->postJson('/daftar/kode', ['suffix' => '#'])->assertUnprocessable();
    $this->postJson('/daftar/kode', ['suffix' => '000031'])->assertOk()->assertJsonPath('status', 'self_funded_confirmation');
    $this->postJson('/daftar/draf', ['suffix' => '000031', 'confirm_self_funded' => false])->assertUnprocessable();
    $token = createPublicDraft($this, '000031');
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'nik' => '000'])->assertOk();
    $this->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    uploadPublicPhoto($this, 1, 'ktp');
    $this->getJson('/daftar/status')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('draft.code', 'AZHR000031')->assertJsonPath('draft.participants.0.data.nik', '000')
        ->assertJsonMissingPath('draft.participants.0.documents.ktp.object_key');
    $this->get('/daftar/dokumen/1/ktp')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get('/storage/'.TripDocument::query()->sole()->object_key)->assertNotFound();
    $this->withCookie(DraftAccess::COOKIE, str_repeat('x', 64))->get('/daftar/dokumen/1/ktp')->assertNotFound();
    $this->getJson('/daftar/status')->assertJsonPath('draft', null);
    $this->withCookie(DraftAccess::COOKIE, $token)->getJson('/daftar/status')->assertJsonPath('draft.participants.0.data.nik', '000');
    $this->post('/daftar/dokumen/1/passport', ['image' => UploadedFile::fake()->createWithContent('invalid.jpg', 'not an image')], ['Accept' => 'application/json'])->assertUnprocessable();
});

test('marks the registration summary ready only after the saved participant and contact are complete', function () {
    createPublicDraft($this, '000038');
    $this->getJson('/daftar/status')->assertJsonPath('draft.summary_ready', false);
    completePublicSlot($this);
    $this->getJson('/daftar/status')->assertJsonPath('draft.summary_ready', true);
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'contact' => '12'])
        ->assertOk()->assertJsonPath('draft.summary_ready', false);
    $this->patchJson('/daftar/peserta/1', publicSlotInput())
        ->assertOk()->assertJsonPath('draft.summary_ready', true);
    $this->deleteJson('/daftar/dokumen/1/kk')->assertOk()->assertJsonPath('draft.summary_ready', false);
});

test('requires a valid Turnstile action and hostname when protection is configured', function () {
    config(['trip.turnstile_secret_key' => 'test-server-secret', 'trip.turnstile_site_key' => 'test-site-key']);
    Http::fake(['challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
        ->push(['success' => true, 'action' => 'draft', 'hostname' => 'localhost'])
        ->push(['success' => true, 'action' => 'eligibility', 'hostname' => 'wrong.example.invalid'])
        ->push(['success' => true, 'action' => 'eligibility', 'hostname' => parse_url(url('/'), PHP_URL_HOST)])]);

    $this->postJson('/daftar/kode', ['suffix' => '000042'])->assertUnprocessable()->assertJsonValidationErrors('challenge');
    $this->postJson('/daftar/kode', ['suffix' => '000042', 'challenge' => 'wrong-action'])->assertUnprocessable();
    $this->postJson('/daftar/kode', ['suffix' => '000042', 'challenge' => 'wrong-host'])->assertUnprocessable();
    $csrf = Str::random(40);
    $this->withSession(['_token' => $csrf])->withHeader('X-CSRF-TOKEN', $csrf);
    app()->instance('env', 'production');
    $this->postJson('/daftar/kode', ['suffix' => 'azhr000042', 'challenge' => 'approved-test-token'])
        ->assertOk()->assertJsonPath('status', 'self_funded_confirmation');
    app()->instance('env', 'testing');
    Http::assertSentCount(3);
});

test('limits eligibility lookups per address and closes production intake without mandatory settings', function () {
    $csrf = Str::random(40);
    $this->withSession(['_token' => $csrf])->withHeader('X-CSRF-TOKEN', $csrf);
    app()->instance('env', 'production');
    $this->postJson('/daftar/kode', ['suffix' => '000039'])->assertServiceUnavailable();
    $this->postJson('/daftar/draf', ['suffix' => '000039', 'confirm_self_funded' => true])->assertServiceUnavailable();
    app()->instance('env', 'testing');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8']);
    for ($attempt = 0; $attempt < 15; $attempt++) {
        $this->postJson('/daftar/kode', ['suffix' => '000039'])->assertOk();
    }
    $this->postJson('/daftar/kode', ['suffix' => '000039'])->assertTooManyRequests()->assertHeader('Retry-After');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->postJson('/daftar/kode', ['suffix' => '000039'])->assertOk();
    Http::assertNothingSent();
});

test('requires consent before uploading and queues screening immediately on upload', function () {
    createPublicDraft($this, '000032');
    $this->patchJson('/daftar/peserta/1', publicSlotInput())->assertOk();
    $this->post('/daftar/dokumen/1/ktp', ['image' => UploadedFile::fake()->image('synthetic.jpg', 300, 300)], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->assertDatabaseCount('documents', 0);
    Bus::assertNotDispatched(ScreenTripDocument::class);

    config(['trip.openai_identity_approved' => true, 'trip.openai_key' => 'synthetic-key', 'trip.openai_model' => 'gpt-6-luna']);
    $this->postJson('/daftar/persetujuan', ['authority' => false])->assertUnprocessable();
    $this->postJson('/daftar/persetujuan', ['authority' => true])->assertOk();
    Bus::assertNotDispatched(ScreenTripDocument::class);
    uploadPublicPhoto($this, 1, 'ktp');
    $document = TripDocument::query()->sole();
    expect($document->ai_status)->toBe('pending');
    Bus::assertDispatched(ScreenTripDocument::class);
    Http::fake(['api.openai.com/v1/responses' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => '{"type":"other"}']]]]])]);
    runDocumentCheck($document);
    expect($document->fresh()->ai_status)->toBe('invalid');
    Http::assertSent(fn ($request) => $request['model'] === 'gpt-6-luna' && $request['reasoning']['effort'] === 'none');

    config(['trip.openai_identity_approved' => false]);
    runDocumentCheck($document);
    expect($document->fresh()->ai_status)->toBe('invalid');
    config(['trip.openai_identity_approved' => true]);
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'nik' => '0000000000000032'])->assertOk();
    runDocumentCheck($document);
    expect($document->fresh()->ai_status)->toBe('pending');
    config(['trip.openai_identity_approved' => false]);
    $this->getJson('/daftar/status')->assertOk()
        ->assertJsonPath('draft.participants.0.documents.ktp.message', 'Foto tersimpan. Anda dapat melanjutkan.');
    runDocumentCheck($document->fresh());
    expect($document->fresh()->ai_status)->toBe('manual_review');
});

test('moves a stalled photo to manual review without overriding known mismatches or incomplete data', function () {
    createPublicDraft($this, '000045');
    config(['trip.openai_identity_approved' => true, 'trip.openai_key' => 'synthetic-key']);
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'passport_number' => ''])->assertOk();
    $this->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
        uploadPublicPhoto($this, 1, $type);
    }
    $ktp = TripDocument::query()->where('type', 'ktp')->sole();
    TripDocument::query()->where('type', 'kk')->update(['ai_status' => 'invalid', 'ai_reason' => 'identifier_mismatch']);

    $this->getJson('/daftar/status')->assertOk()->assertJsonPath('draft.participants.0.documents.ktp.status', 'pending');
    $this->travel(2)->minutes();

    $this->getJson('/daftar/status')->assertOk()
        ->assertJsonPath('draft.participants.0.documents.ktp.status', 'manual_review')
        ->assertJsonPath('draft.participants.0.documents.ktp.message', 'Foto tersimpan. Anda dapat melanjutkan.')
        ->assertJsonPath('draft.participants.0.documents.kk.status', 'invalid')
        ->assertJsonPath('draft.participants.0.documents.passport.status', 'pending');
    runDocumentCheck($ktp);
    Http::assertNothingSent();
});

test('submits a zero cost reward exactly once and never releases bank details', function () {
    ProgramSetting::query()->findOrFail(1)->forceFill(['reward_subsidy' => 25750000])->saveOrFail();
    $token = createPublicDraft($this, '000031', true);
    completePublicSlot($this);
    $this->getJson('/daftar/status')->assertJsonPath('draft.participants.0.documents.ktp.status', 'manual_review')
        ->assertJsonPath('draft.participants.0.documents.ktp.message', 'Foto tersimpan. Anda dapat melanjutkan.');
    Bus::assertNotDispatched(ScreenTripDocument::class);
    Http::assertNothingSent();
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 0)->assertJsonPath('payment', null);
    $legacy = new Registration;
    $legacy->forceFill([
        'reference' => 'AMG-AAAAAA', 'agency_code' => 'AZHR000099', 'submission_token_digest' => str_repeat('m', 64),
        'position' => 'MP', 'owner_name' => 'Synthetic Collision Owner', 'whatsapp_contact' => '+628000000031', 'reward_allocation' => 0,
        'payable_total' => 0, 'quote' => ['total' => 0], 'active' => true,
    ])->saveOrFail();
    $attempts = 0;
    Str::createRandomStringsUsing(function (int $length) use (&$attempts): string {
        return $length === 6 ? (++$attempts === 1 ? 'AAAAAA' : 'BBBBBB') : substr(bin2hex(random_bytes($length)), 0, $length);
    });
    try {
        $receipt = $this->postJson('/daftar/kirim', ['confirm' => true, 'signature' => $summary->json('signature')])->assertOk()
            ->assertJsonPath('receipt.payable', false)->assertJsonPath('receipt.reference', 'AMG-BBBBBB')->json('receipt');
    } finally {
        Str::createRandomStringsNormally();
    }
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt', $receipt);
    $this->withCookie(DraftAccess::COOKIE, str_repeat('y', 64))->getJson('/daftar/status')->assertJsonPath('receipt', null);
    $this->withCookie(DraftAccess::COOKIE, $token)->getJson('/daftar/status')->assertJsonPath('receipt', $receipt);
    $this->assertDatabaseCount('registrations', 2);
    $submitted = Registration::query()->where('reference', 'AMG-BBBBBB')->sole();
    ProgramSetting::query()->findOrFail(1)->forceFill(['reward_subsidy' => 25000000])->saveOrFail();
    expect($submitted->bank_account)->toBeNull()
        ->and($submitted->transfer_sender_name)->toBeNull()
        ->and($submitted->fresh()->payable_total)->toBe(0)
        ->and(Participant::query()->sole()->name)->toBe('Synthetic Reward Owner');
});

test('charges Dubai reward the difference and requires proof for the locked amount', function () {
    createPublicDraft($this, '000037', reward: true);
    completePublicSlot($this);
    $this->getJson('/daftar/status')->assertJsonPath('prices.reward.dubai', 750000)
        ->assertJsonPath('prices.reward.dubai_umrah', 10500000);
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()
        ->assertJsonPath('quote.total', 750000)->assertJsonPath('quote.participants.0.subsidy', 25000000);
    $this->postJson('/daftar/kirim', ['confirm' => true, 'signature' => $summary->json('signature')])->assertUnprocessable();
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk()
        ->assertJsonPath('quote.total', 750000);
    ProgramSetting::query()->findOrFail(1)->forceFill(['reward_subsidy' => 25750000])->saveOrFail();
    $this->getJson('/daftar/ringkasan')->assertJsonPath('quote.total', 750000);
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Rekening Simulasi'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-01'])->assertOk();
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt.payable', true);
    expect(Registration::query()->sole()->payable_total)->toBe(750000);
});

test('starts a new registration after a completed booking without affecting either record', function () {
    ProgramSetting::query()->findOrFail(1)->forceFill(['reward_subsidy' => 25750000])->saveOrFail();
    createPublicDraft($this, '000078', reward: true);
    completePublicSlot($this);
    $summary = $this->getJson('/daftar/ringkasan')->assertOk();
    $reference = $this->postJson('/daftar/kirim', ['confirm' => true, 'signature' => $summary->json('signature')])
        ->assertOk()->json('receipt.reference');

    $this->postJson('/daftar/baru', ['reference' => 'AMG-OTHER'])->assertConflict();
    $this->getJson('/daftar/status')->assertJsonPath('receipt.reference', $reference);
    $this->postJson('/daftar/baru', ['reference' => $reference])->assertOk()
        ->assertJsonPath('receipt', null)->assertCookieExpired(DraftAccess::COOKIE);
    $this->withCookie(DraftAccess::COOKIE, '')->getJson('/daftar/status')
        ->assertJsonPath('receipt', null)->assertJsonPath('draft', null);
    $this->postJson('/daftar/kode', ['suffix' => '000078'])
        ->assertOk()->assertJsonPath('status', 'already_registered');
    $this->postJson('/daftar/draf', ['suffix' => '000078', 'confirm_self_funded' => false])->assertConflict();

    createPublicDraft($this, '000079');
    $this->postJson('/daftar/baru', ['reference' => $reference])->assertConflict();
    $this->getJson('/daftar/status')->assertJsonPath('draft.code', 'AZHR000079')->assertJsonPath('receipt', null);
    $this->assertDatabaseHas('registrations', ['reference' => $reference, 'active' => true]);
    $this->assertDatabaseCount('participants', 2);
    $this->assertDatabaseCount('documents', 4);
});

test('allows extra participants to be added before reward slots are complete and keeps only the reward slots by default', function () {
    createPublicDraft($this, '000074', true, 2);
    $this->getJson('/daftar/status')->assertJsonCount(2, 'draft.participants');
    $this->patchJson('/daftar/peserta', ['count' => 1, 'confirm_removal' => false])->assertOk()
        ->assertJsonCount(3, 'draft.participants')->assertJsonPath('draft.participants.2.category', 'self_funded');
    $this->patchJson('/daftar/peserta', ['count' => 0, 'confirm_removal' => false])->assertUnprocessable();
    $this->patchJson('/daftar/peserta', ['count' => 0, 'confirm_removal' => true])->assertOk()
        ->assertJsonCount(2, 'draft.participants')->assertJsonPath('draft.participants.1.category', 'reward');
});

test('freezes a positive quote and recovers it once for an audited submission after closure', function () {
    ProgramSetting::query()->findOrFail(1)->forceFill(['support_contact' => '0812-3456-7890'])->saveOrFail();
    $this->getJson('/daftar/status')->assertJsonPath('contact_url', 'https://wa.me/6281234567890');
    $oldToken = createPublicDraft($this, '000033');
    completePublicSlot($this, trip: 'dubai_umrah');
    TripDocument::query()->each(runDocumentCheck(...));
    $summary = $this->getJson('/daftar/ringkasan')->assertJsonPath('payment', null)->assertJsonPath('quote.total', 35500000);
    $locked = $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk()
        ->assertJsonPath('payment.account', '00000023')->assertJsonPath('payment.support_url', 'https://wa.me/6281234567890');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable();
    config(['trip.openai_identity_approved' => true, 'trip.openai_key' => 'synthetic-key', 'trip.openai_model' => 'synthetic-model']);
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $proof = TripDocument::query()->where('type', 'transfer_proof')->sole();
    Http::fake(['api.openai.com/v1/responses' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => '{"type":"transfer_proof","amount":25000000,"account":"00000023"}']]]]])]);
    runDocumentCheck($proof);
    expect($proof->fresh()->ai_status)->toBe('invalid');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable();
    config(['trip.openai_identity_approved' => false]);
    uploadPublicPhoto($this, 0, 'transfer_proof');
    expect($proof->fresh()->ai_status)->toBe('manual_review');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('transfer_sender_name');
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => '  Rekening Simulasi  '])
        ->assertOk()->assertJsonPath('draft.transfer_sender_name', 'Rekening Simulasi');
    $this->getJson('/daftar/status')->assertJsonPath('draft.transfer_date', null);
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('transfer_date');
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-02-30'])->assertUnprocessable()->assertJsonValidationErrors('transfer_date');
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => now('Asia/Jakarta')->addDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('transfer_date');
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-02'])->assertOk()->assertJsonPath('draft.transfer_date', '2026-01-02');
    $this->getJson('/daftar/status')->assertOk()->assertJsonPath('draft.transfer_sender_name', 'Rekening Simulasi');
    expect(DB::table('registration_drafts')->value('transfer_sender_name'))->not->toBe('Rekening Simulasi');

    $participant = Participant::query()->sole();
    $legacyInput = $participant->draft_input;
    unset($legacyInput['gender']);
    $participant->forceFill(['draft_input' => $legacyInput])->saveOrFail();
    $this->getJson('/daftar/status')->assertJsonPath('draft.participants.0.data.gender', '');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertUnprocessable();
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput('dubai_umrah'), 'gender' => 'male'])
        ->assertOk()->assertJsonPath('draft.participants.0.data.gender', 'male');

    ProgramSetting::query()->findOrFail(1)->forceFill(['closes_at' => now()->subMinute(), 'bank_account' => '00000099', 'umrah_extension_price' => 36000000])->saveOrFail();
    $this->getJson('/daftar/ringkasan')->assertJsonPath('payment.account', '00000023')->assertJsonPath('quote.total', 35500000)->assertJsonPath('can_submit', false);
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertConflict();
    $draft = RegistrationDraft::query()->sole();
    expect($draft->payment_reference)->toBe($locked->json('payment.reference'));
    expect($draft->payment_reference)->toMatch('/\AD-[A-Z0-9]{6}\z/');
    $admin = Admin::query()->create(['phone' => '+10000000000', 'password' => 'SyntheticPassword123!']);
    $this->actingAs($admin, 'admin')->post(route('admin.payment-drafts.grant', $draft), ['verified' => true, 'reason' => 'Synthetic recovery', 'exception' => true])->assertRedirect();
    $link = $this->get(route('admin.payment-drafts.index'))->inertiaProps('recovery');
    $recovery = parse_url($link, PHP_URL_FRAGMENT);
    $switch = $this->withCookie(DraftAccess::COOKIE, str_repeat('z', 64))->postJson('/daftar/pulihkan', ['confirm' => true, 'token' => $recovery])->assertOk();
    $this->postJson('/daftar/pulihkan', ['confirm' => true, 'token' => $recovery])->assertGone();
    $this->withCookie(DraftAccess::COOKIE, $oldToken)->getJson('/daftar/status')->assertJsonPath('draft', null);
    $this->withCookie(DraftAccess::COOKIE, $switch->getCookie(DraftAccess::COOKIE)->getValue())
        ->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt.payable', true);
    $this->assertDatabaseHas('audit_events', ['action' => 'payment_draft.recovery_used']);
    $this->assertDatabaseHas('audit_events', ['action' => 'payment_draft.exception_used']);

    $registration = Registration::query()->sole();
    expect(Participant::query()->sole()->gender)->toBe('male')
        ->and(DB::table('participants')->value('gender'))->not->toBe('male');
    expect($registration->transfer_sender_name)->toBe('Rekening Simulasi');
    expect(DB::table('registrations')->value('transfer_sender_name'))->not->toBe('Rekening Simulasi');
    $this->get(route('admin.registrations.show', $registration->reference))->assertOk()->assertInertia(fn ($page) => $page
        ->where('entry.transfer_sender_name', 'Rekening Simulasi')->where('participants.0.gender', 'male')
        ->where('proof.id', $proof->getKey())->missing('receipt'));
    $this->get(route('admin.registrations.document', [$registration->reference, $proof->getKey()]))->assertOk();
    $this->putJson('/admin/pendaftaran/'.$registration->reference.'/pencocokan', [])->assertNotFound();
    $this->get(route('admin.dashboard'))->assertOk()->assertInertia(fn ($page) => $page->where('totals.reported', 35500000)->missing('totals.matched'));
    $this->get(route('admin.registrations.index', ['search' => 'Synthetic Owner', 'state' => 'active', 'payment' => 'with_proof']))
        ->assertOk()->assertInertia(fn ($page) => $page->has('page.data', 1));

    $ktp = TripDocument::query()->where('type', 'ktp')->sole();
    $this->put(route('admin.registrations.checklist', [$registration->reference, $ktp->getKey()]), ['version' => $ktp->version, 'checked' => true])->assertNotFound();
    $this->put(route('admin.registrations.checklist', [$registration->reference, $proof->getKey()]), ['version' => $proof->fresh()->version, 'checked' => true])->assertRedirect();
    $this->assertDatabaseHas('document_reviews', ['document_id' => $proof->getKey(), 'checked' => true]);
    $this->get(route('admin.registrations.show', $registration->reference))->assertInertia(fn ($page) => $page
        ->missing('participants.0.documents.0.review')->missing('participants.0.documents.0.status')->where('proof.review.checked', true));
    $this->patch(route('admin.registrations.identity', [$registration->reference, 1]), [
        ...publicSlotInput(), 'nik' => '0000000000000038', 'rerun' => false, 'reason' => 'Synthetic correction',
    ])->assertRedirect();
    $this->assertDatabaseMissing('document_reviews', ['document_id' => $ktp->getKey()]);
    expect($ktp->fresh()->ai_status)->toBe('manual_review');

    $this->post(route('admin.registrations.cancel', $registration->reference), ['reason' => 'Synthetic cancellation', 'confirm' => true])->assertRedirect();
    expect($registration->fresh()->active)->toBeFalse()->and($registration->fresh()->cancellation_reason)->toBe('Synthetic cancellation');
    $this->get(route('admin.dashboard'))->assertOk()->assertInertia(fn ($page) => $page->where('totals.reported', 0));
});

test('exports sorted bookings with revocable 90 day travel photo links', function () {
    createPublicDraft($this, '000034');
    completePublicSlot($this);
    uploadPublicPhoto($this, 1, 'birth_certificate');
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'name' => '=1+1'])->assertOk();
    $summary = $this->getJson('/daftar/ringkasan')->assertOk();
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk();
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Rekening Simulasi'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-01'])->assertOk();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk();
    $paid = Registration::query()->sole();
    $proof = TripDocument::query()->where('type', 'transfer_proof')->sole();
    $identity = TripDocument::query()->whereNotNull('participant_id')->get()->keyBy('type');

    ProgramSetting::query()->findOrFail(1)->forceFill(['reward_subsidy' => 25750000])->saveOrFail();
    createPublicDraft($this, '9', reward: true, allocation: 2);
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'nik' => '0000000000000035', 'passport_number' => '00ABC035'])->assertOk();
    $this->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
        uploadPublicPhoto($this, 1, $type);
    }
    $this->patchJson('/daftar/peserta/2', [...publicSlotInput(), 'name' => 'Synthetic Companion', 'nik' => '0000000000000036', 'passport_number' => '00ABC036'])->assertOk();
    foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
        uploadPublicPhoto($this, 2, $type);
    }
    $this->patchJson('/daftar/langkah', ['slot' => 1, 'step' => 'summary'])->assertOk();
    $freeSummary = $this->getJson('/daftar/ringkasan')->assertJsonPath('quote.total', 0);
    $this->postJson('/daftar/kirim', ['confirm' => true, 'signature' => $freeSummary->json('signature')])->assertOk();
    $free = Registration::query()->latest('id')->firstOrFail();

    $exportUrl = route('admin.registrations.export');
    $proofUrl = route('admin.registrations.document', [$paid->reference, $proof->getKey()]);
    $this->post($exportUrl)->assertRedirect(route('admin.login'));
    $this->get($proofUrl)->assertRedirect(route('admin.login'));
    $admin = Admin::query()->create(['phone' => '+10000000000', 'password' => 'SyntheticPassword123!']);
    $this->actingAs($admin, 'admin')->get($proofUrl)->assertOk();
    $this->get(route('admin.registrations.document', [$free->reference, $proof->getKey()]))->assertNotFound();

    $file = tempnam(sys_get_temp_dir(), 'trip-export-test-');
    try {
        $response = $this->post($exportUrl)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $grant = RegistrationExportGrant::query()->sole();
        expect($grant->expires_at->timestamp - $grant->created_at->timestamp)->toBe(90 * 86400);
        file_put_contents($file, $response->streamedContent());
        $workbook = (new Xlsx)->load($file);
        try {
            expect($workbook->getSheetNames())->toBe(['Pendaftaran', 'Peserta', 'Pembayaran']);
            $orders = $workbook->getSheet(0);
            $people = $workbook->getSheet(1);
            expect($orders->getCell('B2')->getValue())->toBe('AZHR9')
                ->and($orders->getCell('B3')->getValue())->toBe('AZHR000034')
                ->and($orders->getCell('C3')->getValue())->toBe('=1+1')
                ->and($orders->getCell('C3')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($orders->getCell('F3')->getValue())->toBe(25750000)
                ->and($orders->getCell('F2')->getValue())->toBe(0)
                ->and($orders->getCell('G3')->getValue())->toBe('00000023')
                ->and($orders->getCell('H3')->getValue())->toBe('Rekening Simulasi')
                ->and($orders->getCell('I2')->getValue())->toBeNull()
                ->and($people->getCell('B2')->getValue())->toBe('AZHR9')
                ->and($people->getCell('B3')->getValue())->toBe('AZHR9')
                ->and($people->getCell('B4')->getValue())->toBe('AZHR000034')
                ->and($people->getCell('C1')->getValue())->toBe('Peserta ke-')
                ->and($people->getCell('C2')->getValue())->toBe(1)
                ->and($people->getCell('C3')->getValue())->toBe(2)
                ->and($people->getCell('D2')->getValue())->toBe('Synthetic Reward Owner')
                ->and($people->getCell('D3')->getValue())->toBe('Synthetic Companion')
                ->and($people->getCell('E2')->getValue())->toBe('Utama')
                ->and($people->getCell('E3')->getValue())->toBe('Pendamping')
                ->and($people->getCell('I4')->getValue())->toBe('0000000000000031')
                ->and($people->getCell('J4')->getValue())->toBe('0000000000000042')
                ->and($people->getCell('H4')->getValue())->toBe('Perempuan')
                ->and($people->getCell('U1')->getValue())->toBe('Bukti transfer')
                ->and($people->getCell('U2')->getValue())->toBeNull()
                ->and($people->getCell('U3')->getValue())->toBeNull()
                ->and($people->getHighestColumn())->toBe('U');
            $guestProof = $orders->getCell('I3')->getHyperlink()->getUrl();
            expect($people->getCell('U4')->getHyperlink()->getUrl())->toBe($guestProof);
            $links = [];
            foreach (['O4' => 'ktp', 'P4' => 'kk', 'Q4' => 'passport', 'R4' => 'birth_certificate', 'S4' => 'portrait'] as $cell => $type) {
                $links[$type] = $people->getCell($cell)->getHyperlink()->getUrl();
                expect($links[$type])->toContain('/berkas-travel/'.$grant->getKey().'/'.$identity[$type]->getKey().'/'.$identity[$type]->version.'?')
                    ->toContain('signature=');
            }
        } finally {
            $workbook->disconnectWorksheets();
        }

        $filters = ['payment' => 'with_proof'];
        $this->get(route('admin.registrations.index', $filters))->assertInertia(fn ($page) => $page
            ->has('page.data', 1)->where('export_url', route('admin.registrations.export', $filters, absolute: false)));
        $filtered = $this->post(route('admin.registrations.export', $filters))->assertOk();
        file_put_contents($file, $filtered->streamedContent());
        $workbook = (new Xlsx)->load($file);
        expect($workbook->getSheet(0)->getHighestDataRow())->toBe(2)->and($workbook->getSheet(1)->getHighestDataRow())->toBe(2);
        $secondLink = $workbook->getSheet(0)->getCell('I2')->getHyperlink()->getUrl();
        $workbook->disconnectWorksheets();

        $this->post(route('admin.logout'))->assertRedirect();
        $this->get($proofUrl)->assertRedirect(route('admin.login'));
        $this->get($guestProof)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        foreach ($links as $link) {
            $this->get($link)->assertOk();
        }
        $this->get(str_replace('signature=', 'signature=x', $guestProof))->assertForbidden();

        DB::table('trip_storage_objects')->where('object_key', $identity['ktp']->object_key)->update(['disk' => 's3']);
        $remote = Mockery::mock(AwsS3V3Adapter::class);
        $remote->shouldReceive('temporaryUrl')->once()->with($identity['ktp']->object_key, Mockery::on(
            fn ($expiry) => abs($expiry->timestamp - now()->addMinutes(5)->timestamp) <= 1,
        ))->andReturn('https://example.invalid/synthetic-photo.jpg?signature=mock');
        Storage::set('s3', $remote);
        $this->get($links['ktp'])->assertRedirect('https://example.invalid/synthetic-photo.jpg?signature=mock')
            ->assertHeader('Cache-Control', 'no-store, private');

        $identity['kk']->forceFill(['version' => $identity['kk']->version + 1])->saveOrFail();
        $this->get($links['kk'])->assertNotFound();
        $this->delete(route('admin.registrations.revoke-export', $grant))->assertRedirect(route('admin.login'));
        $this->actingAs($admin, 'admin')->get(route('admin.registrations.export-access'))
            ->assertInertia(fn ($page) => $page->has('page.data', 2));
        $this->delete(route('admin.registrations.revoke-export', $grant))->assertRedirect(route('admin.registrations.export-access'));
        $this->get($guestProof)->assertNotFound();
        $this->get($secondLink)->assertOk();
        $this->travel(91)->days();
        $this->get($secondLink)->assertForbidden();
        $this->assertDatabaseHas('audit_events', ['action' => 'registrations.export_revoked', 'subject_id' => $grant->getKey()]);
    } finally {
        unlink($file);
    }

    $this->assertDatabaseHas('audit_events', ['admin_id' => $admin->getKey(), 'action' => 'registrations.exported']);
});

test('preserves local photos when switching to R2 and cleans up each disk independently', function () {
    Storage::fake('s3');
    createPublicDraft($this, '000036');
    $this->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    uploadPublicPhoto($this, 1, 'ktp');
    config(['trip.document_disk' => 's3']);
    uploadPublicPhoto($this, 1, 'kk');

    $local = TripDocument::query()->where('type', 'ktp')->sole()->object_key;
    $remote = TripDocument::query()->where('type', 'kk')->sole()->object_key;
    Storage::disk('local')->assertExists($local)->assertMissing($remote);
    Storage::disk('s3')->assertExists($remote)->assertMissing($local);
    $this->get('/daftar/dokumen/1/ktp')->assertOk();
    $this->get('/daftar/dokumen/1/kk')->assertOk();

    RegistrationDraft::query()->sole()->forceFill(['expires_at' => now()->subHour()])->saveOrFail();
    DB::table('trip_storage_objects')->update(['created_at' => now()->subHours(3)]);
    $this->artisan('trip:prune-drafts')->assertSuccessful();
    Storage::disk('local')->assertMissing($local);
    Storage::disk('s3')->assertMissing($remote);
});

test('prunes expired ordinary drafts and orphan objects while retaining protected payment drafts', function () {
    createPublicDraft($this, '000031');
    $this->postJson('/daftar/persetujuan', ['privacy' => true, 'authority' => true])->assertOk();
    uploadPublicPhoto($this, 1, 'ktp');
    $draft = RegistrationDraft::query()->sole();
    $doc = TripDocument::query()->sole();
    $draft->forceFill(['expires_at' => now()->subHour()])->saveOrFail();
    DB::table('trip_storage_objects')->update(['created_at' => now()->subHours(3)]);
    $old = new RegistrationDraft;
    $old->forceFill([
        'agency_code' => 'AZHR000099', 'token_digest' => str_repeat('f', 64), 'expires_at' => now()->subHour(),
        'payment_locked_at' => now()->subDay(), 'locked_quote' => ['total' => 25000000], 'locked_bank_account' => '00000842',
    ])->saveOrFail();

    $this->artisan('trip:prune-drafts')->assertSuccessful();
    $this->assertDatabaseMissing('registration_drafts', ['id' => $draft->getKey()]);
    $this->assertDatabaseHas('registration_drafts', ['id' => $old->getKey()]);
    Storage::disk('local')->assertMissing($doc->object_key);
});

test('reopens verified registrations, updates photos without paying, and preserves each additional payment', function () {
    createPublicDraft($this, '000085', reward: true);
    completePublicSlot($this);
    $summary = $this->getJson('/daftar/ringkasan')->assertOk();
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk();
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Initial Synthetic Sender'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-01'])->assertOk();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $reference = $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->json('receipt.reference');
    $registration = Registration::query()->sole();
    $originalProof = TripDocument::query()->where('type', 'transfer_proof')->sole();
    $originalProof->forceFill(['transfer_date' => null])->saveOrFail();
    $originalKtp = TripDocument::query()->where('type', 'ktp')->sole();
    $originalKk = TripDocument::query()->where('type', 'kk')->sole();
    // Simulate an older submission with no portrait yet.
    TripDocument::query()->where('type', 'portrait')->delete();
    $this->withCookie(DraftAccess::COOKIE, '');
    $verification = ['suffix' => '000085', 'contact' => '080000000031'];
    $this->postJson('/daftar/perbarui', ['suffix' => '000085'])->assertUnprocessable()->assertJsonValidationErrors('contact');
    $this->postJson('/daftar/perbarui', [...$verification, 'contact' => '080000000099'])->assertUnprocessable();
    $this->getJson('/daftar/status')->assertJsonPath('draft', null);
    $response = $this->postJson('/daftar/perbarui', $verification)->assertCreated()
        ->assertJsonPath('draft.original_count', 1)->assertJsonPath('draft.participants.0.trip', 'dubai');
    $this->withCookie(DraftAccess::COOKIE, $response->getCookie(DraftAccess::COOKIE)->getValue());
    $this->getJson('/daftar/status')->assertJsonPath('draft.previous_transfers.0.date', null);
    $this->patchJson('/daftar/pembayaran/tanggal/999999', ['transfer_date' => '2026-01-03'])->assertNotFound();
    $this->patchJson('/daftar/pembayaran/tanggal/'.$originalProof->getKey(), ['transfer_date' => '2026-01-03'])
        ->assertOk()->assertJsonPath('draft.previous_transfers.0.date', '2026-01-03');
    expect($originalProof->fresh()->transfer_date)->toBeNull();
    $this->patchJson('/daftar/peserta/1', publicSlotInput('dubai_umrah'))->assertConflict();
    $this->patchJson('/daftar/peserta', ['count' => 0, 'confirm_removal' => true])->assertOk();
    $this->postJson('/daftar/persetujuan', ['authority' => true])->assertOk();
    $this->patchJson('/daftar/peserta/1', [...publicSlotInput(), 'kk_number' => '0000000000000086'])->assertOk();
    expect(Participant::query()->whereNotNull('registration_id')->sole()->kk_number)->toBe('0000000000000042');
    uploadPublicPhoto($this, 1, 'kk');
    $this->patchJson('/daftar/langkah', ['slot' => 1, 'step' => 'summary'])->assertUnprocessable();
    uploadPublicPhoto($this, 1, 'portrait');
    uploadPublicPhoto($this, 1, 'birth_certificate');
    $this->patchJson('/daftar/langkah', ['slot' => 1, 'step' => 'summary'])->assertOk();
    ProgramSetting::query()->findOrFail(1)->forceFill(['dubai_price' => 26000000])->saveOrFail();
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 0)
        ->assertJsonPath('quote.participants.0.payable', 750000);
    $receipt = $this->postJson('/daftar/kirim', ['confirm' => true, 'signature' => $summary->json('signature')])->assertOk()
        ->assertJsonPath('receipt.updated', true)->assertJsonPath('receipt.reference', $reference)->assertJsonPath('receipt.payable', false)->json('receipt');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt', $receipt);
    $this->getJson('/daftar/status')->assertJsonPath('receipt', $receipt);
    expect($registration->fresh()->payable_total)->toBe(750000)->and($originalKtp->fresh()->version)->toBe($originalKtp->version);
    expect($originalProof->fresh()->transfer_date)->toBe('2026-01-03');
    expect($originalKk->fresh()->version)->toBe($originalKk->version + 1)
        ->and(Participant::query()->whereNotNull('registration_id')->sole()->kk_number)->toBe('0000000000000086');
    $this->assertDatabaseCount('participants', 1);
    $this->assertDatabaseCount('registrations', 1);
    $this->postJson('/daftar/baru', ['reference' => $reference])->assertOk();
    $this->withCookie(DraftAccess::COOKIE, '');
    $response = $this->postJson('/daftar/perbarui', $verification)->assertCreated();
    $this->withCookie(DraftAccess::COOKIE, $response->getCookie(DraftAccess::COOKIE)->getValue());
    $this->patchJson('/daftar/peserta', ['count' => 1, 'confirm_removal' => false])->assertOk();
    $this->patchJson('/daftar/peserta/2', [...publicSlotInput(), 'name' => 'Synthetic Additional', 'nik' => '0000000000000085', 'passport_number' => '00ABC085'])->assertOk();
    $this->postJson('/daftar/persetujuan', ['authority' => true])->assertOk();
    foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
        uploadPublicPhoto($this, 2, $type);
    }
    $this->patchJson('/daftar/langkah', ['slot' => 2, 'step' => 'summary'])->assertOk();
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 26000000);
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk();
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Additional Synthetic Sender'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-04'])->assertOk();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt.reference', $reference)
        ->assertJsonPath('receipt.payable', true);
    expect($registration->fresh()->payable_total)->toBe(26750000)
        ->and($originalProof->fresh()->payment_amount)->toBe(750000)
        ->and(TripDocument::query()->where('type', 'transfer_proof')->whereKeyNot($originalProof->getKey())->sole()->payment_amount)->toBe(26000000);
    $this->assertDatabaseCount('participants', 2);
    $this->assertDatabaseCount('registrations', 1);
    $this->assertDatabaseCount('registration_updates', 2);
    $this->assertDatabaseCount('registration_drafts', 0);

    $admin = Admin::query()->create(['phone' => '+10000000000', 'password' => 'SyntheticPassword123!']);
    $this->actingAs($admin, 'admin')->get(route('admin.registrations.show', $registration->reference))
        ->assertInertia(fn ($page) => $page->where('proof.amount', 750000)->where('additional_proofs.0.amount', 26000000)
            ->where('additional_proofs.0.sender', 'Additional Synthetic Sender')->where('proof.transfer_date', '2026-01-03')
            ->where('additional_proofs.0.transfer_date', '2026-01-04'));
    $file = tempnam(sys_get_temp_dir(), 'trip-update-export-');
    try {
        file_put_contents($file, $this->post(route('admin.registrations.export'))->assertOk()->streamedContent());
        $workbook = (new Xlsx)->load($file);
        $payments = $workbook->getSheetByName('Pembayaran');
        $people = $workbook->getSheetByName('Peserta');
        expect($payments->getCell('C2')->getValue())->toBe(750000)
            ->and($payments->getCell('C3')->getValue())->toBe(26000000)
            ->and($payments->getCell('E3')->getValue())->toBe('Additional Synthetic Sender')
            ->and($payments->getCell('I1')->getValue())->toBe('Tanggal transfer')
            ->and($payments->getCell('I2')->getValue())->toBe('2026-01-03')
            ->and($payments->getCell('I3')->getValue())->toBe('2026-01-04')
            ->and($payments->getCell('F3')->getHyperlink()->getUrl())->toContain('/berkas-travel/');
        expect($people->getCell('U1')->getValue())->toBe('Bukti transfer')
            ->and($people->getCell('V1')->getValue())->toBe('Bukti transfer tambahan 1')
            ->and($people->getCell('U2')->getHyperlink()->getUrl())->toBe($payments->getCell('F2')->getHyperlink()->getUrl())
            ->and($people->getCell('U3')->getHyperlink()->getUrl())->toBe($payments->getCell('F2')->getHyperlink()->getUrl())
            ->and($people->getCell('V2')->getHyperlink()->getUrl())->toBe($payments->getCell('F3')->getHyperlink()->getUrl())
            ->and($people->getCell('V3')->getHyperlink()->getUrl())->toBe($payments->getCell('F3')->getHyperlink()->getUrl());
        $workbook->disconnectWorksheets();
    } finally {
        unlink($file);
    }
});

test('increases submitted reward allocation, converts existing slots, and charges only the new reward slot', function () {
    createPublicDraft($this, '000097', reward: true, allocation: 2);
    $this->patchJson('/daftar/peserta', ['count' => 1, 'confirm_removal' => false])->assertOk();
    $this->postJson('/daftar/persetujuan', ['authority' => true])->assertOk();
    $fill = function (int $slot): void {
        $this->patchJson("/daftar/peserta/$slot", [...publicSlotInput(), 'name' => "Synthetic Person $slot",
            'nik' => sprintf('%016d', $slot), 'passport_number' => "00REWARD$slot"])->assertOk();
        foreach (['ktp', 'kk', 'passport', 'portrait'] as $type) {
            uploadPublicPhoto($this, $slot, $type);
        }
    };
    $fill(1);
    $fill(2);
    $fill(3);
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 27250000);
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk();
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Synthetic First Transfer'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-01'])->assertOk();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $reference = $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->json('receipt.reference');
    $originalProof = TripDocument::query()->where('type', 'transfer_proof')->sole();
    $reward = RewardEligibility::query()->sole();
    $registration = Registration::query()->sole();
    $third = Participant::query()->where('slot', 3)->sole();
    $admin = Admin::query()->create(['phone' => '+10000000000', 'password' => 'SyntheticPassword123!']);
    $this->actingAs($admin, 'admin');
    $increase = fn (int $allocation) => $this->patch(route('admin.rewards.update', $reward), [
        'suffix' => '000097', 'owner_name' => $reward->owner_name, 'position' => $reward->position->value,
        'allocation' => $allocation, 'revision' => RewardImport::revision($reward->fresh()),
    ]);
    $increase(3)->assertRedirect()->assertSessionHasNoErrors();
    expect($registration->fresh()->reward_allocation)->toBe(3)->and($third->fresh()->category)->toBe('reward')
        ->and($registration->fresh()->quote['participants'][2]['payable'])->toBe(25750000)
        ->and($originalProof->fresh()->payment_amount)->toBe(27250000);
    $this->assertDatabaseHas('audit_events', ['admin_id' => $admin->id, 'action' => 'registration.reward_converted', 'subject_id' => $third->getKey()]);
    $this->assertDatabaseCount('registrations', 1);
    $increase(2)->assertSessionHasErrors('revision');
    $increase(11)->assertSessionHasErrors('revision');

    $this->withCookie(DraftAccess::COOKIE, '');
    $verification = ['suffix' => '000097', 'contact' => publicSlotInput()['contact']];
    $response = $this->postJson('/daftar/perbarui', $verification)->assertCreated()
        ->assertJsonCount(3, 'draft.participants')->assertJsonPath('draft.participants.2.category', 'reward');
    $this->withCookie(DraftAccess::COOKIE, $response->getCookie(DraftAccess::COOKIE)->getValue());
    $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 0);
    $increase(4)->assertRedirect()->assertSessionHasNoErrors();
    $this->getJson('/daftar/status')->assertJsonCount(4, 'draft.participants')->assertJsonPath('draft.participants.3.category', 'reward');
    $this->postJson('/daftar/persetujuan', ['authority' => true])->assertOk();
    $fill(4);
    $summary = $this->getJson('/daftar/ringkasan')->assertOk()->assertJsonPath('quote.total', 750000)
        ->assertJsonPath('quote.participants.3.category', 'reward');
    $this->postJson('/daftar/pembayaran', ['signature' => $summary->json('signature')])->assertOk();
    $increase(5)->assertSessionHasErrors('revision');
    expect($reward->fresh()->allocation)->toBe(4);
    $this->patchJson('/daftar/pembayaran/pengirim', ['transfer_sender_name' => 'Synthetic Second Transfer'])->assertOk();
    $this->patchJson('/daftar/pembayaran/tanggal', ['transfer_date' => '2026-01-02'])->assertOk();
    uploadPublicPhoto($this, 0, 'transfer_proof');
    $this->postJson('/daftar/kirim', ['confirm' => true])->assertOk()->assertJsonPath('receipt.reference', $reference);
    expect(Participant::query()->where('category', 'reward')->count())->toBe(4)
        ->and($registration->fresh()->payable_total)->toBe(28000000)
        ->and(TripDocument::query()->where('type', 'transfer_proof')->orderBy('id')->pluck('payment_amount')->all())->toBe([27250000, 750000]);

    $increase(5)->assertRedirect()->assertSessionHasNoErrors();
    $this->withCookie(DraftAccess::COOKIE, '')->postJson('/daftar/perbarui', $verification)->assertCreated()
        ->assertJsonCount(5, 'draft.participants')->assertJsonPath('draft.cursor', 5)->assertJsonPath('draft.participants.4.category', 'reward');
});
