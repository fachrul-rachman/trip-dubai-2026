<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\RewardImport;
use App\Domain\Admin\RewardWorkbook;
use App\Domain\Registration\Position;
use App\Domain\Registration\ProgramRules;
use App\Models\RewardEligibility;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** @phpstan-import-type ReviewedRow from RewardImport */
final class RewardController
{
    private const SESSION_KEY = 'admin.reward_preview';

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'position' => ['nullable', Rule::enum(Position::class)],
            'registered' => ['nullable', Rule::in(['yes', 'no'])],
        ]);
        $input = $request->query('search');
        $search = is_string($input) ? mb_substr(trim($input), 0, 100) : '';
        $query = RewardEligibility::query()->orderBy('agency_code');
        if (! empty($filters['position'])) {
            $query->where('position', $filters['position']);
        }
        if (! empty($filters['registered'])) {
            $query->whereExists(function ($registrations): void {
                $registrations->selectRaw('1')->from('registrations')->where('active', true)
                    ->whereColumn('registrations.reward_eligibility_id', 'reward_eligibilities.id');
            }, not: $filters['registered'] === 'no');
        }

        if ($search !== '') {
            $pattern = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn ($where) => $where->where('agency_code', 'ilike', $pattern)->orWhere('owner_name', 'ilike', $pattern));
        }

        return Inertia::render('admin/rewards', [
            'rewards' => $query->paginate(20, ['id', 'agency_code', 'owner_name', 'position', 'allocation'])
                ->appends(['search' => $search, ...$filters])
                ->through(fn (RewardEligibility $reward) => [...$reward->toArray(), 'revision' => RewardImport::revision($reward)]),
            'search' => $search,
            'filters' => $filters,
            'preview' => $this->storedPreview($request),
            'notice' => $request->session()->get('admin_notice'),
        ]);
    }

    public function template(RewardWorkbook $workbook): StreamedResponse
    {
        return response()->streamDownload($workbook->writeTemplate(...), 'templat-data-reward.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function store(Request $request, RewardImport $import): RedirectResponse
    {
        $row = $this->manualRow($request);
        $rows = $import->preview([$row]);

        if ($rows[0]['status'] !== 'add') {
            throw ValidationException::withMessages(['suffix' => $rows[0]['errors'][0] ?? 'Kode AZHR ini sudah terdaftar di Data Reward.']);
        }

        try {
            $import->commit($rows, false, (int) $request->user('admin')?->getAuthIdentifier());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['suffix' => $exception->getMessage()]);
        }

        return to_route('admin.rewards.index')->with('admin_notice', 'Penerima reward berhasil ditambahkan.');
    }

    public function update(Request $request, RewardEligibility $reward, RewardImport $import): RedirectResponse
    {
        $returnUrl = route('admin.rewards.index', Arr::only($request->query(), ['search', 'position', 'registered', 'page']));
        try {
            $validated = $request->validate(['revision' => ['required', 'string', 'size:64']]);
            $row = $this->manualRow($request);
            $import->update($reward, $row, $validated['revision'], (int) $request->user('admin')?->getAuthIdentifier());
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($returnUrl);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['revision' => $exception->getMessage()])->redirectTo($returnUrl);
        }

        $request->session()->forget(self::SESSION_KEY);

        return redirect($returnUrl)->with('admin_notice', 'Data reward berhasil diperbarui.');
    }

    /** @return array{number: int, cells: array<string, mixed>, hasFormula: bool} */
    private function manualRow(Request $request): array
    {
        $data = $request->validate([
            'suffix' => ['required', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
            'position' => ['required', Rule::enum(Position::class)],
            'allocation' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'suffix.*' => 'Isi bagian kode setelah AZHR dengan angka.',
            'owner_name.*' => 'Isi nama resmi penerima reward.',
            'position.*' => 'Pilih posisi penerima reward.',
            'allocation.*' => 'Isi jatah reward dengan bilangan bulat positif.',
        ]);

        $code = ProgramRules::code($data['suffix']);

        return [
            'number' => 1,
            'cells' => ['A' => $code, 'B' => $data['owner_name'], 'C' => $data['position'], 'D' => (int) $data['allocation']],
            'hasFormula' => false,
        ];
    }

    public function preview(Request $request, RewardWorkbook $workbook, RewardImport $import): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);
        $request->validate([
            'workbook' => ['required', 'file', 'extensions:xlsx', 'max:'.RewardWorkbook::MAX_KILOBYTES],
        ], ['workbook.*' => 'Pilih berkas XLSX dari templat, maksimal 2 MB.']);

        $file = $request->file('workbook');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['workbook' => 'Berkas XLSX tidak ditemukan.']);
        }

        try {
            $rows = $import->preview($workbook->read($file->getPathname()));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['workbook' => $exception->getMessage()]);
        }

        $request->session()->put(self::SESSION_KEY, Crypt::encryptString(json_encode([
            'token' => Str::random(40),
            'expires' => now()->addMinutes(15)->timestamp,
            'rows' => $rows,
        ], JSON_THROW_ON_ERROR)));

        return to_route('admin.rewards.index');
    }

    public function commit(Request $request, RewardImport $import): RedirectResponse
    {
        $request->validate([
            'preview_token' => ['required', 'string', 'size:40'],
            'confirm_updates' => ['required', 'boolean'],
        ], ['preview_token.*' => 'Buat pratinjau baru sebelum menyimpan.', 'confirm_updates.*' => 'Periksa persetujuan perubahan.']);

        $preview = $this->storedPreview($request);
        if ($preview === null || ! hash_equals($preview['token'], $request->string('preview_token')->toString())) {
            throw ValidationException::withMessages(['preview_token' => 'Pratinjau sudah berakhir. Unggah berkas kembali.']);
        }

        try {
            $changed = $import->commit($preview['rows'], $request->boolean('confirm_updates'), (int) $request->user('admin')?->getAuthIdentifier());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['preview_token' => $exception->getMessage()]);
        }

        $request->session()->forget(self::SESSION_KEY);

        return to_route('admin.rewards.index')->with('admin_notice', "$changed baris data reward berhasil disimpan.");
    }

    /** @return array{token: string, expires: int, rows: list<ReviewedRow>}|null */
    private function storedPreview(Request $request): ?array
    {
        $encrypted = $request->session()->get(self::SESSION_KEY);
        if (! is_string($encrypted)) {
            return null;
        }

        try {
            /** @var array{token: string, expires: int, rows: list<ReviewedRow>} $preview */
            $preview = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
            if ($preview['expires'] > now()->timestamp) {
                return $preview;
            }
        } catch (DecryptException|JsonException) {
            // Treat a preview from an obsolete encryption key or app version as expired.
        }

        $request->session()->forget(self::SESSION_KEY);

        return null;
    }
}
