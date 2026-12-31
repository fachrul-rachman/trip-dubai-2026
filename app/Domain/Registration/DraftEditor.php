<?php

namespace App\Domain\Registration;

use App\Domain\Admin\AdminPhone;
use App\Models\Participant;
use App\Models\ProgramSetting;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class DraftEditor
{
    public const REQUIRED_TYPES = ['ktp', 'kk', 'passport', 'portrait'];

    public const TYPES = [...self::REQUIRED_TYPES, 'birth_certificate'];

    /** @return Builder<Participant> */
    public static function slots(RegistrationDraft $draft): Builder
    {
        return Participant::query()->where('registration_draft_id', $draft->getKey())->orderBy('slot');
    }

    /** @return array<string, string> */
    public static function data(Participant $participant): array
    {
        return [...['name' => '', 'nik' => '', 'kk_number' => '', 'passport_number' => '', 'gender' => ''], ...($participant->draft_input ?? [])];
    }

    /** @return array{name: string, nik: string, kk_number: string, passport_number: string, gender: string}|null */
    public static function identity(Participant $participant): ?array
    {
        $data = self::data($participant);
        if ($data['name'] === '' || Gender::tryFrom($data['gender']) === null) {
            return null;
        }

        try {
            return [
                'name' => $data['name'],
                'nik' => Identity::civilNumber($data['nik'] ?? ''),
                'kk_number' => Identity::civilNumber($data['kk_number'] ?? ''),
                'passport_number' => Identity::passport($data['passport_number'] ?? ''),
                'gender' => $data['gender'],
            ];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function ready(Participant $participant, bool $verified = false): bool
    {
        return $participant->trip !== null && self::identity($participant) !== null
            && self::documentQuery($participant, $verified)->count() === count(self::REQUIRED_TYPES);
    }

    /** @return Builder<TripDocument> */
    private static function documentQuery(Participant $participant, bool $verified): Builder
    {
        $query = TripDocument::query()->where('participant_id', $participant->getKey())->whereIn('type', self::REQUIRED_TYPES);

        return $verified ? $query->whereIn('ai_status', ['valid', 'manual_review']) : $query;
    }

    public static function resize(RegistrationDraft $draft, int $selfFunded, bool $confirmRemoval): void
    {
        $total = $draft->reward_allocation + $selfFunded;
        if ($total < max(1, $draft->original_count) || $total > max(ProgramRules::limit(), $draft->original_count)) {
            throw ValidationException::withMessages(['count' => 'Periksa jumlah peserta atau hubungi panitia.']);
        }

        $participants = self::slots($draft)->get()->keyBy('slot');
        $removed = $participants->filter(fn (Participant $participant) => $participant->slot > $total);
        if ($removed->isNotEmpty() && ! $confirmRemoval) {
            throw ValidationException::withMessages(['confirm_removal' => 'Setujui penghapusan data peserta yang dikurangi.']);
        }

        if ($removed->isNotEmpty()) {
            TripDocument::query()->whereIn('participant_id', $removed->modelKeys())->delete();
            Participant::query()->whereKey($removed->modelKeys())->delete();
        }

        for ($slot = 1; $slot <= $total; $slot++) {
            if ($participants->has($slot)) {
                continue;
            }

            $participant = new Participant;
            $participant->forceFill([
                'registration_draft_id' => $draft->getKey(),
                'slot' => $slot,
                'category' => $slot <= $draft->reward_allocation ? 'reward' : 'self_funded',
                'draft_input' => $slot === 1 && $draft->owner_name !== null ? [...self::data($participant), 'name' => $draft->owner_name] : self::data($participant),
            ])->saveOrFail();
        }

        $draft->forceFill(['cursor' => min($draft->cursor, $total), 'step' => 'participants'])->saveOrFail();
    }

    /** @return array{participants: list<array{slot: int, category: string, trip: string, full_price: int, subsidy: int, payable: int}>, total: int} */
    public static function quote(RegistrationDraft $draft, ProgramSetting $settings, bool $verified = false): array
    {
        $phone = AdminPhone::normalize($draft->whatsapp_contact ?? '');
        if ($phone === null || $draft->position === null) {
            throw ValidationException::withMessages(['draft' => 'Lengkapi posisi dan nomor HP.']);
        }

        $slots = self::slots($draft)->get();
        $trips = [];
        foreach ($slots as $participant) {
            if (! self::ready($participant, $verified) || $participant->trip === null) {
                throw ValidationException::withMessages(['draft' => $verified
                    ? 'Pastikan semua foto selesai diperiksa dan perbaiki foto yang bermasalah.'
                    : "Lengkapi pilihan perjalanan, identitas, dan foto peserta {$participant->slot}."]);
            }

            $trips[] = $participant->trip;
        }

        if (! self::validParticipantCount($draft, count($trips))) {
            throw ValidationException::withMessages(['draft' => 'Periksa kembali jumlah peserta.']);
        }

        if ($draft->amends_registration_id !== null) {
            $original = Registration::query()->findOrFail($draft->amends_registration_id);
            $oldLines = $original->quote['participants'] ?? [];
            abort_unless(count($oldLines) === $draft->original_count, 409, 'Rincian biaya sebelumnya perlu diperiksa panitia.');
            $additionalTrips = array_slice($trips, $draft->original_count);
            if ($additionalTrips === []) {
                return ['participants' => $oldLines, 'total' => 0];
            }
            $additional = $settings->pricing()->quote($additionalTrips, max(0, $draft->reward_allocation - $draft->original_count));
            abort_if($additional['total'] > PHP_INT_MAX - $original->payable_total, 409, 'Jumlah biaya perlu diperiksa panitia.');
            foreach ($additional['participants'] as $line) {
                $line['slot'] += $draft->original_count;
                $oldLines[] = $line;
            }

            return ['participants' => $oldLines, 'total' => $additional['total']];
        }

        return $settings->pricing()->quote($trips, $draft->reward_allocation);
    }

    private static function validParticipantCount(RegistrationDraft $draft, int $count): bool
    {
        return $count > 0 && $count >= max($draft->reward_allocation, $draft->original_count) && $count <= max(ProgramRules::limit(), $draft->original_count);
    }

    /** @return array<string, mixed> */
    public static function state(RegistrationDraft $draft): array
    {
        Screening::refreshManualReview($draft);
        $participants = self::slots($draft)->get();
        $documents = TripDocument::query()->whereIn('participant_id', $participants->modelKeys())->get()->groupBy('participant_id');
        $proof = TripDocument::query()->where('registration_draft_id', $draft->getKey())->first();
        $previousTransfers = $draft->amends_registration_id === null ? [] : RegistrationRevision::previousTransfers($draft)
            ->orderBy('id')->get()->map(fn (TripDocument $transfer): array => [
                'id' => $transfer->getKey(),
                'date' => $draft->previous_transfer_dates[$transfer->getKey()] ?? $transfer->transfer_date,
            ])->all();
        $rows = $participants->map(fn (Participant $participant) => self::participantState(
            $participant, $documents->get($participant->getKey(), collect())
        ))->values();

        return [
            'code' => $draft->agency_code,
            'position' => $draft->position?->value,
            'contact' => $draft->whatsapp_contact ?? '',
            'allocation' => $draft->reward_allocation,
            'original_count' => $draft->original_count,
            'cursor' => $draft->cursor,
            'step' => $draft->step,
            'expires_at' => $draft->expires_at->toIso8601String(),
            'consent' => $draft->privacy_accepted_at !== null,
            'locked' => $draft->payment_locked_at !== null,
            'summary_ready' => $draft->payment_locked_at !== null || (
                $draft->position !== null
                && AdminPhone::normalize($draft->whatsapp_contact ?? '') !== null
                && self::validParticipantCount($draft, $rows->count())
                && $rows->every(fn (array $row): bool => $row['complete'])
            ),
            'transfer_sender_name' => $draft->transfer_sender_name,
            'transfer_date' => $draft->transfer_date,
            'previous_transfers' => $previousTransfers,
            'participants' => $rows->all(),
            'proof' => $proof === null ? null : self::documentState($proof),
        ];
    }

    /**
     * @param  Collection<int, TripDocument>  $documents
     * @return array<string, mixed>
     */
    private static function participantState(Participant $participant, Collection $documents): array
    {
        return [
            'slot' => $participant->slot,
            'category' => $participant->category,
            'trip' => $participant->trip?->value,
            'data' => self::data($participant),
            'complete' => $participant->trip !== null && self::identity($participant) !== null && $documents->whereIn('type', self::REQUIRED_TYPES)->count() === count(self::REQUIRED_TYPES),
            'documents' => $documents->mapWithKeys(fn (TripDocument $document) => [$document->type => self::documentState($document)])->all(),
        ];
    }

    /** @return array{status: string, message: string|null} */
    public static function documentState(TripDocument $document): array
    {
        $message = $document->ai_status === 'manual_review' && $document->type !== 'transfer_proof'
            ? 'Foto tersimpan. Anda dapat melanjutkan.'
            : $document->correction_message;

        return ['status' => $document->ai_status, 'message' => $message];
    }
}
