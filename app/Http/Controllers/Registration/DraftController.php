<?php

namespace App\Http\Controllers\Registration;

use App\Domain\Admin\AdminPhone;
use App\Domain\Registration\DraftAccess;
use App\Domain\Registration\DraftEditor;
use App\Domain\Registration\Eligibility;
use App\Domain\Registration\Gender;
use App\Domain\Registration\Position;
use App\Domain\Registration\ProgramRules;
use App\Domain\Registration\RegistrationRevision;
use App\Domain\Registration\Screening;
use App\Domain\Registration\Trip;
use App\Models\ProgramSetting;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DraftController
{
    public function state(Request $request): JsonResponse
    {
        $settings = ProgramSetting::query()->findOrFail(1);
        $pricing = $settings->pricing();
        $draft = DraftAccess::current($request);
        $digest = DraftAccess::digest($request);
        $receipt = $draft === null && $digest !== null ? CheckoutController::receiptForToken($digest) : null;

        return response()->json([
            'open' => ProgramRules::open($settings),
            'contact' => $settings->support_contact,
            'contact_url' => ProgramRules::supportUrl($settings->support_contact),
            'limit' => ProgramRules::limit(),
            'site_key' => config('trip.turnstile_site_key'),
            'prices' => [
                'reward' => ['dubai' => $pricing->payable(Trip::Dubai, true), 'dubai_umrah' => $pricing->payable(Trip::DubaiUmrah, true)],
                'self_funded' => ['dubai' => $pricing->payable(Trip::Dubai, false), 'dubai_umrah' => $pricing->payable(Trip::DubaiUmrah, false)],
            ],
            'draft' => $draft === null ? null : DraftEditor::state($draft),
            'receipt' => $receipt,
        ]);
    }

    public function eligibility(Request $request, Eligibility $eligibility): JsonResponse
    {
        $data = $request->validate(['suffix' => ['required', 'string', 'max:255']]);
        ProgramRules::challenge($request, 'eligibility');
        $settings = ProgramSetting::query()->findOrFail(1);
        abort_unless(ProgramRules::open($settings), 409, 'Pendaftaran sedang ditutup. Hubungi panitia.');
        $result = $eligibility->lookup(ProgramRules::code($data['suffix']));
        $reward = $result['reward'];

        return response()->json([
            'status' => $result['status'],
            'reward' => $reward === null ? null : ['owner' => $reward->owner_name, 'position' => $reward->position->value, 'allocation' => $reward->allocation],
        ]);
    }

    public function create(Request $request, Eligibility $eligibility): JsonResponse
    {
        $data = $request->validate([
            'suffix' => ['required', 'string', 'max:255'],
            'confirm_self_funded' => ['required', 'boolean'],
            'confirmed_reward' => ['nullable', 'array:owner,position,allocation'],
        ]);
        ProgramRules::challenge($request, 'draft');
        $code = ProgramRules::code($data['suffix']);
        $token = DraftAccess::token();

        $state = DB::transaction(function () use ($request, $eligibility, $data, $code, $token): array {
            $existing = DraftAccess::current($request, lock: true);
            abort_if($existing !== null, 409, 'Anda masih memiliki draf. Lanjutkan draf tersebut.');
            $settings = ProgramSetting::query()->findOrFail(1);
            abort_unless(ProgramRules::open($settings), 409, 'Pendaftaran sedang ditutup. Hubungi panitia.');

            $result = $eligibility->lookup($code);
            abort_if($result['status'] === 'already_registered', 409, 'Kode ini tidak dapat dipakai. Hubungi panitia.');
            $reward = $result['reward'];
            if ($reward === null) {
                abort_unless($data['confirm_self_funded'], 422, 'Pilih apakah ingin melanjutkan dengan biaya mandiri.');
            } else {
                $confirmed = $data['confirmed_reward'] ?? [];
                abort_if(($confirmed['owner'] ?? null) !== $reward->owner_name || ($confirmed['position'] ?? null) !== $reward->position->value
                    || ($confirmed['allocation'] ?? null) !== $reward->allocation, 409, 'Data reward berubah. Periksa kembali kode Anda.');
                abort_if($reward->allocation > ProgramRules::limit(), 409, 'Jatah peserta perlu diperiksa panitia.');
            }

            $draft = new RegistrationDraft;
            $draft->forceFill([
                'token_digest' => hash('sha256', $token),
                'agency_code' => $code,
                'reward_eligibility_id' => $reward?->getKey(),
                'owner_name' => $reward?->owner_name,
                'position' => $reward?->position,
                'reward_allocation' => $reward->allocation ?? 0,
                'expires_at' => now()->addHours(24),
                'cursor' => 1,
                'step' => 'participants',
            ])->saveOrFail();

            if ($reward !== null) {
                DraftEditor::resize($draft, 0, false);
            }

            return DraftEditor::state($draft);
        });

        return response()->json(['draft' => $state], 201)->withCookie(DraftAccess::cookie($request, $token));
    }

    public function participants(Request $request): JsonResponse
    {
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:0'],
            'position' => ['nullable', Rule::enum(Position::class)],
            'confirm_removal' => ['required', 'boolean'],
        ]);

        return $this->change($request, function (RegistrationDraft $draft) use ($data): void {
            abort_if($draft->payment_locked_at !== null, 409, 'Jumlah peserta sudah terkunci. Hubungi panitia.');

            if ($draft->reward_allocation === 0 && $draft->amends_registration_id === null) {
                if (empty($data['position'])) {
                    throw ValidationException::withMessages(['position' => 'Pilih posisi pemilik kode.']);
                }
                $draft->setAttribute('position', Position::from($data['position']));
            }

            DraftEditor::resize($draft, (int) $data['count'], (bool) $data['confirm_removal']);
        });
    }

    public function save(Request $request, int $slot): JsonResponse
    {
        $data = $request->validate([
            'trip' => ['nullable', Rule::enum(Trip::class)],
            'name' => ['nullable', 'string', 'max:255'],
            'nik' => ['nullable', 'string', 'max:16'],
            'kk_number' => ['nullable', 'string', 'max:16'],
            'passport_number' => ['nullable', 'string', 'max:32'],
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'contact' => ['nullable', 'string', 'max:32'],
        ], ['gender.enum' => 'Pilih jenis kelamin peserta.']);

        return $this->change($request, function (RegistrationDraft $draft) use ($slot, $data): void {
            $participant = DraftEditor::slots($draft)->where('slot', $slot)->firstOrFail();
            $trip = isset($data['trip']) ? Trip::from($data['trip']) : null;
            if (($draft->payment_locked_at !== null || $slot <= $draft->original_count) && $trip !== $participant->trip) {
                abort(409, 'Pilihan perjalanan sudah terkunci. Hubungi panitia.');
            }

            $old = DraftEditor::data($participant);
            $input = [
                'name' => $slot === 1 && $draft->reward_allocation > 0 ? (string) $draft->owner_name : ($data['name'] ?? ''),
                'nik' => $data['nik'] ?? '',
                'kk_number' => $data['kk_number'] ?? '',
                'passport_number' => $data['passport_number'] ?? '',
                'gender' => $data['gender'] ?? ($old['gender'] ?? ''),
            ];

            $participant->forceFill(['trip' => $trip, 'draft_input' => $input])->saveOrFail();
            $draft->forceFill(['whatsapp_contact' => $data['contact'] ?? '', 'cursor' => $slot])->saveOrFail();

            foreach (['ktp' => 'nik', 'kk' => 'kk_number', 'passport' => 'passport_number'] as $type => $field) {
                if (Screening::normalizedName($old['name'] ?? '') !== Screening::normalizedName($input['name'])
                    || strtoupper(trim($old[$field] ?? '')) !== strtoupper(trim($input[$field]))) {
                    $document = TripDocument::query()->where('participant_id', $participant->getKey())->where('type', $type)->lockForUpdate()->first();
                    if ($document !== null) {
                        Screening::invalidate($document, $draft->privacy_accepted_at !== null);
                    }
                }
            }
        });
    }

    public function navigate(Request $request): JsonResponse
    {
        $data = $request->validate(['step' => ['required', Rule::in(['participants', 'summary', 'payment'])], 'slot' => ['nullable', 'integer', 'min:1']]);

        return $this->change($request, function (RegistrationDraft $draft) use ($data): void {
            if ($data['step'] === 'summary') {
                if ($draft->payment_locked_at === null) {
                    DraftEditor::quote($draft, ProgramSetting::query()->findOrFail(1));
                }
            }
            abort_if($data['step'] === 'payment' && $draft->payment_locked_at === null, 422, 'Tinjau ringkasan sebelum membuka pembayaran.');
            $cursor = $data['slot'] ?? $draft->cursor;
            abort_unless(DraftEditor::slots($draft)->where('slot', $cursor)->exists(), 422, 'Pilih peserta yang tersedia.');
            $draft->forceFill(['cursor' => $cursor, 'step' => $data['step']])->saveOrFail();
        });
    }

    public function reset(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['accepted']]);

        DB::transaction(function () use ($request): void {
            $draft = DraftAccess::current($request, lock: true);
            if ($draft === null) {
                return;
            }

            abort_if($draft->payment_locked_at !== null, 409, 'Hubungi panitia untuk perubahan pada draf pembayaran.');
            TripDocument::query()->whereIn('participant_id', DraftEditor::slots($draft)->pluck('id'))->delete();
            $draft->deleteOrFail();
        });

        return response()->json(['draft' => null])->withCookie(cookie()->forget(DraftAccess::COOKIE, '/'));
    }

    public function startNew(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:255']]);
        $digest = DraftAccess::digest($request);

        abort_if($digest !== null && (CheckoutController::receiptForToken($digest)['reference'] ?? null) !== $data['reference'],
            409, 'Sesi pendaftaran telah berubah. Muat ulang halaman untuk melanjutkan.');

        return response()->json(['receipt' => null])->withCookie(cookie()->forget(DraftAccess::COOKIE, '/'));
    }

    public function amend(Request $request): JsonResponse
    {
        $data = $request->validate(['suffix' => ['required', 'string', 'max:255'], 'reference' => ['required', 'string', 'max:255'],
            'contact' => ['required', 'string', 'max:32']]);
        ProgramRules::challenge($request, 'draft');
        $code = ProgramRules::code($data['suffix']);
        $rateKey = 'trip-amend:'.hash('sha256', $code);
        abort_if(RateLimiter::tooManyAttempts($rateKey, 8), 429, 'Terlalu banyak percobaan. Coba lagi nanti atau hubungi panitia.');
        $token = DraftAccess::token();
        $state = DB::transaction(function () use ($request, $data, $code, $token): ?array {
            abort_if(DraftAccess::current($request, lock: true) !== null, 409, 'Anda masih memiliki draf.');
            abort_unless(ProgramRules::open(ProgramSetting::query()->findOrFail(1)), 409, 'Pendaftaran sedang ditutup. Hubungi panitia.');
            $registration = Registration::query()->where('agency_code', $code)->where('active', true)
                ->where('reference', strtoupper(trim($data['reference'])))->lockForUpdate()->first();
            if ($registration === null || AdminPhone::normalize($data['contact']) !== $registration->whatsapp_contact) {
                return null;
            }
            $draft = RegistrationRevision::begin($registration, $token);

            return DraftEditor::state($draft);
        });
        if ($state === null) {
            RateLimiter::hit($rateKey, 3600);
            abort(422, 'Kode, nomor referensi, atau nomor HP tidak cocok. Hubungi panitia jika lupa.');
        }
        RateLimiter::clear($rateKey);

        return response()->json(['draft' => $state], 201)->withCookie(DraftAccess::cookie($request, $token));
    }

    /** @param callable(RegistrationDraft): void $operation */
    private function change(Request $request, callable $operation): JsonResponse
    {
        return DB::transaction(function () use ($request, $operation): JsonResponse {
            $draft = DraftAccess::required($request);
            $operation($draft);

            return response()->json(['draft' => DraftEditor::state($draft)]);
        }, attempts: 3);
    }
}
