import { Link, useForm } from '@inertiajs/react';
import { Download, Link2, Search } from 'lucide-react';
import AdminLayout from '@/admin/admin-layout';
import { FormErrors, money, Pagination, positions } from '@/admin/operations';
import type { Page } from '@/admin/operations';

type Row = {
    reference: string;
    code: string;
    owner: string;
    position: string;
    total: number;
    active: boolean;
};
const options = {
    position: {
        label: 'Posisi',
        options: positions.map((item) => [item, item]),
    },
    category: {
        label: 'Kategori',
        options: [
            ['reward', 'Reward'],
            ['self_funded', 'Biaya mandiri'],
        ],
    },
    trip: {
        label: 'Perjalanan',
        options: [
            ['dubai', 'Dubai'],
            ['dubai_umrah', 'Dubai + Umroh'],
        ],
    },
    state: {
        label: 'Pendaftaran',
        options: [
            ['active', 'Aktif'],
            ['cancelled', 'Dibatalkan'],
        ],
    },
    documents: {
        label: 'Pemeriksaan bukti transfer',
        options: [
            ['manual_review', 'Perlu pemeriksaan panitia'],
            ['pending', 'Daftar periksa belum lengkap'],
        ],
    },
    payment: {
        label: 'Pembayaran',
        options: [
            ['with_proof', 'Ada bukti transfer'],
            ['none', 'Tanpa biaya'],
        ],
    },
};
type Filter = keyof typeof options | 'search';

export default function Registrations({
    page,
    filters,
    export_url,
    export_csrf,
}: {
    page: Page<Row>;
    filters: Partial<Record<Filter, string>>;
    export_url: string;
    export_csrf: string;
}) {
    const form = useForm<Record<Filter, string>>({
        search: '',
        position: '',
        category: '',
        trip: '',
        state: '',
        documents: '',
        payment: '',
        ...filters,
    });
    return (
        <AdminLayout title="Pendaftaran">
            <section className="admin-panel">
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.get('/admin/pendaftaran', { preserveState: true });
                    }}
                >
                    <label className="admin-label max-w-lg">
                        Cari kode AZHR, referensi, atau nama
                        <input
                            className="admin-input mt-2"
                            type="search"
                            maxLength={100}
                            value={form.data.search}
                            onChange={(event) =>
                                form.setData('search', event.target.value)
                            }
                        />
                    </label>
                    <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {(Object.keys(options) as (keyof typeof options)[]).map(
                            (key) => (
                                <label className="font-semibold" key={key}>
                                    {options[key].label}
                                    <select
                                        className="admin-input mt-2"
                                        value={form.data[key]}
                                        onChange={(event) =>
                                            form.setData(
                                                key,
                                                event.target.value,
                                            )
                                        }
                                    >
                                        <option value="">Semua</option>
                                        {options[key].options.map(
                                            ([value, label]) => (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    {label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </label>
                            ),
                        )}
                    </div>
                    <div className="mt-4 flex flex-wrap gap-3">
                        <button
                            className="admin-button admin-primary"
                            disabled={form.processing}
                        >
                            <Search size={19} /> Cari
                        </button>
                        <Link
                            className="admin-button admin-secondary"
                            href="/admin/pendaftaran"
                        >
                            Hapus filter
                        </Link>
                    </div>
                    <FormErrors errors={form.errors} />
                </form>
            </section>
            <section
                className="admin-panel mt-5"
                aria-label="Daftar pendaftaran"
            >
                <div className="mb-3 flex flex-wrap items-center justify-end gap-3">
                    <p className="grow text-sm text-slate-700">
                        Tautan foto dalam Excel bisa dibuka tanpa login selama
                        90 hari.
                    </p>
                    <Link
                        className="admin-button admin-secondary"
                        href="/admin/pendaftaran/akses-excel"
                    >
                        <Link2 size={19} aria-hidden="true" /> Kelola akses
                        Excel
                    </Link>
                    <form method="post" action={export_url}>
                        <input
                            type="hidden"
                            name="_token"
                            value={export_csrf}
                        />
                        <button
                            className="admin-button admin-primary"
                            type="submit"
                        >
                            <Download size={19} aria-hidden="true" /> Unduh
                            Excel
                        </button>
                    </form>
                </div>
                {page.data.length === 0 ? (
                    <p>Belum ada pendaftaran yang cocok.</p>
                ) : (
                    <div
                        className="admin-focus overflow-x-auto"
                        role="region"
                        aria-label="Tabel pendaftaran"
                        tabIndex={0}
                    >
                        <table className="w-full min-w-[44rem] text-left [&_td]:p-3 [&_th]:p-3">
                            <thead className="bg-sky-50">
                                <tr>
                                    {[
                                        'Referensi',
                                        'Kode AZHR',
                                        'Pemilik',
                                        'Posisi',
                                        'Biaya',
                                        'Status',
                                    ].map((label) => (
                                        <th scope="col" key={label}>
                                            {label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {page.data.map((row) => (
                                    <tr
                                        key={row.reference}
                                        className="border-b border-slate-200"
                                    >
                                        <td>
                                            <Link
                                                className="admin-focus inline-flex min-h-11 items-center font-semibold text-sky-900 underline"
                                                href={`/admin/pendaftaran/${row.reference}`}
                                            >
                                                {row.reference}
                                            </Link>
                                        </td>
                                        <td>{row.code}</td>
                                        <td className="wrap-anywhere">
                                            {row.owner}
                                        </td>
                                        <td>{row.position}</td>
                                        <td>{money(row.total)}</td>
                                        <td>
                                            {row.active
                                                ? 'Aktif'
                                                : 'Dibatalkan'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination page={page} />
            </section>
        </AdminLayout>
    );
}
