import { Link, useForm } from '@inertiajs/react';
import {
    CircleAlert,
    CircleCheck,
    Download,
    FileUp,
    Pencil,
    Search,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import AdminLayout from '@/admin/admin-layout';
import { positions } from '@/admin/operations';
import { FieldError, SuccessNotice } from '@/admin/form-feedback';

type Reward = {
    agency_code: string;
    owner_name: string;
    position: string;
    allocation: number;
};

type PreviewRow = {
    number: number;
    data: Reward;
    errors: string[];
    status: 'invalid' | 'add' | 'update' | 'same';
    previous: Reward | null;
};

type Preview = { token: string; rows: PreviewRow[] };
type ListedReward = Reward & { id: number; revision: string };
type Page = {
    data: ListedReward[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

const columns = [
    { key: 'agency_code', label: 'Kode AZHR' },
    { key: 'owner_name', label: 'Nama pemilik' },
    { key: 'position', label: 'Posisi' },
    { key: 'allocation', label: 'Jatah reward' },
] as const;

const statusText = {
    invalid: 'Perlu diperbaiki',
    add: 'Data baru',
    update: 'Akan diperbarui',
    same: 'Tanpa perubahan',
};

const tableClass =
    'w-full border-collapse text-left [&_td]:px-3 [&_td]:py-3 [&_th]:px-3 [&_th]:py-3 [&_thead]:bg-sky-50 [&_tbody_tr]:border-b [&_tbody_tr]:border-slate-200';

function RewardForm({
    reward,
    onDone,
}: {
    reward?: ListedReward;
    onDone?: () => void;
}) {
    const prefix = reward ? 'edit-reward' : 'reward';
    const form = useForm({
        suffix: reward?.agency_code.slice(4) ?? '',
        owner_name: reward?.owner_name ?? '',
        position: reward?.position ?? '',
        allocation: reward ? String(reward.allocation) : '',
        revision: reward?.revision ?? '',
    });

    return (
        <form
            className="space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                if (reward) {
                    form.patch(
                        `/admin/data-reward/${reward.id}${window.location.search}`,
                        {
                            preserveScroll: true,
                            onSuccess: onDone,
                        },
                    );
                } else {
                    form.post('/admin/data-reward', {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }
            }}
        >
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div>
                    <label htmlFor={`${prefix}-suffix`} className="admin-label">
                        Bagian kode setelah AZHR
                    </label>
                    <div className="flex items-center gap-2">
                        <span className="rounded bg-slate-100 px-2 py-2 font-semibold">
                            AZHR
                        </span>
                        <input
                            id={`${prefix}-suffix`}
                            className="admin-input"
                            inputMode="numeric"
                            pattern="[0-9]{1,251}"
                            maxLength={255}
                            required
                            value={form.data.suffix}
                            onChange={(event) =>
                                form.setData(
                                    'suffix',
                                    event.target.value
                                        .trim()
                                        .replace(/^AZHR\s*/i, ''),
                                )
                            }
                            aria-invalid={!!form.errors.suffix}
                            aria-describedby={
                                form.errors.suffix
                                    ? `${prefix}-suffix-error`
                                    : undefined
                            }
                        />
                    </div>
                    <FieldError
                        name={`${prefix}-suffix`}
                        message={form.errors.suffix}
                    />
                </div>
                <div>
                    <label htmlFor={`${prefix}-owner`} className="admin-label">
                        Nama resmi penerima
                    </label>
                    <input
                        id={`${prefix}-owner`}
                        className="admin-input"
                        maxLength={255}
                        required
                        value={form.data.owner_name}
                        onChange={(event) =>
                            form.setData('owner_name', event.target.value)
                        }
                        aria-invalid={!!form.errors.owner_name}
                        aria-describedby={
                            form.errors.owner_name
                                ? `${prefix}-owner-error`
                                : undefined
                        }
                    />
                    <FieldError
                        name={`${prefix}-owner`}
                        message={form.errors.owner_name}
                    />
                </div>
                <div>
                    <label
                        htmlFor={`${prefix}-position`}
                        className="admin-label"
                    >
                        Posisi
                    </label>
                    <select
                        id={`${prefix}-position`}
                        className="admin-input"
                        required
                        value={form.data.position}
                        onChange={(event) =>
                            form.setData('position', event.target.value)
                        }
                        aria-invalid={!!form.errors.position}
                        aria-describedby={
                            form.errors.position
                                ? `${prefix}-position-error`
                                : undefined
                        }
                    >
                        <option value="">Pilih posisi</option>
                        {positions.map((position) => (
                            <option key={position}>{position}</option>
                        ))}
                    </select>
                    <FieldError
                        name={`${prefix}-position`}
                        message={form.errors.position}
                    />
                </div>
                <div>
                    <label
                        htmlFor={`${prefix}-allocation`}
                        className="admin-label"
                    >
                        Jatah reward
                    </label>
                    <input
                        id={`${prefix}-allocation`}
                        className="admin-input"
                        inputMode="numeric"
                        pattern="[0-9]+"
                        required
                        value={form.data.allocation}
                        onChange={(event) =>
                            form.setData('allocation', event.target.value)
                        }
                        aria-invalid={!!form.errors.allocation}
                        aria-describedby={
                            form.errors.allocation
                                ? `${prefix}-allocation-error`
                                : undefined
                        }
                    />
                    <FieldError
                        name={`${prefix}-allocation`}
                        message={form.errors.allocation}
                    />
                </div>
            </div>
            <FieldError
                name={`${prefix}-revision`}
                message={form.errors.revision}
            />
            <div className="flex flex-wrap gap-3">
                {reward && (
                    <button
                        type="button"
                        className="admin-button admin-secondary"
                        disabled={form.processing}
                        onClick={onDone}
                    >
                        Batal
                    </button>
                )}
                <button
                    className="admin-button admin-primary"
                    disabled={form.processing}
                >
                    {form.processing
                        ? 'Menyimpan…'
                        : reward
                          ? 'Simpan perubahan'
                          : 'Simpan penerima'}
                </button>
            </div>
        </form>
    );
}

function AddReward() {
    return (
        <details className="admin-panel">
            <summary className="admin-focus min-h-11 cursor-pointer rounded text-xl font-semibold text-sky-950">
                Tambah penerima reward
            </summary>
            <RewardForm />
        </details>
    );
}

function EditReward({
    reward,
    onDone,
}: {
    reward: ListedReward;
    onDone: () => void;
}) {
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(() => heading.current?.focus(), []);

    return (
        <section
            className="mt-4 space-y-4 rounded-lg border border-sky-200 bg-sky-50 p-4"
            aria-labelledby="edit-reward-title"
        >
            <h3
                id="edit-reward-title"
                ref={heading}
                tabIndex={-1}
                className="admin-focus text-lg font-semibold text-sky-950"
            >
                Edit penerima {reward.agency_code}
            </h3>
            <p className="text-sm text-slate-700">
                Untuk pendaftaran aktif, jatah reward dapat dinaikkan. Peserta
                biaya mandiri dikonversi sesuai urutan peserta.
            </p>
            <RewardForm reward={reward} onDone={onDone} />
        </section>
    );
}

function RewardPreview({ preview }: { preview: Preview }) {
    const form = useForm({
        preview_token: preview.token,
        confirm_updates: false,
    });
    const blocked = preview.rows.some((row) => row.status === 'invalid');
    const updates = preview.rows.filter(
        (row) => row.status === 'update',
    ).length;
    const additions = preview.rows.filter((row) => row.status === 'add').length;

    return (
        <section className="admin-panel" aria-labelledby="preview-title">
            <h2 id="preview-title" className="text-xl font-semibold">
                Pratinjau impor
            </h2>
            {blocked ? (
                <p
                    className="mt-2 flex items-start gap-2 font-medium text-red-800"
                    role="status"
                >
                    <CircleAlert size={20} className="mt-0.5 shrink-0" />{' '}
                    Perbaiki baris yang bermasalah, lalu unggah berkas kembali.
                </p>
            ) : (
                <p
                    className="mt-2 flex items-start gap-2 text-slate-700"
                    role="status"
                >
                    <CircleCheck
                        size={20}
                        className="mt-0.5 shrink-0 text-emerald-700"
                    />{' '}
                    {additions} data baru dan {updates} pembaruan siap ditinjau.
                </p>
            )}
            <div
                className="admin-focus mt-4 overflow-x-auto rounded-lg"
                role="region"
                aria-label="Tabel pratinjau impor"
                tabIndex={0}
            >
                <table className={`${tableClass} min-w-[43rem]`}>
                    <thead>
                        <tr>
                            <th scope="col">Baris</th>
                            {columns.map((column) => (
                                <th scope="col" key={column.key}>
                                    {column.label}
                                </th>
                            ))}
                            <th scope="col">Hasil</th>
                        </tr>
                    </thead>
                    <tbody>
                        {preview.rows.map((row) => (
                            <tr key={row.number} className="align-top">
                                <td>{row.number}</td>
                                {columns.map(({ key }) => (
                                    <td
                                        key={key}
                                        className="max-w-56 wrap-anywhere"
                                    >
                                        {row.data[key] || '—'}
                                        {row.status === 'update' &&
                                            row.previous &&
                                            row.previous[key] !==
                                                row.data[key] && (
                                                <span className="block text-sm text-slate-700">
                                                    Sebelumnya{' '}
                                                    {row.previous[key]}
                                                </span>
                                            )}
                                    </td>
                                ))}
                                <td className="max-w-72 min-w-52">
                                    <p
                                        className={`font-semibold ${row.status === 'invalid' ? 'text-red-800' : row.status === 'update' ? 'text-amber-900' : 'text-slate-800'}`}
                                    >
                                        {statusText[row.status]}
                                    </p>
                                    {row.errors.length > 0 && (
                                        <ul className="mt-1 space-y-1 text-sm text-red-800">
                                            {row.errors.map((error) => (
                                                <li key={error}>{error}</li>
                                            ))}
                                        </ul>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {!blocked && additions + updates > 0 && (
                <form
                    className="mt-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post('/admin/data-reward/simpan', {
                            preserveScroll: true,
                        });
                    }}
                >
                    {updates > 0 && (
                        <label className="mb-3 flex min-h-11 w-fit items-center gap-3 font-medium text-slate-900">
                            <input
                                type="checkbox"
                                className="admin-focus size-5 shrink-0 accent-sky-800"
                                checked={form.data.confirm_updates}
                                onChange={(event) =>
                                    form.setData(
                                        'confirm_updates',
                                        event.target.checked,
                                    )
                                }
                            />
                            Saya menyetujui {updates} pembaruan yang
                            ditampilkan.
                        </label>
                    )}
                    <FieldError
                        name="preview_token"
                        message={
                            form.errors.preview_token ??
                            form.errors.confirm_updates
                        }
                    />
                    <button
                        className="admin-button admin-primary mt-3"
                        disabled={
                            form.processing ||
                            (updates > 0 && !form.data.confirm_updates)
                        }
                    >
                        {form.processing ? 'Menyimpan…' : 'Simpan data reward'}
                    </button>
                </form>
            )}
        </section>
    );
}

export default function RewardsPage({
    rewards,
    search,
    filters,
    preview,
    notice,
}: {
    rewards: Page;
    search: string;
    filters: { position?: string; registered?: string };
    preview: Preview | null;
    notice: string | null;
}) {
    const importForm = useForm<{ workbook: File | null }>({ workbook: null });
    const searchForm = useForm({
        search,
        position: filters.position ?? '',
        registered: filters.registered ?? '',
    });
    const [editing, setEditing] = useState<ListedReward | null>(null);

    return (
        <AdminLayout title="Data Reward">
            <SuccessNotice message={notice} />
            <div className="space-y-5">
                <AddReward />
                <section className="admin-panel" aria-labelledby="import-title">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h2
                                id="import-title"
                                className="text-xl font-semibold"
                            >
                                Impor daftar reward
                            </h2>
                            <p className="mt-1 text-slate-700">
                                Gunakan templat XLSX. Tinjau hasilnya sebelum
                                menyimpan.
                            </p>
                        </div>
                        <a
                            href="/admin/data-reward/templat"
                            className="admin-button admin-secondary"
                        >
                            <Download size={19} /> Unduh templat
                        </a>
                    </div>
                    <form
                        className="mt-5"
                        onSubmit={(event) => {
                            event.preventDefault();
                            const element = event.currentTarget;
                            importForm.post('/admin/data-reward/pratinjau', {
                                onSuccess: () => {
                                    element.reset();
                                    importForm.reset();
                                },
                            });
                        }}
                    >
                        <label htmlFor="workbook" className="admin-label">
                            Berkas reward (XLSX, maksimal 2 MB)
                        </label>
                        <div className="flex flex-wrap items-start gap-3">
                            <input
                                id="workbook"
                                name="workbook"
                                type="file"
                                accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                required
                                className="admin-input max-w-md file:mr-3 file:rounded file:border-0 file:bg-sky-100 file:px-2 file:font-semibold file:text-sky-950"
                                aria-invalid={!!importForm.errors.workbook}
                                aria-describedby={
                                    importForm.errors.workbook
                                        ? 'workbook-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    importForm.setData(
                                        'workbook',
                                        event.target.files?.[0] ?? null,
                                    )
                                }
                            />
                            <button
                                className="admin-button admin-primary"
                                disabled={
                                    importForm.processing ||
                                    !importForm.data.workbook
                                }
                            >
                                <FileUp size={19} />{' '}
                                {importForm.processing
                                    ? 'Memeriksa berkas…'
                                    : 'Tampilkan pratinjau'}
                            </button>
                        </div>
                        <FieldError
                            name="workbook"
                            message={importForm.errors.workbook}
                        />
                    </form>
                </section>
                {preview && (
                    <RewardPreview key={preview.token} preview={preview} />
                )}
                <section className="admin-panel" aria-labelledby="list-title">
                    <h2 id="list-title" className="text-xl font-semibold">
                        Daftar reward
                    </h2>
                    <form
                        className="mt-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            setEditing(null);
                            searchForm.get('/admin/data-reward', {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <label htmlFor="search" className="admin-label">
                            Cari kode AZHR atau nama pemilik
                        </label>
                        <div className="flex flex-wrap items-start gap-3">
                            <input
                                id="search"
                                type="search"
                                className="admin-input max-w-md"
                                maxLength={100}
                                value={searchForm.data.search}
                                onChange={(event) =>
                                    searchForm.setData(
                                        'search',
                                        event.target.value,
                                    )
                                }
                            />
                            <label className="min-w-32">
                                <span className="sr-only">Posisi</span>
                                <select
                                    className="admin-input"
                                    value={searchForm.data.position}
                                    onChange={(event) =>
                                        searchForm.setData(
                                            'position',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">Semua posisi</option>
                                    {positions.map((position) => (
                                        <option key={position}>
                                            {position}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="min-w-32">
                                <span className="sr-only">
                                    Status pendaftaran
                                </span>
                                <select
                                    className="admin-input"
                                    value={searchForm.data.registered}
                                    onChange={(event) =>
                                        searchForm.setData(
                                            'registered',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">Semua status</option>
                                    <option value="yes">Sudah mendaftar</option>
                                    <option value="no">Belum mendaftar</option>
                                </select>
                            </label>
                            <button
                                className="admin-button admin-secondary"
                                disabled={searchForm.processing}
                            >
                                <Search size={19} /> Cari
                            </button>
                            {(search ||
                                filters.position ||
                                filters.registered) && (
                                <Link
                                    className="admin-button admin-secondary"
                                    href="/admin/data-reward"
                                >
                                    Hapus filter
                                </Link>
                            )}
                        </div>
                    </form>
                    {editing && (
                        <EditReward
                            key={`${editing.id}-${editing.revision}`}
                            reward={editing}
                            onDone={() => setEditing(null)}
                        />
                    )}
                    {rewards.data.length === 0 ? (
                        <p className="mt-5 text-slate-700">
                            {search || filters.position || filters.registered
                                ? 'Tidak ada data yang cocok.'
                                : 'Belum ada data reward.'}
                        </p>
                    ) : (
                        <div
                            className="admin-focus mt-4 overflow-x-auto rounded-lg"
                            role="region"
                            aria-label="Tabel daftar reward"
                            tabIndex={0}
                        >
                            <table className={`${tableClass} min-w-[37rem]`}>
                                <thead>
                                    <tr>
                                        {columns.map((column) => (
                                            <th scope="col" key={column.key}>
                                                {column.label}
                                            </th>
                                        ))}
                                        <th scope="col">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rewards.data.map((reward) => (
                                        <tr key={reward.id}>
                                            {columns.map(({ key }) => (
                                                <td
                                                    key={key}
                                                    className="max-w-96 wrap-anywhere"
                                                >
                                                    {reward[key]}
                                                </td>
                                            ))}
                                            <td>
                                                <button
                                                    type="button"
                                                    className="admin-button admin-secondary"
                                                    disabled={
                                                        searchForm.processing
                                                    }
                                                    aria-label={`Edit ${reward.agency_code}`}
                                                    onClick={() =>
                                                        setEditing(reward)
                                                    }
                                                >
                                                    <Pencil
                                                        size={17}
                                                        aria-hidden="true"
                                                    />{' '}
                                                    Edit
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {rewards.last_page > 1 && (
                        <nav
                            className="mt-4 flex flex-wrap items-center gap-3"
                            aria-label="Halaman data reward"
                        >
                            {rewards.prev_page_url && (
                                <Link
                                    className="admin-button admin-secondary"
                                    href={rewards.prev_page_url}
                                >
                                    Sebelumnya
                                </Link>
                            )}
                            <p>
                                Halaman {rewards.current_page} dari{' '}
                                {rewards.last_page}
                            </p>
                            {rewards.next_page_url && (
                                <Link
                                    className="admin-button admin-secondary"
                                    href={rewards.next_page_url}
                                >
                                    Berikutnya
                                </Link>
                            )}
                        </nav>
                    )}
                </section>
            </div>
        </AdminLayout>
    );
}
