<?php

namespace App\Http\Controllers\Registration;

use App\Domain\Registration\DocumentStorage;
use App\Domain\Registration\DraftAccess;
use App\Domain\Registration\DraftEditor;
use App\Domain\Registration\ProgramRules;
use App\Domain\Registration\Screening;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DocumentController
{
    public function upload(Request $request, int $slot, string $type): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:8192']], ['image.*' => 'Pilih foto JPEG, PNG, atau WebP dengan ukuran maksimal 8 MB.']);
        ProgramRules::challenge($request, 'upload');
        $draft = DraftAccess::current($request) ?? abort(410, DraftAccess::MISSING);
        abort_if($draft->privacy_accepted_at === null, 422, 'Setujui pemberitahuan privasi sebelum mengunggah foto.');
        $this->target($draft, $slot, $type);
        $file = $request->file('image');
        abort_unless($file instanceof UploadedFile, 422, 'Pilih foto terlebih dahulu.');
        $key = DocumentStorage::store($file);

        return DB::transaction(function () use ($request, $slot, $type, $key): JsonResponse {
            $draft = DraftAccess::required($request);
            abort_unless(DB::table('trip_storage_objects')->where('object_key', $key)->lockForUpdate()->first() !== null, 409, 'Unggah ulang foto.');
            $scope = $this->target($draft, $slot, $type);
            $document = $scope->lockForUpdate()->first();
            if ($document === null) {
                $owner = $slot === 0
                    ? ['registration_draft_id' => $draft->getKey()]
                    : ['participant_id' => DraftEditor::slots($draft)->where('slot', $slot)->firstOrFail()->getKey()];
                $document = new TripDocument;
                $document->forceFill([...$owner, 'type' => $type, 'object_key' => $key, 'version' => 1, 'ai_status' => 'pending'])->saveOrFail();
                Screening::queue($document);
            } else {
                $document->setAttribute('object_key', $key);
                Screening::invalidate($document, $draft->privacy_accepted_at !== null);
            }

            return response()->json(['draft' => DraftEditor::state($draft)]);
        }, attempts: 3);
    }

    public function remove(Request $request, int $slot, string $type): JsonResponse
    {
        return DB::transaction(function () use ($request, $slot, $type): JsonResponse {
            $draft = DraftAccess::required($request);
            $this->target($draft, $slot, $type)->delete();

            return response()->json(['draft' => DraftEditor::state($draft)]);
        });
    }

    public function show(Request $request, int $slot, string $type): StreamedResponse
    {
        $draft = DraftAccess::current($request) ?? abort(404, 'Foto tidak tersedia.');

        return DocumentStorage::view($this->target($draft, $slot, $type)->firstOrFail());
    }

    public function consent(Request $request): JsonResponse
    {
        $request->validate(['privacy' => ['accepted'], 'authority' => ['accepted']], [
            'privacy.accepted' => 'Baca dan setujui pemberitahuan privasi.',
            'authority.accepted' => 'Konfirmasi bahwa Anda berwenang memberikan data peserta.',
        ]);

        return DB::transaction(function () use ($request): JsonResponse {
            $draft = DraftAccess::required($request);
            if ($draft->privacy_accepted_at === null) {
                $draft->forceFill(['privacy_accepted_at' => now()])->saveOrFail();
            }

            TripDocument::query()->whereIn('participant_id', DraftEditor::slots($draft)->pluck('id'))
                ->where('ai_status', 'pending')->lockForUpdate()->each(Screening::queue(...));

            return response()->json(['draft' => DraftEditor::state($draft)]);
        });
    }

    /** @return Builder<TripDocument> */
    private function target(RegistrationDraft $draft, int $slot, string $type): Builder
    {
        if ($slot === 0) {
            abort_unless($type === 'transfer_proof' && $draft->payment_locked_at !== null, 404, 'Foto tidak tersedia.');

            return TripDocument::query()->where('registration_draft_id', $draft->getKey())->where('type', $type);
        }

        abort_unless(in_array($type, DraftEditor::TYPES, true), 404, 'Foto tidak tersedia.');
        $participant = DraftEditor::slots($draft)->where('slot', $slot)->firstOrFail();

        return TripDocument::query()->where('participant_id', $participant->getKey())->where('type', $type);
    }
}
