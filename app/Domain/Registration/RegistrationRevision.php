<?php

namespace App\Domain\Registration;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\RegistrationQueries;
use App\Models\Participant;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class RegistrationRevision
{
    public static function begin(Registration $registration, string $token): RegistrationDraft
    {
        abort_if(RegistrationDraft::query()->where('amends_registration_id', $registration->getKey())
            ->where(fn ($query) => $query->whereNotNull('payment_locked_at')->orWhere('expires_at', '>', now()))->exists(),
            409, 'Pembaruan data masih berlangsung. Lanjutkan pada browser sebelumnya atau hubungi panitia.');

        $people = RegistrationQueries::participants($registration)->get();
        $draft = new RegistrationDraft;
        $draft->forceFill([
            'token_digest' => hash('sha256', $token), 'agency_code' => $registration->agency_code,
            'reward_eligibility_id' => $registration->getAttribute('reward_eligibility_id'),
            'owner_name' => $registration->owner_name, 'position' => $registration->position,
            'whatsapp_contact' => $registration->whatsapp_contact, 'reward_allocation' => $registration->reward_allocation,
            'expires_at' => now()->addHours(24), 'cursor' => 1, 'step' => 'participants',
            'amends_registration_id' => $registration->getKey(), 'original_count' => $people->count(),
            'original_digest' => self::digest($registration),
        ])->saveOrFail();

        foreach ($people as $original) {
            $participant = new Participant;
            $participant->forceFill([
                'registration_draft_id' => $draft->getKey(), 'slot' => $original->slot,
                'category' => $original->category, 'trip' => $original->trip,
                'draft_input' => ['name' => $original->name, 'nik' => $original->nik, 'kk_number' => $original->kk_number,
                    'passport_number' => $original->passport_number, 'gender' => $original->gender ?? ''],
            ])->saveOrFail();
            foreach (TripDocument::query()->where('participant_id', $original->getKey())->get() as $photo) {
                $photo->replicate()->forceFill(['participant_id' => $participant->getKey()])->saveOrFail();
            }
        }

        if ($draft->reward_allocation > $draft->original_count) {
            DraftEditor::resize($draft, 0, false);
            $draft->forceFill(['cursor' => $draft->original_count + 1])->saveOrFail();
        }

        return $draft;
    }

    public static function increaseRewardAllocation(Registration $registration, int $allocation, int $adminId): void
    {
        $digest = self::digest($registration);
        $draft = RegistrationDraft::query()->where('amends_registration_id', $registration->getKey())
            ->whereNull('payment_locked_at')->where('expires_at', '>', now())->where('original_digest', $digest)
            ->lockForUpdate()->first();
        $previous = $registration->reward_allocation;
        $converted = RegistrationQueries::participants($registration)->where('slot', '<=', $allocation)
            ->where('category', 'self_funded')->get();
        foreach ($converted as $participant) {
            $participant->forceFill(['category' => 'reward'])->saveOrFail();
            AdminAudit::record($adminId, 'registration.reward_converted', 'participant', (int) $participant->getKey(), ['category']);
        }

        $quote = $registration->quote;
        $convertedSlots = $converted->pluck('slot')->all();
        foreach ($quote['participants'] ?? [] as $index => $line) {
            if (in_array($line['slot'], $convertedSlots, true)) {
                $quote['participants'][$index]['category'] = 'reward';
            }
        }
        $registration->forceFill(['reward_allocation' => $allocation, 'quote' => $quote])->saveOrFail();
        AdminAudit::record($adminId, 'registration.reward_allocation_increased', 'registration', (int) $registration->getKey(),
            ['reward_allocation'], "$previous → $allocation");

        if ($draft !== null) {
            DraftEditor::slots($draft)->where('slot', '<=', $allocation)->where('category', 'self_funded')->update(['category' => 'reward']);
            $count = DraftEditor::slots($draft)->count();
            $draft->forceFill(['reward_allocation' => $allocation, 'original_digest' => self::digest($registration->refresh())])->saveOrFail();
            DraftEditor::resize($draft, max(0, $count - $allocation), false);
        }
    }

    public static function current(RegistrationDraft $draft): Registration
    {
        $registration = Registration::query()->whereKey($draft->amends_registration_id)->lockForUpdate()->firstOrFail();
        abort_unless($registration->active && hash_equals((string) $draft->original_digest, self::digest($registration)),
            409, 'Data sebelumnya telah berubah. Hubungi panitia sebelum melanjutkan.');

        return $registration;
    }

    private static function digest(Registration $registration): string
    {
        return hash('sha256', serialize([
            $registration->getRawOriginal(),
            RegistrationQueries::participants($registration)->get()->map->getRawOriginal()->all(),
            RegistrationQueries::documents($registration)->whereNotNull('participant_id')->orderBy('id')->get()->map->getRawOriginal()->all(),
        ]));
    }

    /** @return Builder<TripDocument> */
    public static function previousTransfers(RegistrationDraft $draft): Builder
    {
        return TripDocument::query()->where('type', 'transfer_proof')->whereNotNull('registration_id')
            ->where('registration_id', $draft->amends_registration_id);
    }

    /**
     * @param  array<string, mixed>  $quote
     * @param  array<int, array<string, string>>  $identities
     */
    public static function apply(RegistrationDraft $draft, Registration $registration, array $quote, array $identities, ?TripDocument $proof, ?string $sender): void
    {
        $originals = RegistrationQueries::participants($registration)->get()->keyBy('slot');
        foreach (DraftEditor::slots($draft)->get() as $participant) {
            $original = $originals->get($participant->slot);
            if ($original === null) {
                $participant->fill($identities[$participant->slot])->forceFill([
                    'registration_id' => $registration->getKey(), 'registration_active' => true,
                    'registration_draft_id' => null, 'draft_input' => null,
                ])->saveOrFail();

                continue;
            }
            $original->fill($identities[$participant->slot])->saveOrFail();
            $photos = TripDocument::query()->where('participant_id', $participant->getKey())->get()->keyBy('type');
            foreach (TripDocument::query()->where('participant_id', $original->getKey())->get() as $existing) {
                $replacement = $photos->pull($existing->type);
                if ($replacement === null) {
                    $existing->deleteOrFail();

                    continue;
                }
                if ($existing->object_key !== $replacement->object_key || $existing->version !== $replacement->version) {
                    $existing->forceFill(array_intersect_key($replacement->getAttributes(), array_flip([
                        'object_key', 'ai_status', 'ai_model', 'ai_reason', 'ai_checked_at', 'correction_message',
                    ])))->forceFill(['version' => $existing->version + 1])->saveOrFail();
                }
                $replacement->deleteOrFail();
            }
            foreach ($photos as $photo) {
                $photo->forceFill(['participant_id' => $original->getKey()])->saveOrFail();
            }
        }

        foreach ($draft->previous_transfer_dates ?? [] as $id => $date) {
            self::previousTransfers($draft)->lockForUpdate()->findOrFail($id)->forceFill(['transfer_date' => $date])->saveOrFail();
        }

        if ($proof !== null) {
            // Snapshot legacy payment before increasing the registration total.
            foreach (TripDocument::query()->where('registration_id', $registration->getKey())->whereNull('payment_amount')->get() as $previous) {
                $previous->forceFill(['payment_amount' => $registration->payable_total, 'payment_account' => $registration->bank_account,
                    'payment_sender' => $registration->transfer_sender_name])->saveOrFail();
            }
            $proof->forceFill(['registration_draft_id' => null, 'registration_id' => $registration->getKey(),
                'payment_amount' => $quote['total'], 'payment_account' => $draft->locked_bank_account, 'payment_sender' => $sender,
                'transfer_date' => $draft->transfer_date])->saveOrFail();
        }
        $total = $registration->payable_total + $quote['total'];
        $registration->forceFill([
            'owner_name' => $identities[1]['name'], 'whatsapp_contact' => $draft->whatsapp_contact,
            'payable_total' => $total, 'quote' => [...$registration->quote, 'participants' => $quote['participants'], 'total' => $total],
            'bank_account' => $registration->bank_account ?? $draft->locked_bank_account,
            'transfer_sender_name' => $registration->transfer_sender_name ?? $sender,
        ])->saveOrFail();
        DB::table('registration_updates')->insert(['registration_id' => $registration->getKey(), 'token_digest' => $draft->token_digest,
            'payable' => $quote['total'] > 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_events')->insert(['action' => 'registration.public_updated', 'subject_type' => 'registration',
            'subject_id' => $registration->getKey(), 'details' => json_encode(['additional_participants' => count($identities) - $draft->original_count, 'additional_payable' => $quote['total']], JSON_THROW_ON_ERROR)]);
    }
}
