import { useForm } from '@inertiajs/react';
import { Save } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/admin/admin-layout';
import { FieldError, SuccessNotice } from '@/admin/form-feedback';

const groups = [
    {
        title: 'Periode pendaftaran',
        hint: 'Waktu mengikuti WIB. Kosongkan kedua waktu jika periode belum ditetapkan.',
        fields: [
            {
                key: 'opens_at',
                label: 'Buka pendaftaran',
                type: 'datetime-local',
            },
            {
                key: 'closes_at',
                label: 'Tutup pendaftaran',
                type: 'datetime-local',
            },
        ],
    },
    {
        title: 'Harga perjalanan',
        hint: 'Harga peserta reward dihitung dari harga paket dikurangi subsidi kantor per peserta.',
        fields: [
            {
                key: 'dubai_price',
                label: 'Dubai mandiri (Rp)',
                rupiah: true,
                required: true,
            },
            {
                key: 'umrah_extension_price',
                label: 'Dubai + Umroh mandiri (Rp)',
                rupiah: true,
                required: true,
            },
            {
                key: 'reward_subsidy',
                label: 'Subsidi kantor per peserta reward (Rp)',
                rupiah: true,
                required: true,
            },
        ],
    },
    {
        title: 'Rekening dan kontak bantuan',
        hint: 'Perubahan rekening dan harga berlaku untuk pendaftaran yang belum mengunci pembayaran.',
        fields: [
            { key: 'bank_name', label: 'Nama bank', required: true },
            {
                key: 'bank_account',
                label: 'Nomor rekening',
                numeric: true,
                required: true,
            },
            { key: 'bank_holder', label: 'Pemilik rekening', required: true },
            { key: 'support_contact', label: 'Kontak bantuan', required: true },
        ],
    },
] as const;

type SettingKey = (typeof groups)[number]['fields'][number]['key'];
type Settings = Record<SettingKey, string | null>;

function formatPrice(value: string) {
    return /^\d+$/.test(value)
        ? value.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
        : value;
}

export default function SettingsPage({
    settings,
    notice,
}: {
    settings: Settings;
    notice: string | null;
}) {
    const [editingPrice, setEditingPrice] = useState<SettingKey | null>(null);
    const form = useForm({
        opens_at: settings.opens_at ?? '',
        closes_at: settings.closes_at ?? '',
        dubai_price: settings.dubai_price ?? '',
        umrah_extension_price: settings.umrah_extension_price ?? '',
        reward_subsidy: settings.reward_subsidy ?? '',
        bank_name: settings.bank_name ?? '',
        bank_account: settings.bank_account ?? '',
        bank_holder: settings.bank_holder ?? '',
        support_contact: settings.support_contact ?? '',
    });

    return (
        <AdminLayout title="Pengaturan">
            <SuccessNotice message={notice} />
            <form
                className="space-y-5"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put('/admin/pengaturan', { preserveScroll: true });
                }}
            >
                {groups.map(({ title, hint, fields }) => (
                    <fieldset
                        key={title}
                        className="admin-panel"
                        aria-label={title}
                    >
                        <h2 className="text-xl font-semibold">{title}</h2>
                        <p className="mt-1 text-slate-700">{hint}</p>
                        <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            {fields.map((field) => {
                                const isPrice = 'rupiah' in field;
                                const value = form.data[field.key];

                                return (
                                    <div key={field.key} className="min-w-0">
                                        <label
                                            htmlFor={field.key}
                                            className="admin-label"
                                        >
                                            {field.label}
                                        </label>
                                        <input
                                            className="admin-input"
                                            id={field.key}
                                            name={field.key}
                                            type={
                                                'type' in field
                                                    ? field.type
                                                    : 'text'
                                            }
                                            inputMode={
                                                isPrice || 'numeric' in field
                                                    ? 'numeric'
                                                    : undefined
                                            }
                                            required={
                                                'required' in field &&
                                                field.required
                                            }
                                            value={
                                                isPrice &&
                                                editingPrice !== field.key
                                                    ? formatPrice(value)
                                                    : value
                                            }
                                            onFocus={
                                                isPrice
                                                    ? () =>
                                                          setEditingPrice(
                                                              field.key,
                                                          )
                                                    : undefined
                                            }
                                            onBlur={
                                                isPrice
                                                    ? () =>
                                                          setEditingPrice(null)
                                                    : undefined
                                            }
                                            onChange={(event) => {
                                                const input =
                                                    event.target.value;
                                                form.setData(
                                                    field.key,
                                                    isPrice &&
                                                        /^\d{1,3}(\.\d{3})+$/.test(
                                                            input,
                                                        )
                                                        ? input.replaceAll(
                                                              '.',
                                                              '',
                                                          )
                                                        : input,
                                                );
                                            }}
                                            aria-invalid={
                                                !!form.errors[field.key]
                                            }
                                            aria-describedby={
                                                form.errors[field.key]
                                                    ? `${field.key}-error`
                                                    : undefined
                                            }
                                        />
                                        <FieldError
                                            name={field.key}
                                            message={form.errors[field.key]}
                                        />
                                    </div>
                                );
                            })}
                        </div>
                    </fieldset>
                ))}
                <button
                    className="admin-button admin-primary"
                    disabled={form.processing}
                >
                    <Save size={19} />{' '}
                    {form.processing ? 'Menyimpan…' : 'Simpan pengaturan'}
                </button>
            </form>
        </AdminLayout>
    );
}
