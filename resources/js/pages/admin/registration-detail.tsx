import { Link, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    CheckCircle2,
    ChevronDown,
    CircleAlert,
    FileImage,
} from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/admin/admin-layout';
import { SuccessNotice } from '@/admin/form-feedback';
import {
    category,
    date,
    docStatus,
    FormErrors,
    money,
    trip,
} from '@/admin/operations';
import { genderLabels } from '@/registration/gender';
import type { Gender } from '@/registration/gender';

type Doc = {
    id: number;
    type: string;
    version: number;
    status?: string;
    message?: string | null;
    review?: { checked: boolean; notes: string | null } | null;
    amount?: number;
    sender?: string | null;
    transfer_date?: string | null;
};
type Person = {
    slot: number;
    category: string;
    trip: string;
    name: string;
    nik: string;
    kk_number: string;
    passport_number: string;
    gender: Gender | null;
    documents: Doc[];
};
type Entry = {
    reference: string;
    code: string;
    owner: string;
    position: string;
    contact: string;
    total: number;
    active: boolean;
    transfer_sender_name: string | null;
    cancelled_at: string | null;
    quote: {
        participants?: {
            slot: number;
            full_price: number;
            subsidy: number;
            payable: number;
        }[];
    };
};
const labels: Record<string, string> = {
    ktp: 'KTP',
    kk: 'Kartu Keluarga',
    passport: 'Paspor',
    portrait: 'Pas foto',
    birth_certificate: 'Akta kelahiran',
    transfer_proof: 'Bukti transfer',
};

function Document({
    base,
    doc,
    active,
    showTitle = true,
}: {
    base: string;
    doc: Doc;
    active: boolean;
    showTitle?: boolean;
}) {
    const url = `${base}/dokumen/${doc.id}`;
    const isTransferProof = doc.type === 'transfer_proof';
    const [visible, setVisible] = useState(false);
    const check = useForm({
        version: doc.version,
        checked: doc.review?.checked ?? false,
        notes: doc.review?.notes ?? '',
    });
    const replacement = useForm<{
        image: File | null;
        reason: string;
        rerun: boolean;
    }>({ image: null, reason: '', rerun: false });
    return (
        <div className="space-y-3 rounded-lg border border-slate-300 p-4">
            {showTitle && (
                <h4 className="font-semibold">
                    {labels[doc.type] ?? doc.type}
                </h4>
            )}
            {isTransferProof && (
                <p className="flex items-center gap-2 text-sm text-slate-800">
                    {doc.status === 'valid' ? (
                        <CheckCircle2 className="text-emerald-700" size={18} />
                    ) : (
                        <CircleAlert className="text-amber-800" size={18} />
                    )}{' '}
                    Pemeriksaan otomatis: {docStatus(doc.status ?? null)}
                </p>
            )}
            {isTransferProof && doc.message && (
                <p className="text-sm">{doc.message}</p>
            )}
            <button
                type="button"
                className="admin-button admin-secondary"
                aria-expanded={visible}
                onClick={() => setVisible(!visible)}
            >
                <FileImage size={18} />{' '}
                {visible ? 'Tutup foto' : 'Tampilkan foto'}
            </button>
            {visible && (
                <img
                    className="block max-h-96 max-w-full rounded-lg object-contain"
                    src={url}
                    alt={`Foto ${labels[doc.type] ?? 'dokumen'}`}
                />
            )}
            {active && (
                <details className="border-t border-slate-200 pt-3">
                    <summary className="admin-focus min-h-11 cursor-pointer font-semibold">
                        {isTransferProof ? 'Opsi bukti transfer' : 'Ganti foto'}
                    </summary>
                    <div
                        className={`grid gap-6 ${isTransferProof ? 'md:grid-cols-2' : ''}`}
                    >
                        {isTransferProof && (
                            <section className="space-y-2">
                                <h5 className="font-semibold">
                                    Pemeriksaan panitia
                                </h5>
                                <form
                                    className="space-y-3"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        check.put(`${url}/pemeriksaan`, {
                                            preserveScroll: true,
                                        });
                                    }}
                                >
                                    <label className="flex min-h-11 items-center gap-2">
                                        <input
                                            type="checkbox"
                                            className="size-5 accent-sky-800"
                                            checked={check.data.checked}
                                            onChange={(event) =>
                                                check.setData(
                                                    'checked',
                                                    event.target.checked,
                                                )
                                            }
                                        />{' '}
                                        Sudah diperiksa panitia
                                    </label>
                                    <label className="admin-label">
                                        Catatan pemeriksaan
                                        <textarea
                                            className="admin-input mt-2"
                                            value={check.data.notes}
                                            maxLength={500}
                                            onChange={(event) =>
                                                check.setData(
                                                    'notes',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </label>
                                    <FormErrors errors={check.errors} />
                                    <button
                                        className="admin-button admin-secondary"
                                        disabled={check.processing}
                                    >
                                        Simpan pemeriksaan
                                    </button>
                                </form>
                            </section>
                        )}
                        <section className="space-y-2">
                            {isTransferProof && (
                                <h5 className="font-semibold">Ganti foto</h5>
                            )}
                            <form
                                className="space-y-3"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    const node = event.currentTarget;
                                    replacement.post(url, {
                                        preserveScroll: true,
                                        onSuccess: () => {
                                            node.reset();
                                            replacement.reset();
                                        },
                                    });
                                }}
                            >
                                <label className="admin-label">
                                    Foto pengganti
                                    <input
                                        type="file"
                                        className="admin-input mt-2"
                                        accept="image/*"
                                        required
                                        onChange={(event) =>
                                            replacement.setData(
                                                'image',
                                                event.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </label>
                                <label className="admin-label">
                                    Alasan penggantian
                                    <input
                                        className="admin-input mt-2"
                                        required
                                        maxLength={500}
                                        value={replacement.data.reason}
                                        onChange={(event) =>
                                            replacement.setData(
                                                'reason',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <label className="flex min-h-11 items-center gap-2">
                                    <input
                                        type="checkbox"
                                        className="size-5 accent-sky-800"
                                        checked={replacement.data.rerun}
                                        onChange={(event) =>
                                            replacement.setData(
                                                'rerun',
                                                event.target.checked,
                                            )
                                        }
                                    />{' '}
                                    Periksa ulang secara otomatis
                                </label>
                                <FormErrors errors={replacement.errors} />
                                <button
                                    className="admin-button admin-primary"
                                    disabled={
                                        replacement.processing ||
                                        !replacement.data.image
                                    }
                                >
                                    Simpan foto
                                </button>
                            </form>
                        </section>
                    </div>
                </details>
            )}
            {!active && isTransferProof && (
                <p className="text-sm">
                    Pemeriksaan panitia:{' '}
                    {doc.review?.checked
                        ? 'Sudah diperiksa'
                        : 'Belum diperiksa'}
                </p>
            )}
        </div>
    );
}

function Identity({
    person,
    base,
    active,
}: {
    person: Person;
    base: string;
    active: boolean;
}) {
    const form = useForm({
        name: person.name,
        nik: person.nik,
        kk_number: person.kk_number,
        passport_number: person.passport_number,
        gender: person.gender ?? '',
        reason: '',
        rerun: false,
    });
    const fields = [
        { key: 'name', label: 'Nama lengkap' },
        { key: 'nik', label: 'NIK' },
        { key: 'kk_number', label: 'Nomor KK' },
        { key: 'passport_number', label: 'Nomor paspor' },
    ] as const;
    return (
        <div className="space-y-3">
            <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                {fields.map(({ key, label }) => (
                    <div key={key}>
                        <dt className="text-sm text-slate-700">{label}</dt>
                        <dd className="font-medium wrap-anywhere">
                            {person[key]}
                        </dd>
                    </div>
                ))}
                <div>
                    <dt className="text-sm text-slate-700">Jenis kelamin</dt>
                    <dd className="font-medium">
                        {person.gender
                            ? genderLabels[person.gender]
                            : 'Belum diisi'}
                    </dd>
                </div>
            </dl>
            {active && (
                <details className="border-t border-slate-200 pt-3">
                    <summary className="admin-focus min-h-11 cursor-pointer font-semibold">
                        Koreksi identitas
                    </summary>
                    <form
                        className="space-y-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.patch(`${base}/peserta/${person.slot}`, {
                                preserveScroll: true,
                                onSuccess: () => form.reset('reason'),
                            });
                        }}
                    >
                        {fields.map(({ key, label }) => (
                            <label className="admin-label" key={key}>
                                {label}
                                <input
                                    className="admin-input mt-2"
                                    required
                                    readOnly={
                                        person.slot === 1 &&
                                        person.category === 'reward' &&
                                        key === 'name'
                                    }
                                    value={form.data[key]}
                                    onChange={(event) =>
                                        form.setData(key, event.target.value)
                                    }
                                />
                            </label>
                        ))}
                        <label className="admin-label">
                            Jenis kelamin
                            <select
                                className="admin-input mt-2"
                                value={form.data.gender}
                                onChange={(event) =>
                                    form.setData(
                                        'gender',
                                        event.target.value as Gender,
                                    )
                                }
                            >
                                <option value="" disabled>
                                    Pilih jenis kelamin
                                </option>
                                {Object.entries(genderLabels).map(
                                    ([value, label]) => (
                                        <option value={value} key={value}>
                                            {label}
                                        </option>
                                    ),
                                )}
                            </select>
                        </label>
                        <label className="admin-label">
                            Alasan koreksi
                            <input
                                className="admin-input mt-2"
                                required
                                maxLength={500}
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                            />
                        </label>
                        <label className="flex min-h-11 items-center gap-2">
                            <input
                                type="checkbox"
                                className="size-5 accent-sky-800"
                                checked={form.data.rerun}
                                onChange={(event) =>
                                    form.setData('rerun', event.target.checked)
                                }
                            />{' '}
                            Periksa ulang foto secara otomatis
                        </label>
                        <FormErrors errors={form.errors} />
                        <button
                            className="admin-button admin-primary"
                            disabled={form.processing}
                        >
                            Simpan koreksi
                        </button>
                    </form>
                </details>
            )}
        </div>
    );
}

function PaymentEvidence({
    base,
    entry,
    proof,
    additionalProofs,
}: {
    base: string;
    entry: Entry;
    proof: Doc | null;
    additionalProofs: Doc[];
}) {
    return (
        <section
            className="admin-panel space-y-4"
            aria-labelledby="payment-evidence-heading"
        >
            <h2 id="payment-evidence-heading" className="text-xl font-bold">
                {entry.total === 0 ? 'Pembayaran' : 'Bukti transfer'}
            </h2>
            {entry.total === 0 ? (
                <p className="text-slate-700">Biaya pendaftaran Rp0.</p>
            ) : (
                <>
                    <dl className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <dt className="text-sm text-slate-700">
                                Nama pemilik rekening pengirim
                            </dt>
                            <dd className="mt-1 font-semibold wrap-anywhere">
                                {entry.transfer_sender_name ??
                                    'Belum dicantumkan'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-700">
                                Tagihan pendaftaran
                            </dt>
                            <dd className="mt-1 font-semibold">
                                {money(entry.total)}
                            </dd>
                        </div>
                    </dl>
                    {proof ? (
                        [proof, ...additionalProofs].map((item, index) => (
                            <div
                                key={item.id}
                                className="space-y-2 border-t border-slate-200 pt-3"
                            >
                                <h3 className="font-semibold">
                                    {index === 0
                                        ? 'Transfer awal'
                                        : `Transfer tambahan ${index}`}{' '}
                                    {item.amount !== undefined &&
                                        money(item.amount)}
                                </h3>
                                <p>{item.sender ?? 'Belum dicantumkan'}</p>
                                <p>
                                    Tanggal transfer{' '}
                                    {item.transfer_date
                                        ? item.transfer_date
                                              .split('-')
                                              .reverse()
                                              .join('/')
                                        : 'belum diisi'}
                                </p>
                                <Document
                                    key={`${item.id}-${item.version}`}
                                    doc={item}
                                    base={base}
                                    active={entry.active}
                                    showTitle={false}
                                />
                            </div>
                        ))
                    ) : (
                        <p className="text-slate-700">
                            Belum ada bukti transfer.
                        </p>
                    )}
                </>
            )}
        </section>
    );
}

export default function RegistrationDetail({
    entry,
    participants,
    proof,
    additional_proofs,
    notice,
}: {
    entry: Entry;
    participants: Person[];
    proof: Doc | null;
    additional_proofs: Doc[];
    notice: string | null;
}) {
    const base = '/admin/pendaftaran/' + entry.reference;
    const cancel = useForm({ reason: '', confirm: false });

    return (
        <AdminLayout title="Pendaftaran">
            <SuccessNotice message={notice} />
            <div className="space-y-5">
                <Link
                    className="admin-button admin-secondary"
                    href="/admin/pendaftaran"
                >
                    <ArrowLeft size={18} /> Kembali ke daftar
                </Link>
                <section
                    className="admin-panel"
                    aria-labelledby="registration-detail-heading"
                >
                    <div className="flex flex-wrap items-center gap-3">
                        <h2
                            id="registration-detail-heading"
                            className="text-2xl font-bold tracking-tight"
                        >
                            {entry.reference}
                        </h2>
                        <span
                            className={
                                entry.active
                                    ? 'rounded-full bg-emerald-50 px-3 py-1 text-sm font-semibold text-emerald-800'
                                    : 'rounded-full bg-red-50 px-3 py-1 text-sm font-semibold text-red-800'
                            }
                        >
                            {entry.active ? 'Aktif' : 'Dibatalkan'}
                        </span>
                    </div>
                    <p className="mt-2 wrap-anywhere">
                        {entry.owner} · {entry.code}
                    </p>
                    {!entry.active && (
                        <p className="mt-2 text-slate-700">
                            Dibatalkan pada {date(entry.cancelled_at)}.
                        </p>
                    )}
                    <details className="group mt-4 border-t border-slate-200">
                        <summary className="admin-focus flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded font-semibold text-sky-900 [&::-webkit-details-marker]:hidden">
                            Kontak dan posisi
                            <ChevronDown
                                size={18}
                                className="shrink-0 group-open:rotate-180"
                            />
                        </summary>
                        <dl className="grid gap-3 pb-2 sm:grid-cols-2">
                            <div>
                                <dt className="text-sm text-slate-700">
                                    Nomor HP
                                </dt>
                                <dd className="font-medium wrap-anywhere">
                                    {entry.contact}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-700">
                                    Posisi
                                </dt>
                                <dd className="font-medium">
                                    {entry.position}
                                </dd>
                            </div>
                        </dl>
                    </details>
                </section>

                <PaymentEvidence
                    base={base}
                    entry={entry}
                    proof={proof}
                    additionalProofs={additional_proofs}
                />

                <section
                    className="admin-panel space-y-3"
                    aria-labelledby="registration-participants-heading"
                >
                    <h2
                        id="registration-participants-heading"
                        className="text-xl font-bold"
                    >
                        Peserta ({participants.length})
                    </h2>
                    {participants.map((person) => {
                        const price = entry.quote.participants?.find(
                            (row) => row.slot === person.slot,
                        );

                        return (
                            <details
                                className="group rounded-lg border border-slate-300"
                                key={person.slot}
                            >
                                <summary className="admin-focus flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-4 py-2 [&::-webkit-details-marker]:hidden">
                                    <span className="min-w-0">
                                        <span className="block font-semibold wrap-anywhere">
                                            {person.name}
                                        </span>
                                        <span className="block text-sm text-slate-700">
                                            {category(person.category)} ·{' '}
                                            {trip(person.trip)}
                                        </span>
                                    </span>
                                    <ChevronDown
                                        size={19}
                                        className="shrink-0 text-sky-900 group-open:rotate-180"
                                    />
                                </summary>
                                <div className="space-y-4 border-t border-slate-200 p-4">
                                    {price && (
                                        <p className="text-sm text-slate-700">
                                            Harga {money(price.full_price)} ·
                                            Subsidi {money(price.subsidy)} ·
                                            Tagihan {money(price.payable)}
                                        </p>
                                    )}
                                    <div className="grid gap-4 lg:grid-cols-[minmax(14rem,1fr)_minmax(0,2fr)]">
                                        <div className="space-y-3">
                                            <h3 className="font-semibold">
                                                Identitas peserta
                                            </h3>
                                            <Identity
                                                person={person}
                                                base={base}
                                                active={entry.active}
                                            />
                                        </div>
                                        <div className="space-y-3">
                                            <h3 className="font-semibold">
                                                Dokumen peserta
                                            </h3>
                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                                                {person.documents.map((doc) => (
                                                    <Document
                                                        key={
                                                            doc.id +
                                                            ':' +
                                                            doc.version
                                                        }
                                                        base={base}
                                                        doc={doc}
                                                        active={entry.active}
                                                    />
                                                ))}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </details>
                        );
                    })}
                </section>

                {entry.active && (
                    <details className="admin-panel border-red-300">
                        <summary className="admin-focus min-h-11 cursor-pointer rounded font-semibold text-red-800">
                            Batalkan pendaftaran
                        </summary>
                        <form
                            className="max-w-2xl space-y-3"
                            onSubmit={(event) => {
                                event.preventDefault();
                                cancel.post(base + '/batalkan', {
                                    preserveScroll: true,
                                });
                            }}
                        >
                            <p>
                                Kode dan identitas dapat digunakan kembali.
                                Riwayat tetap tersimpan. Selesaikan transfer
                                yang sudah masuk bersama panitia.
                            </p>
                            <label className="admin-label">
                                Alasan pembatalan
                                <textarea
                                    className="admin-input mt-2"
                                    required
                                    maxLength={500}
                                    value={cancel.data.reason}
                                    onChange={(event) =>
                                        cancel.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="flex min-h-11 items-center gap-2">
                                <input
                                    type="checkbox"
                                    className="size-5 accent-red-800"
                                    checked={cancel.data.confirm}
                                    onChange={(event) =>
                                        cancel.setData(
                                            'confirm',
                                            event.target.checked,
                                        )
                                    }
                                />{' '}
                                Saya mengonfirmasi pembatalan ini.
                            </label>
                            <FormErrors errors={cancel.errors} />
                            <button
                                className="admin-button border-red-800 bg-red-800 text-white"
                                disabled={
                                    cancel.processing || !cancel.data.confirm
                                }
                            >
                                Batalkan pendaftaran
                            </button>
                        </form>
                    </details>
                )}
            </div>
        </AdminLayout>
    );
}
