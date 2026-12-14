<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Registration\Pricing;
use App\Models\ProgramSetting;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class SettingsController
{
    private const TIMEZONE = 'Asia/Jakarta';

    private const FORM_DATE = 'Y-m-d\TH:i';

    public function edit(Request $request): Response
    {
        $settings = ProgramSetting::query()->findOrFail(1);

        return Inertia::render('admin/settings', [
            'settings' => [
                'opens_at' => $settings->opens_at?->setTimezone(self::TIMEZONE)->format(self::FORM_DATE),
                'closes_at' => $settings->closes_at?->setTimezone(self::TIMEZONE)->format(self::FORM_DATE),
                'dubai_price' => (string) $settings->dubai_price,
                'umrah_extension_price' => (string) $settings->umrah_extension_price,
                'reward_subsidy' => (string) $settings->reward_subsidy,
                'bank_name' => $settings->bank_name,
                'bank_account' => $settings->bank_account,
                'bank_holder' => $settings->bank_holder,
                'support_contact' => $settings->support_contact,
            ],
            'notice' => $request->session()->get('admin_notice'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'opens_at' => ['nullable', 'required_with:closes_at', 'date_format:'.self::FORM_DATE],
            'closes_at' => ['nullable', 'required_with:opens_at', 'date_format:'.self::FORM_DATE, 'after:opens_at'],
            'dubai_price' => ['required', 'integer', 'min:0'],
            'umrah_extension_price' => ['required', 'integer', 'min:0'],
            'reward_subsidy' => ['required', 'integer', 'min:0'],
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_account' => ['required', 'string', 'regex:/\A[0-9]{1,32}\z/'],
            'bank_holder' => ['required', 'string', 'max:150'],
            'support_contact' => ['required', 'string', 'max:150'],
        ], [
            'opens_at.*' => 'Isi tanggal dan waktu buka pendaftaran dengan benar.',
            'closes_at.after' => 'Waktu tutup harus setelah waktu buka.',
            'closes_at.*' => 'Isi tanggal dan waktu tutup pendaftaran dengan benar.',
            'dubai_price.*' => 'Isi harga Dubai dengan angka rupiah utuh.',
            'umrah_extension_price.*' => 'Isi harga Dubai + Umroh dengan angka rupiah utuh.',
            'reward_subsidy.*' => 'Isi subsidi reward dengan angka rupiah utuh.',
            'bank_name.*' => 'Isi nama bank, maksimal 100 karakter.',
            'bank_account.*' => 'Isi nomor rekening dengan angka saja, maksimal 32 digit.',
            'bank_holder.*' => 'Isi nama pemilik rekening, maksimal 150 karakter.',
            'support_contact.*' => 'Isi kontak bantuan, maksimal 150 karakter.',
        ]);

        try {
            new Pricing((int) $data['dubai_price'], (int) $data['umrah_extension_price'], (int) $data['reward_subsidy']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'reward_subsidy' => 'Subsidi reward harus sama dengan harga Dubai dan harga Dubai + Umroh minimal sama dengan harga Dubai.',
            ]);
        }

        $adminId = (int) $request->user('admin')?->getAuthIdentifier();

        DB::transaction(function () use ($data, $adminId): void {
            $settings = ProgramSetting::query()->lockForUpdate()->findOrFail(1);
            foreach (['opens_at', 'closes_at'] as $field) {
                $data[$field] = isset($data[$field])
                    ? CarbonImmutable::createFromFormat(self::FORM_DATE, $data[$field], self::TIMEZONE)?->utc()
                    : null;
            }

            if ($settings->bank_account === $data['bank_account']) {
                unset($data['bank_account']);
            }

            $settings->forceFill($data);
            $changed = array_keys($settings->getDirty());

            if ($changed !== []) {
                $settings->saveOrFail();
                AdminAudit::record($adminId, 'program_settings.updated', 'program_settings', 1, $changed);
            }
        }, attempts: 3);

        return to_route('admin.settings.edit')->with('admin_notice', 'Pengaturan berhasil disimpan.');
    }
}
