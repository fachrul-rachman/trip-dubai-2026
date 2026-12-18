<?php

namespace App\Http\Controllers\Registration;

use App\Domain\Registration\DocumentStorage;
use App\Models\Participant;
use App\Models\RegistrationExportGrant;
use App\Models\TripDocument;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class TravelDocumentController
{
    public function __invoke(int $grant, int $document, int $version): Response
    {
        $access = RegistrationExportGrant::query()->whereKey($grant)->firstOrFail();
        abort_unless($access->available(), 404, 'Akses foto sudah dicabut atau berakhir.');

        $photo = TripDocument::query()->whereKey($document)->where('version', $version)
            ->where(fn ($query) => $query->whereNotNull('registration_id')
                ->orWhereIn('participant_id', Participant::query()->whereNotNull('registration_id')->select('id')))
            ->firstOrFail();

        $response = DocumentStorage::travelView($photo);
        DB::table('audit_events')->insert([
            'admin_id' => null,
            'action' => 'registration_export.document_viewed',
            'subject_type' => 'document',
            'subject_id' => $document,
            'details' => json_encode(['export_id' => $grant], JSON_THROW_ON_ERROR),
        ]);

        return $response;
    }
}
