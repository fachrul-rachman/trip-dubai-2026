<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\RegistrationExport;
use App\Domain\Admin\RegistrationQueries;
use App\Domain\Registration\DocumentStorage;
use App\Domain\Registration\Gender;
use App\Domain\Registration\Identity;
use App\Domain\Registration\Position;
use App\Domain\Registration\Screening;
use App\Domain\Registration\Trip;
use App\Models\Participant;
use App\Models\Registration;
use App\Models\RegistrationExportGrant;
use App\Models\TripDocument;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RegistrationsController
{
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        $page = RegistrationQueries::filter($filters)->latest('id')->paginate(20)->withQueryString()->through(fn (Registration $registration) => [
            'reference' => $registration->reference, 'code' => $registration->agency_code, 'owner' => $registration->owner_name,
            'position' => $registration->position->value, 'total' => $registration->payable_total, 'active' => $registration->active,
        ]);

        return Inertia::render('admin/registrations', [
            'page' => $page, 'filters' => $filters,
            'export_url' => route('admin.registrations.export', $filters, absolute: false),
            'export_csrf' => $request->session()->token(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        [$grant, $file] = DB::transaction(function () use ($request, $filters): array {
            $grant = RegistrationExportGrant::query()->create([
                'admin_id' => $this->actor($request),
                'expires_at' => now()->addDays(90),
            ]);
            $file = RegistrationExport::build($filters, $grant);
            AdminAudit::record($this->actor($request), 'registrations.exported', 'registration_export', (int) $grant->getKey(), array_keys(array_filter($filters)));

            return [$grant, $file];
        });

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, $grant->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function exportAccess(Request $request): Response
    {
        $page = RegistrationExportGrant::query()->latest('id')->paginate(20)->through(fn (RegistrationExportGrant $grant) => [
            'id' => $grant->getKey(),
            'filename' => $grant->filename(),
            'expires_at' => $grant->expires_at->toIso8601String(),
            'revoked_at' => $grant->revoked_at?->toIso8601String(),
            'available' => $grant->available(),
        ]);

        return Inertia::render('admin/export-access', ['page' => $page, 'notice' => $request->session()->get('admin_notice')]);
    }

    public function revokeExport(Request $request, RegistrationExportGrant $grant): RedirectResponse
    {
        DB::transaction(function () use ($request, $grant): void {
            $revoked = RegistrationExportGrant::query()->whereKey($grant->getKey())->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            if ($revoked > 0) {
                AdminAudit::record($this->actor($request), 'registrations.export_revoked', 'registration_export', (int) $grant->getKey(), []);
            }
        });

        return to_route('admin.registrations.export-access')->with('admin_notice', 'Akses foto dari Excel ini telah dicabut.');
    }

    /** @return array<string, string|null> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'position' => ['nullable', Rule::enum(Position::class)],
            'trip' => ['nullable', Rule::enum(Trip::class)], 'category' => ['nullable', Rule::in(['reward', 'self_funded'])],
            'state' => ['nullable', Rule::in(['active', 'cancelled'])], 'payment' => ['nullable', Rule::in(['none', 'with_proof'])],
            'documents' => ['nullable', Rule::in(['manual_review', 'pending'])],
        ]);
    }

    public function show(Request $request, Registration $registration): Response
    {
        $docs = RegistrationQueries::documents($registration)->orderBy('id')->get();
        $proof = $docs->firstWhere('type', 'transfer_proof');
        $participants = RegistrationQueries::participants($registration)->get()->map(fn (Participant $participant) => [
            'slot' => $participant->slot, 'category' => $participant->category, 'trip' => $participant->trip?->value,
            'name' => $participant->name, 'nik' => $participant->nik, 'kk_number' => $participant->kk_number,
            'passport_number' => $participant->passport_number, 'gender' => $participant->gender,
            'documents' => $docs->where('participant_id', $participant->getKey())->map(fn (TripDocument $document) => [
                'id' => $document->getKey(), 'type' => $document->type, 'version' => $document->version,
            ])->values(),
        ]);

        return Inertia::render('admin/registration-detail', [
            'entry' => [
                'reference' => $registration->reference, 'code' => $registration->agency_code, 'owner' => $registration->owner_name,
                'position' => $registration->position->value, 'contact' => $registration->whatsapp_contact,
                'total' => $registration->payable_total, 'active' => $registration->active,
                'quote' => ['participants' => $registration->quote['participants'] ?? []],
                'transfer_sender_name' => $registration->transfer_sender_name, 'cancelled_at' => $registration->getAttribute('cancelled_at'),
            ],
            'participants' => $participants,
            'proof' => $proof === null ? null : [
                'id' => $proof->getKey(), 'type' => $proof->type, 'version' => $proof->version,
                'status' => $proof->ai_status, 'message' => $proof->correction_message,
                'review' => DB::table('document_reviews')->where('document_id', $proof->getKey())->first(),
                'amount' => $proof->payment_amount ?? $registration->payable_total,
                'sender' => $proof->payment_sender ?? $registration->transfer_sender_name,
                'transfer_date' => $proof->transfer_date,
            ],
            'additional_proofs' => $docs->where('type', 'transfer_proof')->skip(1)->map(fn (TripDocument $document) => [
                'id' => $document->getKey(), 'type' => $document->type, 'version' => $document->version,
                'status' => $document->ai_status, 'message' => $document->correction_message,
                'review' => DB::table('document_reviews')->where('document_id', $document->getKey())->first(),
                'amount' => $document->payment_amount, 'sender' => $document->payment_sender,
                'transfer_date' => $document->transfer_date,
            ])->values(),
            'notice' => $request->session()->get('admin_notice'),
        ]);
    }

    public function identity(Request $request, Registration $registration, int $slot): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'nik' => ['required', 'digits:16'], 'kk_number' => ['required', 'digits:16'],
            'passport_number' => ['required', 'string', 'max:32'], 'reason' => ['required', 'string', 'max:500'],
            'gender' => ['nullable', Rule::enum(Gender::class)], 'rerun' => ['required', 'boolean'],
        ], ['nik.*' => 'NIK harus terdiri dari 16 digit.', 'kk_number.*' => 'Nomor KK harus terdiri dari 16 digit.', 'reason.*' => 'Isi alasan perubahan.']);
        try {
            $data['passport_number'] = Identity::passport($data['passport_number']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['passport_number' => 'Masukkan nomor paspor yang valid.']);
        }

        try {
            DB::transaction(function () use ($request, $registration, $slot, $data): void {
                $current = $this->active($registration);
                $participant = RegistrationQueries::participants($current)->where('slot', $slot)->lockForUpdate()->firstOrFail();
                if ($slot === 1 && $participant->category === 'reward' && $data['name'] !== $participant->name) {
                    throw ValidationException::withMessages(['name' => 'Nama resmi pemilik reward perlu diselesaikan melalui data reward.']);
                }

                $fields = [];
                foreach (['name', 'nik', 'kk_number', 'passport_number', 'gender'] as $field) {
                    if (isset($data[$field]) && $participant->getAttribute($field) !== $data[$field]) {
                        $fields[] = $field;
                        $participant->setAttribute($field, $data[$field]);
                    }
                }
                if ($fields === []) {
                    return;
                }

                $participant->saveOrFail();
                if ($slot === 1 && in_array('name', $fields, true)) {
                    $current->forceFill(['owner_name' => $participant->name])->saveOrFail();
                }
                foreach (['ktp' => 'nik', 'kk' => 'kk_number', 'passport' => 'passport_number'] as $type => $field) {
                    if (in_array('name', $fields, true) || in_array($field, $fields, true)) {
                        $document = TripDocument::query()->where('participant_id', $participant->getKey())->where('type', $type)->lockForUpdate()->first();
                        if ($document !== null) {
                            $this->resetDocument($document, (bool) $data['rerun']);
                        }
                    }
                }
                AdminAudit::record($this->actor($request), 'registration.identity_updated', 'participant', (int) $participant->getKey(), $fields, $data['reason']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['nik' => 'NIK atau nomor paspor sudah digunakan peserta aktif.']);
        }

        return $this->done($registration, 'Data peserta berhasil disimpan.');
    }

    public function document(Request $request, Registration $registration, int $document): StreamedResponse
    {
        $file = RegistrationQueries::documents($registration)->findOrFail($document);
        $response = DocumentStorage::view($file);
        AdminAudit::record($this->actor($request), 'document.viewed', 'document', $document, []);

        return $response;
    }

    public function replace(Request $request, Registration $registration, int $document): RedirectResponse
    {
        $data = $request->validate(['image' => ['required', 'file', 'max:8192'], 'reason' => ['required', 'string', 'max:500'], 'rerun' => ['required', 'boolean']], [
            'image.*' => 'Pilih foto yang valid, maksimal 8 MB.', 'reason.*' => 'Isi alasan penggantian foto.',
        ]);
        abort_unless($registration->active, 409, 'Pendaftaran sudah dibatalkan.');
        RegistrationQueries::documents($registration)->findOrFail($document);
        $file = $request->file('image');
        abort_unless($file instanceof UploadedFile, 422, 'Pilih foto pengganti.');
        $key = DocumentStorage::store($file);

        DB::transaction(function () use ($request, $registration, $document, $key, $data): void {
            $current = $this->active($registration);
            abort_unless(DB::table('trip_storage_objects')->where('object_key', $key)->lockForUpdate()->first() !== null, 409, 'Unggah ulang foto.');
            $record = RegistrationQueries::documents($current)->lockForUpdate()->findOrFail($document);
            $record->setAttribute('object_key', $key);
            $this->resetDocument($record, (bool) $data['rerun']);
            AdminAudit::record($this->actor($request), 'document.replaced', 'document', $document, ['object_key'], $data['reason']);
        });

        return $this->done($registration, 'Foto pengganti berhasil disimpan.');
    }

    public function checklist(Request $request, Registration $registration, int $document): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'checked' => ['required', 'boolean'], 'notes' => ['nullable', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $registration, $document, $data): void {
            $current = $this->active($registration);
            $record = RegistrationQueries::documents($current)->where('type', 'transfer_proof')->lockForUpdate()->findOrFail($document);
            abort_unless($record->version === (int) $data['version'], 409, 'Foto sudah berubah. Muat ulang rincian sebelum memeriksa.');
            DB::table('document_reviews')->updateOrInsert(['document_id' => $document], [
                'admin_id' => $this->actor($request), 'document_version' => $record->version, 'checked' => (bool) $data['checked'],
                'notes' => $data['notes'] ?? null, 'updated_at' => now()->toIso8601String(),
            ]);
            AdminAudit::record($this->actor($request), 'document.checklist_updated', 'document', $document, ['checked', 'notes']);
        });

        return $this->done($registration, 'Pemeriksaan dokumen berhasil disimpan.');
    }

    public function cancel(Request $request, Registration $registration): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'confirm' => ['accepted']], ['reason.*' => 'Isi alasan pembatalan.', 'confirm.accepted' => 'Konfirmasi pembatalan pendaftaran.']);
        DB::transaction(function () use ($request, $registration, $data): void {
            $current = $this->active($registration);
            $current->forceFill(['active' => false, 'cancelled_at' => now(), 'cancelled_by' => $this->actor($request), 'cancellation_reason' => $data['reason']])->saveOrFail();
            AdminAudit::record($this->actor($request), 'registration.cancelled', 'registration', (int) $current->getKey(), ['active'], $data['reason']);
        });

        return $this->done($registration, 'Pendaftaran dibatalkan. Selesaikan transfer yang terkait bersama panitia.');
    }

    private function resetDocument(TripDocument $document, bool $rerun): void
    {
        if ($document->type === 'transfer_proof') {
            DB::table('document_reviews')->where('document_id', $document->getKey())->delete();
        }
        Screening::invalidate($document, $rerun);
        if (! $rerun) {
            $document->forceFill(['ai_status' => 'manual_review', 'ai_reason' => 'admin_edit', 'correction_message' => 'Dokumen akan diperiksa panitia.'])->saveOrFail();
        }
    }

    private function active(Registration $registration): Registration
    {
        $current = Registration::query()->whereKey($registration->getKey())->lockForUpdate()->firstOrFail();
        abort_unless($current->active, 409, 'Pendaftaran sudah dibatalkan.');

        return $current;
    }

    private function actor(Request $request): int
    {
        return (int) $request->user('admin')?->getAuthIdentifier();
    }

    private function done(Registration $registration, string $message): RedirectResponse
    {
        return to_route('admin.registrations.show', $registration->reference)->with('admin_notice', $message);
    }
}
