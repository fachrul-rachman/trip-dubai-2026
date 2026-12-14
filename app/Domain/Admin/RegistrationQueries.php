<?php

namespace App\Domain\Admin;

use App\Models\Participant;
use App\Models\Registration;
use App\Models\TripDocument;
use Illuminate\Database\Eloquent\Builder;

final class RegistrationQueries
{
    /** @return Builder<Participant> */
    public static function participants(Registration $registration): Builder
    {
        return Participant::query()->where('registration_id', $registration->getKey())->orderBy('slot');
    }

    /** @return Builder<TripDocument> */
    public static function documents(Registration $registration): Builder
    {
        return TripDocument::query()->where(fn ($query) => $query->where('registration_id', $registration->getKey())
            ->orWhereIn('participant_id', Participant::query()->where('registration_id', $registration->getKey())->select('id')));
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return Builder<Registration>
     */
    public static function filter(array $filters): Builder
    {
        $query = Registration::query();
        if (! empty($filters['position'])) {
            $query->where('position', $filters['position']);
        }
        if (in_array($filters['state'] ?? null, ['active', 'cancelled'], true)) {
            $query->where('active', $filters['state'] === 'active');
        }

        if (! empty($filters['category']) || ! empty($filters['trip'])) {
            $participants = Participant::query()->select('registration_id');
            if (! empty($filters['category'])) {
                $participants->where('category', $filters['category']);
            }
            if (! empty($filters['trip'])) {
                $participants->where('trip', $filters['trip']);
            }
            $query->whereIn('id', $participants);
        }

        if (! empty($filters['documents'])) {
            $documents = TripDocument::query()->leftJoin('document_reviews', function ($join): void {
                $join->on('document_reviews.document_id', '=', 'documents.id')->on('document_reviews.document_version', '=', 'documents.version');
            })->where('documents.type', 'transfer_proof');
            if ($filters['documents'] === 'manual_review') {
                $documents->where('ai_status', 'manual_review')->where(fn ($rows) => $rows->whereNull('document_reviews.checked')->orWhere('document_reviews.checked', false));
            } else {
                $documents->where(fn ($rows) => $rows->whereNull('document_reviews.checked')->orWhere('document_reviews.checked', false));
            }
            $query->whereIn('id', $documents->whereNotNull('registration_id')->select('registration_id'));
        }

        if (($filters['payment'] ?? null) === 'none') {
            $query->where('payable_total', 0);
        }
        if (($filters['payment'] ?? null) === 'with_proof') {
            $query->where('payable_total', '>', 0)->whereIn('id', TripDocument::query()
                ->where('type', 'transfer_proof')->whereNotNull('registration_id')->select('registration_id'));
        }

        $term = $filters['search'] ?? '';
        if ($term !== '') {
            $ids = [];
            foreach ((clone $query)->select(['id', 'reference', 'agency_code', 'owner_name'])->cursor() as $registration) {
                if (mb_stripos($registration->agency_code, $term) !== false || mb_stripos($registration->reference, $term) !== false
                    || mb_stripos($registration->owner_name, $term) !== false) {
                    $ids[] = (int) $registration->getKey();
                }
            }
            foreach (Participant::query()->whereIn('registration_id', (clone $query)->select('id'))->select(['registration_id', 'name'])->cursor() as $participant) {
                if ($participant->name !== null && mb_stripos($participant->name, $term) !== false) {
                    $ids[] = (int) $participant->registration_id;
                }
            }
            $query->whereIntegerInRaw('id', array_unique($ids));
        }

        return $query;
    }
}
