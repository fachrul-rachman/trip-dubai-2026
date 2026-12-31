<?php

namespace App\Http\Controllers\Registration;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\AdminPhone;
use App\Domain\Registration\DraftAccess;
use App\Domain\Registration\DraftEditor;
use App\Domain\Registration\ProgramRules;
use App\Domain\Registration\RegistrationRevision;
use App\Domain\Registration\Screening;
use App\Models\ProgramSetting;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\RewardEligibility;
use App\Models\TripDocument;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CheckoutController
{
    public function summary(Request $request): JsonResponse
    {
        $draft = DraftAccess::current($request) ?? abort(410, DraftAccess::MISSING);
        $settings = ProgramSetting::query()->findOrFail(1);

        if ($draft->payment_locked_at !== null) {
            return response()->json($this->payment($draft, $settings));
        }

        $quote = DraftEditor::quote($draft, $settings);

        return response()->json([
            'quote' => $quote, 'signature' => $this->signature($quote, $settings), 'payment' => null,
            'can_submit' => ProgramRules::open($settings),
        ]);
    }

    public function lock(Request $request): JsonResponse
    {
        $request->validate(['signature' => ['required', 'string', 'size:64']]);

        return DB::transaction(function () use ($request): JsonResponse {
            $draft = DraftAccess::required($request);
            $settings = ProgramSetting::query()->sharedLock()->findOrFail(1);
            if ($draft->payment_locked_at === null) {
                $this->ensureEligible($draft);
                $this->ensureReady($draft, $settings);
                $quote = DraftEditor::quote($draft, $settings, verified: true);
                $this->verifySignature($request, $quote, $settings);
                abort_if($quote['total'] === 0, 422, 'Pendaftaran ini tidak memerlukan transfer.');
                abort_unless($settings->bank_account && $settings->bank_name && $settings->bank_holder && $settings->support_contact,
                    409, 'Rekening pembayaran belum tersedia. Hubungi panitia.');

                $draft->forceFill([
                    'step' => 'payment', 'payment_locked_at' => now(),
                    'locked_bank_account' => $settings->bank_account,
                    'locked_quote' => [...$quote, 'bank_name' => $settings->bank_name, 'bank_holder' => $settings->bank_holder,
                        'deadline' => $settings->closes_at?->toIso8601String(), 'support' => $settings->support_contact],
                ]);
                $this->saveWithReference($draft, 'payment_reference', 'D-');
            }

            return response()->json([...$this->payment($draft, $settings), 'draft' => DraftEditor::state($draft)]);
        }, attempts: 3);
    }

    public function saveTransferSender(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transfer_sender_name' => ['present', 'nullable', 'string', 'max:150', 'not_regex:/[\x00-\x1F\x7F]/'],
        ], ['transfer_sender_name.*' => 'Isi nama pemilik rekening pengirim dengan benar, maksimal 150 karakter.']);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $draft = DraftAccess::required($request);
            abort_if($draft->payment_locked_at === null, 422, 'Pendaftaran ini belum memiliki pembayaran.');
            $name = trim($data['transfer_sender_name'] ?? '');
            $draft->forceFill(['transfer_sender_name' => $name !== '' ? $name : null])->saveOrFail();

            return response()->json(['draft' => DraftEditor::state($draft)]);
        });
    }

    public function saveTransferDate(Request $request, ?int $proof = null): JsonResponse
    {
        $today = now('Asia/Jakarta')->toDateString();
        $data = $request->validate([
            'transfer_date' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01', 'before_or_equal:'.$today],
        ], ['transfer_date.*' => 'Isi tanggal transfer yang valid dan tidak melebihi hari ini.']);

        return DB::transaction(function () use ($request, $data, $proof): JsonResponse {
            $draft = DraftAccess::required($request);
            if ($proof === null) {
                abort_if($draft->payment_locked_at === null, 422, 'Pendaftaran ini belum memiliki pembayaran.');
                $draft->forceFill(['transfer_date' => $data['transfer_date']])->saveOrFail();
            } else {
                $previous = RegistrationRevision::previousTransfers($draft)->findOrFail($proof);
                if ($previous->transfer_date !== null && $data['transfer_date'] === null) {
                    throw ValidationException::withMessages(['transfer_date' => 'Isi tanggal transfer pengganti.']);
                }
                $dates = $draft->previous_transfer_dates ?? [];
                if ($previous->transfer_date === $data['transfer_date']) {
                    unset($dates[$proof]);
                } else {
                    $dates[$proof] = $data['transfer_date'];
                }
                $draft->forceFill(['previous_transfer_dates' => $dates])->saveOrFail();
            }

            return response()->json(['draft' => DraftEditor::state($draft)]);
        });
    }

    public function submit(Request $request): JsonResponse
    {
        $digest = DraftAccess::digest($request) ?? abort(410, DraftAccess::MISSING);
        $existing = self::receiptForToken($digest);
        if ($existing !== null) {
            return response()->json(['receipt' => $existing]);
        }

        $request->validate(['confirm' => ['accepted'], 'signature' => ['nullable', 'string', 'size:64']]);
        ProgramRules::challenge($request, 'submit');

        try {
            $receipt = DB::transaction(function () use ($request, $digest): array {
                $draft = DraftAccess::current($request, lock: true);
                if ($draft === null) {
                    return self::receiptForToken($digest) ?? abort(410, DraftAccess::MISSING);
                }

                $settings = ProgramSetting::query()->sharedLock()->findOrFail(1);
                $revision = $this->ensureEligible($draft);
                $this->ensureReady($draft, $settings);
                $proof = null;
                $sender = null;

                if ($draft->locked_quote === null) {
                    $quote = DraftEditor::quote($draft, $settings, verified: true);
                    $this->verifySignature($request, $quote, $settings);
                    abort_unless($quote['total'] === 0, 422, 'Buka tahap pembayaran sebelum mengirim pendaftaran.');
                } else {
                    $quote = $draft->locked_quote;
                    $sender = $draft->transfer_sender_name;
                    if ($sender === null) {
                        throw ValidationException::withMessages(['transfer_sender_name' => 'Isi nama pemilik rekening pengirim sebelum mengirim pendaftaran.']);
                    }
                    if ($draft->transfer_date === null) {
                        throw ValidationException::withMessages(['transfer_date' => 'Isi tanggal transfer sebelum mengirim pendaftaran.']);
                    }
                    $proof = TripDocument::query()->where('registration_draft_id', $draft->getKey())->lockForUpdate()->first();
                    abort_unless($proof !== null && in_array($proof->ai_status, ['valid', 'manual_review'], true), 422, 'Lengkapi pemeriksaan bukti transfer.');
                }

                $participants = DraftEditor::slots($draft)->lockForUpdate()->get();
                abort_unless($participants->count() === count($quote['participants']), 409, 'Jumlah peserta berbeda dari ringkasan. Hubungi panitia.');
                $identities = [];
                foreach ($participants as $participant) {
                    $identity = DraftEditor::identity($participant);
                    $line = $quote['participants'][$participant->slot - 1] ?? [];
                    abort_unless($identity !== null && DraftEditor::ready($participant, verified: true), 422, 'Lengkapi identitas dan pemeriksaan foto semua peserta.');
                    abort_unless($participant->trip?->value === ($line['trip'] ?? null) && $participant->category === ($line['category'] ?? null), 409, 'Pilihan peserta berubah. Periksa ringkasan atau hubungi panitia.');
                    $identities[$participant->slot] = $identity;
                }

                $contact = AdminPhone::normalize($draft->whatsapp_contact ?? '');
                abort_if($contact === null || $draft->position === null, 422, 'Periksa posisi dan nomor HP.');
                if ($revision !== null) {
                    $draft->setAttribute('whatsapp_contact', $contact);
                    RegistrationRevision::apply($draft, $revision, $quote, $identities, $proof, $sender);
                    $this->finish($draft, $revision, $settings);

                    return ['reference' => $revision->reference, 'payable' => $quote['total'] > 0, 'updated' => true];
                }
                $registration = new Registration;
                $registration->forceFill([
                    'submission_token_digest' => $digest,
                    'agency_code' => $draft->agency_code, 'reward_eligibility_id' => $draft->reward_eligibility_id,
                    'owner_name' => $identities[1]['name'], 'position' => $draft->position, 'whatsapp_contact' => $contact,
                    'reward_allocation' => $draft->reward_allocation, 'payable_total' => $quote['total'],
                    'quote' => $quote, 'bank_account' => $draft->locked_bank_account, 'transfer_sender_name' => $sender,
                ]);
                $this->saveWithReference($registration, 'reference', 'AMG-');

                foreach ($participants as $participant) {
                    $participant->fill($identities[$participant->slot])->forceFill([
                        'registration_id' => $registration->getKey(), 'registration_active' => true,
                        'registration_draft_id' => null, 'draft_input' => null,
                    ])->saveOrFail();
                }
                $proof?->forceFill(['registration_draft_id' => null, 'registration_id' => $registration->getKey(),
                    'payment_amount' => $quote['total'], 'payment_account' => $draft->locked_bank_account, 'payment_sender' => $sender,
                    'transfer_date' => $draft->transfer_date])->saveOrFail();

                $this->finish($draft, $registration, $settings);

                return self::receipt($registration);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $receipt = self::receiptForToken($digest);
            abort_if($receipt === null, 409, 'Kode, NIK, atau nomor paspor sudah digunakan. Periksa data atau hubungi panitia.');
        }

        return response()->json(['receipt' => $receipt]);
    }

    /** @return array{reference: string, payable: bool} */
    public static function receipt(Registration $registration): array
    {
        return ['reference' => $registration->reference, 'payable' => $registration->payable_total > 0];
    }

    /** @return array{reference: string, payable: bool, updated?: bool}|null */
    public static function receiptForToken(string $digest): ?array
    {
        $registration = Registration::query()->where('submission_token_digest', $digest)->first();
        if ($registration !== null) {
            return self::receipt($registration);
        }
        $update = DB::table('registration_updates')->join('registrations', 'registrations.id', '=', 'registration_updates.registration_id')
            ->where('registration_updates.token_digest', $digest)->first(['registrations.reference', 'registration_updates.payable']);

        return $update === null ? null : ['reference' => $update->reference, 'payable' => (bool) $update->payable, 'updated' => true];
    }

    private function saveWithReference(Registration|RegistrationDraft $record, string $column, string $prefix): void
    {
        $index = '"'.$record->getTable().'_'.$column.'_unique"';

        for ($attempt = 1; ; $attempt++) {
            try {
                $record->forceFill([$column => $prefix.Str::upper(Str::random(6))])->saveOrFail();

                return;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 5 || ! str_contains((string) ($exception->errorInfo[2] ?? ''), $index)) {
                    throw $exception;
                }
            }
        }
    }

    private function finish(RegistrationDraft $draft, Registration $registration, ProgramSetting $settings): void
    {
        if (! ProgramRules::open($settings) && $draft->exception_admin_id !== null) {
            AdminAudit::record($draft->exception_admin_id, 'payment_draft.exception_used', 'registration', (int) $registration->getKey(), []);
        }
        $draft->deleteOrFail();
    }

    private function ensureEligible(RegistrationDraft $draft): ?Registration
    {
        if ($draft->amends_registration_id !== null) {
            return RegistrationRevision::current($draft);
        }
        abort_if(Registration::query()->where('agency_code', $draft->agency_code)->where('active', true)->exists(),
            409, 'Kode ini tidak dapat dipakai. Hubungi panitia.');
        $reward = RewardEligibility::query()->where('agency_code', $draft->agency_code)->sharedLock()->first();
        abort_if($reward?->getKey() !== $draft->reward_eligibility_id || ($reward !== null && (
            $reward->allocation !== $draft->reward_allocation || $reward->owner_name !== $draft->owner_name || $reward->position !== $draft->position
        )), 409, 'Data reward berubah. Hubungi panitia sebelum melanjutkan.');

        return null;
    }

    private function canSubmit(RegistrationDraft $draft, ProgramSetting $settings): bool
    {
        return $draft->payment_hold_at === null && (ProgramRules::open($settings)
            || ($draft->payment_locked_at !== null && $draft->exception_until?->isFuture() === true));
    }

    private function ensureReady(RegistrationDraft $draft, ProgramSetting $settings): void
    {
        abort_unless($this->canSubmit($draft, $settings), 409, 'Pendaftaran belum bisa dikirim. Hubungi panitia. Jika sudah transfer, jangan transfer lagi.');
        abort_if($draft->privacy_accepted_at === null, 422, 'Setujui pemeriksaan foto dokumen dan konfirmasi kewenangan atas data peserta.');
        Screening::refreshManualReview($draft);
    }

    /** @param array<string, mixed> $quote */
    private function signature(array $quote, ProgramSetting $settings): string
    {
        return hash_hmac('sha256', json_encode([$quote, $settings->bank_name, $settings->bank_account,
            $settings->bank_holder, $settings->closes_at], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** @param array<string, mixed> $quote */
    private function verifySignature(Request $request, array $quote, ProgramSetting $settings): void
    {
        if (! hash_equals($this->signature($quote, $settings), $request->string('signature')->toString())) {
            throw ValidationException::withMessages(['signature' => 'Harga atau ketentuan berubah. Buka kembali ringkasan sebelum melanjutkan.']);
        }
    }

    /** @return array<string, mixed> */
    private function payment(RegistrationDraft $draft, ProgramSetting $settings): array
    {
        $quote = $draft->locked_quote ?? [];

        return [
            'quote' => $quote, 'signature' => null, 'can_submit' => $this->canSubmit($draft, $settings),
            'payment' => [
                'reference' => $draft->payment_reference, 'account' => $draft->payment_hold_at === null ? $draft->locked_bank_account : null,
                'name' => $draft->payment_hold_at === null ? ($quote['bank_name'] ?? null) : null,
                'holder' => $draft->payment_hold_at === null ? ($quote['bank_holder'] ?? null) : null,
                'deadline' => $quote['deadline'] ?? null, 'support' => $quote['support'] ?? null,
                'support_url' => ProgramRules::supportUrl($quote['support'] ?? null),
            ],
        ];
    }
}
