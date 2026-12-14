<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Registration\DocumentStorage;
use App\Domain\Registration\DraftAccess;
use App\Domain\Registration\DraftEditor;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProtectedDraftsController
{
    public function index(Request $request): Response
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = $data['search'] ?? '';
        $drafts = RegistrationDraft::query()->whereNotNull('payment_locked_at')->latest('payment_locked_at');
        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $drafts->where(fn ($query) => $query->where('agency_code', 'ilike', $pattern)->orWhere('payment_reference', 'ilike', $pattern));
        }
        $secret = $request->session()->pull('trip_recovery_link');

        return Inertia::render('admin/payment-drafts', [
            'drafts' => $drafts->paginate(15)->withQueryString()->through(fn (RegistrationDraft $draft) => [
                'id' => $draft->getKey(), 'reference' => $draft->payment_reference, 'code' => $draft->agency_code,
                'locked_at' => $draft->payment_locked_at?->toIso8601String(), 'total' => $draft->locked_quote['total'] ?? 0,
                'participant_count' => DraftEditor::slots($draft)->count(),
                'ready_count' => DraftEditor::slots($draft)->get()->filter(fn ($participant) => DraftEditor::ready($participant, verified: true))->count(),
                'proof' => TripDocument::query()->where('registration_draft_id', $draft->getKey())->value('ai_status'),
                'on_hold' => $draft->payment_hold_at !== null,
            ]),
            'search' => $search, 'recovery' => is_string($secret) ? Crypt::decryptString($secret) : null,
            'notice' => $request->session()->get('admin_notice'),
        ]);
    }

    public function proof(Request $request, RegistrationDraft $draft): StreamedResponse
    {
        abort_if($draft->payment_locked_at === null, 404);
        $document = TripDocument::query()->where('registration_draft_id', $draft->getKey())->firstOrFail();
        $response = DocumentStorage::view($document);
        AdminAudit::record($this->actor($request), 'document.viewed', 'document', (int) $document->getKey(), []);

        return $response;
    }

    public function grant(Request $request, RegistrationDraft $draft): RedirectResponse
    {
        $this->requireEnabled();
        $data = $request->validate(['verified' => ['accepted'], 'exception' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']], [
            'verified.accepted' => 'Konfirmasi bahwa identitas pemohon sudah diperiksa panitia.', 'reason.*' => 'Isi alasan pemulihan.',
        ]);
        $token = DraftAccess::token();
        DB::transaction(function () use ($request, $draft, $data, $token): void {
            $current = $this->locked($draft);
            DB::table('payment_draft_recoveries')->where('registration_draft_id', $current->getKey())->delete();
            DB::table('payment_draft_recoveries')->insert([
                'registration_draft_id' => $current->getKey(), 'admin_id' => $this->actor($request),
                'token_digest' => hash('sha256', $token), 'expires_at' => now()->addMinutes(15)->toIso8601String(),
            ]);
            if ($data['exception']) {
                $current->forceFill(['exception_until' => now()->addHour(), 'exception_admin_id' => $this->actor($request)])->saveOrFail();
                AdminAudit::record($this->actor($request), 'payment_draft.exception_granted', 'registration_draft', (int) $current->getKey(), ['exception_until'], $data['reason']);
            }
            AdminAudit::record($this->actor($request), 'payment_draft.recovery_granted', 'registration_draft', (int) $current->getKey(), [], $data['reason']);
        });

        return to_route('admin.payment-drafts.index')->with('trip_recovery_link', Crypt::encryptString(route('registration.recover.page').'#'.$token));
    }

    public function page(): Response
    {
        $this->requireEnabled();

        return Inertia::render('registration/recover');
    }

    public function recover(Request $request): JsonResponse
    {
        $this->requireEnabled();
        $data = $request->validate(['confirm' => ['accepted'], 'token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{64}\z/']]);
        $digest = hash('sha256', $data['token']);
        $new = DraftAccess::token();
        DB::transaction(function () use ($request, $digest, $new): void {
            $old = DraftAccess::current($request);
            $scope = DB::table('payment_draft_recoveries')->where('token_digest', $digest)->where('expires_at', '>', now()->toIso8601String());
            $issued = $scope->first();
            abort_if($issued === null, 410, 'Tautan pemulihan sudah berakhir. Hubungi panitia.');
            $current = $this->locked(RegistrationDraft::query()->whereKey($issued->registration_draft_id)->firstOrFail());
            abort_if($old !== null && $old->getKey() !== $current->getKey(), 409, 'Browser ini masih memiliki draf lain. Gunakan profil browser lain atau selesaikan draf tersebut.');
            abort_unless($scope->delete() === 1, 410, 'Tautan pemulihan sudah berakhir. Hubungi panitia.');
            $current->forceFill(['token_digest' => hash('sha256', $new)])->saveOrFail();
            AdminAudit::record((int) $issued->admin_id, 'payment_draft.recovery_used', 'registration_draft', (int) $current->getKey(), []);
        });

        return response()->json(['restored' => true])->withCookie(DraftAccess::cookie($request, $new));
    }

    public function hold(Request $request, RegistrationDraft $draft): RedirectResponse
    {
        $data = $request->validate(['hold' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']], ['reason.*' => 'Isi alasan perubahan status rekening.']);
        DB::transaction(function () use ($request, $draft, $data): void {
            $current = $this->locked($draft);
            $current->forceFill(['payment_hold_at' => $data['hold'] ? now() : null])->saveOrFail();
            AdminAudit::record($this->actor($request), 'payment_draft.account_hold_updated', 'registration_draft', (int) $current->getKey(), ['payment_hold_at'], $data['reason']);
        });

        return to_route('admin.payment-drafts.index')->with('admin_notice', 'Status rekening draf diperbarui.');
    }

    public function remove(Request $request, RegistrationDraft $draft): RedirectResponse
    {
        $this->requireEnabled();
        $data = $request->validate(['no_transfer' => ['accepted'], 'reason' => ['required', 'string', 'max:500']], [
            'no_transfer.accepted' => 'Periksa mutasi bank dan konfirmasi tidak ada transfer terkait.', 'reason.*' => 'Isi alasan penghapusan.',
        ]);
        DB::transaction(function () use ($request, $draft, $data): void {
            $current = $this->locked($draft);
            TripDocument::query()->where('registration_draft_id', $current->getKey())->delete();
            TripDocument::query()->whereIn('participant_id', DraftEditor::slots($current)->pluck('id'))->delete();
            AdminAudit::record($this->actor($request), 'payment_draft.removed', 'registration_draft', (int) $current->getKey(), [], $data['reason']);
            $current->deleteOrFail();
        });

        return to_route('admin.payment-drafts.index')->with('admin_notice', 'Draf pembayaran dihapus.');
    }

    private function requireEnabled(): void
    {
        abort_if(app()->isProduction() && ! config('trip.live_recovery'), 409, 'Pemulihan draf belum diaktifkan.');
    }

    private function locked(RegistrationDraft $draft): RegistrationDraft
    {
        return RegistrationDraft::query()->whereKey($draft->getKey())->whereNotNull('payment_locked_at')->lockForUpdate()->firstOrFail();
    }

    private function actor(Request $request): int
    {
        return (int) $request->user('admin')?->getAuthIdentifier();
    }
}
