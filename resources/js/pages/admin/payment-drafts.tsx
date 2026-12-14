import { Link, useForm } from '@inertiajs/react';
import { Copy, Search } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/admin/admin-layout';
import { SuccessNotice } from '@/admin/form-feedback';
import {
    date,
    docStatus,
    FormErrors,
    money,
    Pagination,
} from '@/admin/operations';
import type { Page } from '@/admin/operations';

type Draft = {
    id: number;
    reference: string;
    code: string;
    locked_at: string;
    total: number;
    participant_count: number;
    ready_count: number;
    proof: string | null;
    on_hold: boolean;
};

function DraftActions({ draft }: { draft: Draft }) {
    const base = `/admin/draft-pembayaran/${draft.id}`;
    const recovery = useForm({ verified: false, exception: false, reason: '' });
    const hold = useForm({ hold: !draft.on_hold, reason: '' });
    const remove = useForm({ no_transfer: false, reason: '' });
    return (
        <div className="grid gap-4 xl:grid-cols-3">
            <details className="rounded-lg border border-slate-300 p-3">
                <summary className="admin-focus min-h-11 cursor-pointer font-semibold">
                    Pulihkan akses
                </summary>
                <form
                    className="space-y-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        recovery.post(`${base}/pulihkan`, {
                            preserveScroll: true,
                            onSuccess: () => recovery.reset(),
                        });
                    }}
                >
                    <label className="flex min-h-11 items-center gap-2">
                        <input
                            className="size-5 shrink-0 accent-sky-800"
                            type="checkbox"
                            checked={recovery.data.verified}
                            onChange={(event) =>
                                recovery.setData(
                                    'verified',
                                    event.target.checked,
                                )
                            }
                        />{' '}
                        Identitas pemohon sudah saya periksa.
                    </label>
                    <label className="flex min-h-11 items-center gap-2">
                        <input
                            className="size-5 shrink-0 accent-sky-800"
                            type="checkbox"
                            checked={recovery.data.exception}
                            onChange={(event) =>
                                recovery.setData(
                                    'exception',
                                    event.target.checked,
                                )
                            }
                        />{' '}
                        Izinkan pengiriman setelah penutupan selama satu jam.
                    </label>
                    <label className="admin-label">
                        Alasan pemulihan
                        <input
                            className="admin-input mt-2"
                            maxLength={500}
                            required
                            value={recovery.data.reason}
                            onChange={(event) =>
                                recovery.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    <FormErrors errors={recovery.errors} />
                    <button
                        className="admin-button admin-primary"
                        disabled={
                            recovery.processing || !recovery.data.verified
                        }
                    >
                        Buat tautan pemulihan
                    </button>
                </form>
            </details>
            <details className="rounded-lg border border-slate-300 p-3">
                <summary className="admin-focus min-h-11 cursor-pointer font-semibold">
                    {draft.on_hold
                        ? 'Aktifkan kembali rekening'
                        : 'Tahan pembayaran'}
                </summary>
                <form
                    className="space-y-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        hold.transform((values) => ({
                            ...values,
                            hold: !draft.on_hold,
                        }));
                        hold.patch(`${base}/rekening`, {
                            preserveScroll: true,
                            onSuccess: () => hold.reset('reason'),
                        });
                    }}
                >
                    <p>
                        {draft.on_hold
                            ? 'Aktifkan setelah panitia menyelesaikan masalah rekening.'
                            : 'Tahan pengiriman jika rekening terkunci perlu diperiksa.'}
                    </p>
                    <label className="admin-label">
                        Alasan
                        <input
                            className="admin-input mt-2"
                            maxLength={500}
                            required
                            value={hold.data.reason}
                            onChange={(event) =>
                                hold.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    <FormErrors errors={hold.errors} />
                    <button
                        className="admin-button admin-secondary"
                        disabled={hold.processing}
                    >
                        Simpan status rekening
                    </button>
                </form>
            </details>
            <details className="rounded-lg border border-red-300 p-3">
                <summary className="admin-focus min-h-11 cursor-pointer font-semibold text-red-800">
                    Hapus draf
                </summary>
                <form
                    className="space-y-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        remove.delete(base, { preserveScroll: true });
                    }}
                >
                    <label className="flex min-h-11 items-center gap-2">
                        <input
                            className="size-5 shrink-0 accent-red-800"
                            type="checkbox"
                            checked={remove.data.no_transfer}
                            onChange={(event) =>
                                remove.setData(
                                    'no_transfer',
                                    event.target.checked,
                                )
                            }
                        />{' '}
                        Saya sudah memeriksa mutasi dan memastikan tidak ada
                        transfer terkait.
                    </label>
                    <label className="admin-label">
                        Alasan penghapusan
                        <input
                            className="admin-input mt-2"
                            maxLength={500}
                            required
                            value={remove.data.reason}
                            onChange={(event) =>
                                remove.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    <FormErrors errors={remove.errors} />
                    <button
                        className="admin-button border-red-800 bg-red-800 text-white"
                        disabled={remove.processing || !remove.data.no_transfer}
                    >
                        Hapus draf dan foto
                    </button>
                </form>
            </details>
        </div>
    );
}

export default function PaymentDrafts({
    drafts,
    search,
    recovery,
    notice,
}: {
    drafts: Page<Draft>;
    search: string;
    recovery: string | null;
    notice: string | null;
}) {
    const form = useForm({ search });
    const [copied, setCopied] = useState('');
    return (
        <AdminLayout title="Draft Pembayaran">
            <SuccessNotice message={notice} />
            {recovery && (
                <section className="admin-panel mb-5">
                    <h2 className="text-xl font-semibold">Tautan pemulihan</h2>
                    <p className="my-2">
                        Berikan hanya kepada pemohon yang sudah diverifikasi.
                        Tautan dapat dipakai sekali dalam 15 menit.
                    </p>
                    <label className="admin-label max-w-2xl">
                        Tautan pemulihan
                        <input
                            className="admin-input mt-2"
                            readOnly
                            value={recovery}
                        />
                    </label>
                    <button
                        type="button"
                        className="admin-button admin-secondary"
                        onClick={() => {
                            void navigator.clipboard
                                .writeText(recovery)
                                .then(() => setCopied('Tautan disalin.'))
                                .catch(() =>
                                    setCopied(
                                        'Salin tautan dari kolom di atas.',
                                    ),
                                );
                        }}
                    >
                        <Copy size={18} /> Salin tautan
                    </button>
                    {copied && (
                        <p className="mt-2" role="status">
                            {copied}
                        </p>
                    )}
                </section>
            )}
            <section className="admin-panel mb-5">
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.get('/admin/draft-pembayaran');
                    }}
                >
                    <label className="admin-label max-w-lg">
                        Cari referensi draf atau kode AZHR
                        <input
                            type="search"
                            className="admin-input mt-2"
                            maxLength={100}
                            value={form.data.search}
                            onChange={(event) =>
                                form.setData('search', event.target.value)
                            }
                        />
                    </label>
                    <div className="mt-3 flex flex-wrap gap-3">
                        <button
                            className="admin-button admin-primary"
                            disabled={form.processing}
                        >
                            <Search size={18} /> Cari
                        </button>
                        {search && (
                            <Link
                                className="admin-button admin-secondary"
                                href="/admin/draft-pembayaran"
                            >
                                Hapus pencarian
                            </Link>
                        )}
                    </div>
                    <FormErrors errors={form.errors} />
                </form>
            </section>
            {drafts.data.length === 0 && (
                <p>Belum ada draf pembayaran yang cocok.</p>
            )}
            <div className="space-y-4">
                {drafts.data.map((draft) => (
                    <section
                        className="admin-panel"
                        key={draft.id}
                        aria-label={draft.reference ?? draft.code}
                    >
                        <h2 className="text-xl font-semibold">
                            {draft.reference ?? 'Referensi belum tersedia'}
                        </h2>
                        <dl className="my-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <div>
                                <dt>Kode AZHR</dt>
                                <dd className="font-semibold">{draft.code}</dd>
                            </div>
                            <div>
                                <dt>Rekening ditampilkan</dt>
                                <dd className="font-semibold">
                                    {date(draft.locked_at)}
                                </dd>
                            </div>
                            <div>
                                <dt>Total terkunci</dt>
                                <dd className="font-semibold">
                                    {money(draft.total)}
                                </dd>
                            </div>
                            <div>
                                <dt>Peserta siap</dt>
                                <dd className="font-semibold">
                                    {draft.ready_count} dari{' '}
                                    {draft.participant_count}
                                </dd>
                            </div>
                            <div>
                                <dt>Bukti transfer</dt>
                                <dd className="font-semibold">
                                    {docStatus(draft.proof)}
                                </dd>
                            </div>
                            <div>
                                <dt>Status rekening</dt>
                                <dd className="font-semibold">
                                    {draft.on_hold
                                        ? 'Ditahan untuk pemeriksaan'
                                        : 'Aktif'}
                                </dd>
                            </div>
                        </dl>
                        {draft.proof && (
                            <a
                                className="admin-button admin-secondary mb-4"
                                href={`/admin/draft-pembayaran/${draft.id}/bukti`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                Lihat bukti transfer
                            </a>
                        )}
                        <DraftActions draft={draft} />
                    </section>
                ))}
            </div>
            <Pagination page={drafts} />
        </AdminLayout>
    );
}
