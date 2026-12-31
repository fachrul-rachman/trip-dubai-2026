import { Head } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    CheckCircle2,
    ChevronRight,
    CircleAlert,
    Copy,
    FileImage,
    LoaderCircle,
    Pencil,
    Plus,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode, Ref } from 'react';
import { challenge, request } from '@/registration/requests';
import { genderLabels } from '@/registration/gender';
import type { Gender } from '@/registration/gender';

type Trip = 'dubai' | 'dubai_umrah';
type Identity = {
    name: string;
    nik: string;
    kk_number: string;
    passport_number: string;
    gender: Gender | '';
};
type Form = Identity & { trip: Trip | null; contact: string };
type DocumentStatus = {
    status: 'pending' | 'processing' | 'invalid' | 'manual_review' | 'valid';
    message: string | null;
};
type Participant = {
    slot: number;
    category: 'reward' | 'self_funded';
    trip: Trip | null;
    data: Identity;
    complete: boolean;
    documents: Record<string, DocumentStatus | undefined>;
};
type Draft = {
    code: string;
    position: string | null;
    contact: string;
    allocation: number;
    original_count: number;
    cursor: number;
    step: 'participants' | 'summary' | 'payment';
    expires_at: string;
    consent: boolean;
    locked: boolean;
    summary_ready: boolean;
    transfer_sender_name: string | null;
    transfer_date: string | null;
    previous_transfers: { id: number; date: string | null }[];
    participants: Participant[];
    proof: DocumentStatus | null;
};
type Receipt = { reference: string; payable: boolean; updated?: boolean };
type State = {
    open: boolean;
    contact: string | null;
    contact_url: string | null;
    limit: number;
    site_key: string | null;
    prices: Record<Participant['category'], Record<Trip, number>>;
    draft: Draft | null;
    receipt: Receipt | null;
};
type Reward = { owner: string; position: string; allocation: number };
type Lookup = {
    status: 'already_registered' | 'self_funded_confirmation' | 'reward';
    reward: Reward | null;
};
type Checkout = {
    quote: {
        total: number;
        participants: {
            slot: number;
            category: string;
            trip: Trip;
            subsidy: number;
            payable: number;
        }[];
    };
    signature: string | null;
    payment: {
        reference: string;
        account: string | null;
        name: string | null;
        holder: string | null;
        deadline: string;
        support: string | null;
        support_url: string | null;
    } | null;
    can_submit: boolean;
};

const tripLabels: Record<Trip, string> = {
    dubai: 'Dubai',
    dubai_umrah: 'Dubai + Umroh',
};
const positions = ['MP', 'MD', 'RD', 'BDD'];
const types = [
    { key: 'ktp', label: 'KTP' },
    { key: 'kk', label: 'Kartu Keluarga' },
    { key: 'passport', label: 'Paspor' },
    { key: 'portrait', label: 'Pas foto' },
    { key: 'birth_certificate', label: 'Akta kelahiran', optional: true },
];
const money = (amount: number) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(amount);
const time = (value: string) =>
    new Intl.DateTimeFormat('id-ID', {
        timeZone: 'Asia/Jakarta',
        dateStyle: 'long',
        timeStyle: 'short',
    }).format(new Date(value)) + ' WIB';
const message = (error: unknown) =>
    error instanceof Error
        ? error.message
        : 'Permintaan belum berhasil. Coba kembali.';
const accepted = (doc?: DocumentStatus | null) =>
    doc?.status === 'valid' || doc?.status === 'manual_review';

function Panel({
    title,
    children,
    complete = false,
}: {
    title: string;
    children: ReactNode;
    complete?: boolean;
}) {
    return (
        <section className="admin-panel space-y-5">
            <h2 className="border-b border-sky-200 pb-4 text-2xl font-bold tracking-tight wrap-anywhere text-sky-950 sm:text-3xl">
                {complete && (
                    <CheckCircle2
                        aria-hidden="true"
                        className="registration-check mr-3 inline-block size-8 align-text-bottom text-emerald-700"
                    />
                )}
                {title}
            </h2>
            {children}
        </section>
    );
}

function Alert({
    alertRef,
    children,
}: {
    alertRef: Ref<HTMLParagraphElement>;
    children: ReactNode;
}) {
    return (
        <p
            className="admin-focus flex items-start gap-2 rounded-lg border border-red-300 bg-red-50 p-3 text-red-900"
            ref={alertRef}
            role="alert"
            tabIndex={-1}
        >
            <CircleAlert size={20} className="mt-0.5 shrink-0" />
            {children}
        </p>
    );
}

function SupportContact({
    contact,
    url,
}: {
    contact: string;
    url: string | null;
}) {
    if (!url) return contact;

    return (
        <a
            className="admin-focus font-semibold underline"
            href={url}
            target="_blank"
            rel="noreferrer"
        >
            {contact}
        </a>
    );
}

function Photo({
    slot,
    type,
    label,
    doc,
    busy,
    upload,
    remove,
}: {
    slot: number;
    type: string;
    label: string;
    doc?: DocumentStatus | null;
    busy: boolean;
    upload: (file: File, anchor: HTMLDivElement | null) => Promise<void>;
    remove: () => void;
}) {
    const [uploading, setUploading] = useState(false);
    const uploadChallenge = useRef<HTMLDivElement>(null);
    const status = doc?.status;
    const waiting = status === 'pending' || status === 'processing';
    const statusText = uploading
        ? 'Sedang mengunggah foto…'
        : (doc?.message ??
          (status === 'valid'
              ? 'Data sesuai'
              : status === 'processing'
                ? 'Foto sedang diperiksa.'
                : status === 'pending'
                  ? 'Foto menunggu giliran pemeriksaan.'
                  : ''));
    return (
        <div className="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-slate-200 py-3 last:border-b-0">
            <div className="min-w-0 grow">
                <h4 className="font-semibold">
                    {type === 'portrait' ? label : `Foto ${label}`}
                </h4>
                {type === 'portrait' && (
                    <p className="text-sm text-slate-700">
                        Wajah terlihat jelas, jangan memakai kacamata.
                    </p>
                )}
                {type === 'birth_certificate' && (
                    <p className="text-sm text-slate-700">
                        Khusus peserta di bawah 18 tahun (opsional).
                    </p>
                )}
                {statusText && (
                    <p
                        className={`mt-1 flex items-start gap-2 text-sm ${status === 'invalid' ? 'text-red-800' : status === 'manual_review' ? 'text-amber-900' : 'text-slate-700'}`}
                        role="status"
                    >
                        {uploading || (waiting && !doc?.message) ? (
                            <LoaderCircle
                                size={17}
                                className="shrink-0 text-sky-800 motion-safe:animate-spin"
                            />
                        ) : status === 'valid' ? (
                            <CheckCircle2
                                size={17}
                                className="shrink-0 text-emerald-700"
                            />
                        ) : status === 'invalid' ||
                          status === 'manual_review' ? (
                            <CircleAlert size={17} className="shrink-0" />
                        ) : (
                            <FileImage
                                size={17}
                                className="shrink-0 text-sky-800"
                            />
                        )}
                        {statusText}
                    </p>
                )}
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {doc && (
                    <>
                        <a
                            className="admin-focus inline-flex min-h-11 items-center px-2 font-medium text-sky-900 underline"
                            href={`/daftar/dokumen/${slot}/${type}`}
                            target="_blank"
                            rel="noreferrer"
                            aria-label={`Lihat foto ${label}`}
                        >
                            Lihat
                        </a>
                        <button
                            type="button"
                            className="admin-focus min-h-11 px-2 font-medium text-red-800"
                            disabled={busy}
                            onClick={remove}
                            aria-label={`Hapus foto ${label}`}
                        >
                            Hapus
                        </button>
                    </>
                )}
                <label className="cursor-pointer">
                    <input
                        type="file"
                        accept="image/*"
                        className="peer sr-only"
                        disabled={busy}
                        aria-label={`${doc ? 'Ganti' : 'Unggah'} foto ${label}`}
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (!file) return;
                            setUploading(true);
                            void upload(file, uploadChallenge.current).finally(
                                () => setUploading(false),
                            );
                        }}
                    />
                    <span className="admin-button admin-secondary peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-sky-700 peer-disabled:cursor-not-allowed peer-disabled:opacity-55">
                        {doc ? 'Ganti foto' : 'Unggah foto'}
                    </span>
                </label>
            </div>
            <div ref={uploadChallenge} className="basis-full empty:hidden" />
        </div>
    );
}

function TransferDate({
    label,
    value,
    busy,
    required,
    onChange,
}: {
    label: string;
    value: string | null;
    busy: boolean;
    required?: boolean;
    onChange: (value: string) => void;
}) {
    return (
        <label className="admin-label max-w-xs">
            {label}
            <input
                className="admin-input mt-1"
                type="date"
                value={value ?? ''}
                disabled={busy}
                required={required}
                onChange={(event) => onChange(event.target.value)}
            />
        </label>
    );
}

export default function Registration() {
    const [state, setState] = useState<State | null>(null);
    const [checkout, setCheckout] = useState<Checkout | null>(null);
    const [suffix, setSuffix] = useState('');
    const [verificationPhone, setVerificationPhone] = useState('');
    const [lookup, setLookup] = useState<Lookup | null>(null);
    const [count, setCount] = useState('1');
    const [position, setPosition] = useState('');
    const [editCount, setEditCount] = useState(false);
    const [confirmRemoval, setConfirmRemoval] = useState(false);
    const [authority, setAuthority] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState('');
    const [error, setError] = useState('');
    const [saveState, setSaveState] = useState('');
    const [form, setForm] = useState<Form | null>(null);
    const [senderName, setSenderName] = useState('');
    const errorAlert = useRef<HTMLParagraphElement>(null);
    const codeChallenge = useRef<HTMLDivElement>(null);
    const submitChallenge = useRef<HTMLDivElement>(null);
    const focusError = useRef(false);
    const pending = useRef<
        { slot: number; values: Form } | { senderName: string } | null
    >(null);
    const inFlight = useRef<Promise<void> | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const draft = state?.draft ?? null;
    const slot = draft?.cursor ?? 1;
    const participant = draft?.participants.find((row) => row.slot === slot);
    const hasPending =
        draft?.consent &&
        (draft.participants.some((row) =>
            Object.values(row.documents).some(
                (doc) =>
                    doc?.status === 'pending' || doc?.status === 'processing',
            ),
        ) ||
            draft.proof?.status === 'pending' ||
            draft.proof?.status === 'processing');

    const applyDraft = (value: Draft | null) =>
        setState((current) => current && { ...current, draft: value });
    useEffect(() => {
        if (error && focusError.current) {
            focusError.current = false;
            errorAlert.current?.focus();
        }
    }, [error]);

    useEffect(() => {
        request<State>('status')
            .then(setState)
            .catch((failure: unknown) => setError(message(failure)));

        const refreshPrices = () => {
            void request<State>('status')
                .then(({ prices }) =>
                    setState((current) => current && { ...current, prices }),
                )
                .catch(() => {});
        };
        window.addEventListener('focus', refreshPrices);
        return () => window.removeEventListener('focus', refreshPrices);
    }, []);

    useEffect(() => {
        if (participant && !pending.current && !inFlight.current)
            setForm({
                ...participant.data,
                trip: participant.trip,
                contact: draft?.contact ?? '',
            });
    }, [participant, draft?.contact]);

    useEffect(() => {
        if (!pending.current && !inFlight.current) {
            setSenderName(draft?.transfer_sender_name ?? '');
        }
    }, [draft?.transfer_sender_name]);

    useEffect(() => {
        if (draft?.step !== 'summary' && draft?.step !== 'payment') return;

        const refreshCheckout = () => {
            void request<Checkout>('ringkasan')
                .then(setCheckout)
                .catch((failure: unknown) => setError(message(failure)));
        };
        refreshCheckout();
        if (draft.step === 'summary' && !draft.locked) {
            window.addEventListener('focus', refreshCheckout);
            return () => window.removeEventListener('focus', refreshCheckout);
        }
    }, [draft?.step, draft?.locked]);

    useEffect(() => {
        if (!hasPending) return;
        const interval = window.setInterval(() => {
            if (pending.current || inFlight.current) return;
            request<State>('status')
                .then(setState)
                .catch(() => {});
        }, 4000);
        return () => window.clearInterval(interval);
    }, [hasPending]);

    useEffect(() => {
        const warn = (event: BeforeUnloadEvent) => {
            if (pending.current || inFlight.current) event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, []);

    async function flush(): Promise<void> {
        window.clearTimeout(timer.current);
        if (inFlight.current) await inFlight.current;
        const item = pending.current;
        if (!item) return;
        pending.current = null;
        setSaveState('Menyimpan…');
        const save =
            'slot' in item
                ? request<{ draft: Draft }>(
                      `peserta/${item.slot}`,
                      'PATCH',
                      item.values,
                  )
                : request<{ draft: Draft }>('pembayaran/pengirim', 'PATCH', {
                      transfer_sender_name: item.senderName,
                  });
        const job = save
            .then((result) => {
                applyDraft(result.draft);
                setSaveState(
                    pending.current ? 'Ada perubahan baru' : 'Tersimpan',
                );
            })
            .catch((failure: unknown) => {
                pending.current ??= item;
                setSaveState('Perubahan belum tersimpan');
                throw failure;
            });
        inFlight.current = job;
        try {
            await job;
        } finally {
            inFlight.current = null;
        }
        if (pending.current) await flush();
    }

    function edit<K extends keyof Form>(key: K, value: Form[K]) {
        if (!form) return;
        const current = pending.current;
        const values = {
            ...(current && 'values' in current ? current.values : form),
            [key]: value,
        };
        pending.current = { slot, values };
        setForm(values);
        scheduleSave();
    }

    function scheduleSave() {
        setSaveState('Ada perubahan baru');
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            void flush().catch((failure: unknown) =>
                setError(message(failure)),
            );
        }, 550);
    }

    async function run(operation: () => Promise<void>) {
        if (busy) return;
        setBusy(true);
        setError('');
        setFeedback('');
        try {
            await operation();
        } catch (failure: unknown) {
            focusError.current = true;
            setError(message(failure));
        } finally {
            setBusy(false);
        }
    }

    const mutate = async (
        path: string,
        method: string,
        body?: object | FormData,
    ) => {
        const result = await request<{ draft: Draft }>(path, method, body);
        applyDraft(result.draft);
        return result.draft;
    };
    const saveTransferDate = (value: string, proof?: number) =>
        run(async () => {
            await flush();
            await mutate(
                proof === undefined
                    ? 'pembayaran/tanggal'
                    : `pembayaran/tanggal/${proof}`,
                'PATCH',
                { transfer_date: value || null },
            );
        });
    const openSummary = async () => {
        await flush();
        await mutate('langkah', 'PATCH', { step: 'summary', slot });
        setCheckout(await request<Checkout>('ringkasan'));
    };
    const navigate = (target: number) =>
        run(async () => {
            await flush();
            await mutate('langkah', 'PATCH', {
                step: 'participants',
                slot: target,
            });
        });
    const upload = (
        target: number,
        type: string,
        file: File,
        anchor: HTMLDivElement | null,
    ) =>
        run(async () => {
            await flush();
            const data = new FormData();
            data.set('image', file);
            const token = await challenge(
                state?.site_key ?? null,
                'upload',
                anchor,
            );
            if (token) data.set('challenge', token);
            await mutate(`dokumen/${target}/${type}`, 'POST', data);
            setFeedback('Foto berhasil disimpan.');
        });
    const remove = (target: number, type: string) =>
        run(async () => {
            await flush();
            await mutate(`dokumen/${target}/${type}`, 'DELETE');
            setFeedback('Foto dihapus.');
        });
    const copy = (text: string) =>
        run(async () => {
            await navigator.clipboard.writeText(text);
            setFeedback('Berhasil disalin.');
        });
    const submit = () =>
        run(async () => {
            await flush();
            const response = await request<{ receipt: Receipt }>(
                'kirim',
                'POST',
                {
                    confirm,
                    signature: checkout?.signature,
                    challenge: await challenge(
                        state?.site_key ?? null,
                        'submit',
                        submitChallenge.current,
                    ),
                },
            );
            setState(
                (previous) =>
                    previous && {
                        ...previous,
                        draft: null,
                        receipt: response.receipt,
                    },
            );
            setCheckout(null);
        });
    const chooseCounts = () =>
        run(async () => {
            await flush();
            const resized = await mutate('peserta', 'PATCH', {
                count: Number(count),
                position: position || draft?.position,
                confirm_removal: confirmRemoval,
            });
            setEditCount(false);
            setConfirmRemoval(false);
            const previousCount = draft?.participants.length ?? 0;
            if (
                previousCount > 0 &&
                resized.participants.length > previousCount
            ) {
                await mutate('langkah', 'PATCH', {
                    step: 'participants',
                    slot: previousCount + 1,
                });
            }
        });

    const currentStep = state?.receipt
        ? 'Berhasil'
        : draft?.step === 'payment'
          ? 'Pembayaran'
          : draft?.step === 'summary'
            ? 'Ringkasan'
            : draft
              ? 'Peserta'
              : 'Kode agency';
    const steps = [
        'Kode agency',
        'Peserta',
        'Ringkasan',
        ...(draft?.locked || (checkout?.quote.total ?? 0) > 0
            ? ['Pembayaran']
            : []),
        'Berhasil',
    ];
    const isReward = (draft?.allocation ?? 0) > 0;
    const currentCount =
        (draft?.participants.length ?? 0) - (draft?.allocation ?? 0);
    const originalCount = draft?.original_count ?? 0;
    const minCount =
        originalCount > 0
            ? Math.max(0, originalCount - (draft?.allocation ?? 0))
            : isReward
              ? 0
              : 1;
    const maxCount =
        Math.max(state?.limit ?? 32, originalCount) - (draft?.allocation ?? 0);
    const validCount =
        count.trim() !== '' &&
        Number.isInteger(Number(count)) &&
        Number(count) >= minCount &&
        Number(count) <= maxCount;
    const removesParticipants = Number(count) < currentCount;
    const addingParticipants = isReward && currentCount === 0;
    const savesComplete = saveState === '' || saveState === 'Tersimpan';

    const countFields = (
        <div className="space-y-4" id="participant-count">
            <div className="grid gap-4 sm:grid-cols-2">
                <label className="font-semibold">
                    {isReward
                        ? 'Jumlah peserta biaya mandiri'
                        : 'Jumlah peserta'}
                    <input
                        type="number"
                        min={minCount}
                        max={maxCount}
                        className="admin-input mt-2"
                        value={count}
                        onChange={(event) => {
                            setCount(event.target.value);
                            setConfirmRemoval(false);
                        }}
                    />
                </label>
                {!isReward && !originalCount && (
                    <label className="font-semibold">
                        Posisi
                        <select
                            className="admin-input mt-2"
                            value={position || draft?.position || ''}
                            onChange={(event) =>
                                setPosition(event.target.value)
                            }
                        >
                            <option value="">Pilih posisi</option>
                            {positions.map((item) => (
                                <option key={item}>{item}</option>
                            ))}
                        </select>
                    </label>
                )}
            </div>
            {originalCount > 0 && (
                <p className="text-sm text-slate-700">
                    Peserta yang sudah terdaftar tidak dapat dikurangi.
                </p>
            )}
            {removesParticipants && (
                <label className="flex min-h-11 items-center gap-3">
                    <input
                        type="checkbox"
                        className="size-5 accent-sky-800"
                        checked={confirmRemoval}
                        onChange={(event) =>
                            setConfirmRemoval(event.target.checked)
                        }
                    />
                    Saya setuju data peserta yang dikurangi akan dihapus.
                </label>
            )}
            <div className="flex flex-wrap gap-3">
                <button
                    type="button"
                    className="admin-button admin-primary"
                    disabled={
                        busy ||
                        !validCount ||
                        (removesParticipants && !confirmRemoval) ||
                        (!isReward && !position && !draft?.position)
                    }
                    onClick={() => void chooseCounts()}
                >
                    {addingParticipants ? (
                        <>
                            <Plus size={18} aria-hidden="true" /> Tambah
                        </>
                    ) : (
                        'Simpan jumlah peserta'
                    )}
                </button>
                {editCount && (
                    <button
                        type="button"
                        className="admin-button admin-secondary"
                        onClick={() => setEditCount(false)}
                    >
                        Batal
                    </button>
                )}
            </div>
        </div>
    );
    const documentsReady = draft?.participants.every((row) =>
        types.every(
            ({ key, optional }) => optional || accepted(row.documents[key]),
        ),
    );
    const missingGender = draft?.participants.find((row) => !row.data.gender);
    const invalidDocuments = draft?.participants.some((row) =>
        types.some(({ key }) => row.documents[key]?.status === 'invalid'),
    );

    const consentPanel = (
        <div className="space-y-3 rounded-lg border border-sky-200 bg-sky-50 p-4">
            <label className="flex min-h-11 items-start gap-3">
                <input
                    type="checkbox"
                    className="mt-1 size-5 shrink-0 accent-sky-800"
                    checked={authority}
                    onChange={(event) => setAuthority(event.target.checked)}
                />
                Saya menyetujui pemeriksaan foto dokumen dan berwenang
                memberikan data seluruh peserta.
            </label>
            <button
                type="button"
                className="admin-button admin-primary"
                disabled={busy || !authority}
                onClick={() =>
                    void run(async () => {
                        await flush();
                        await mutate('persetujuan', 'POST', {
                            authority,
                        });
                    })
                }
            >
                Setujui dan lanjut
            </button>
        </div>
    );

    return (
        <div className="min-h-dvh bg-sky-50/60 text-slate-900">
            <Head title="Pendaftaran Dubai & Umroh" />
            <header className="border-b border-sky-200 bg-white px-4 py-5 sm:px-8">
                <p className="font-bold text-sky-900">Trip AMG</p>
                <h1 className="mt-1 text-3xl font-bold tracking-tight">
                    Pendaftaran Dubai &amp; Umroh
                </h1>
            </header>
            <main className="grid gap-6 p-4 sm:p-8 lg:grid-cols-[14rem_minmax(0,1fr)] xl:grid-cols-[16rem_minmax(0,1fr)]">
                <aside aria-label="Langkah pendaftaran" className="min-w-0">
                    <ol className="flex flex-wrap gap-2 text-sm lg:grid lg:gap-3">
                        {steps.map((step, index) => (
                            <li
                                key={step}
                                aria-current={
                                    currentStep === step ? 'step' : undefined
                                }
                                className={`flex items-center gap-2 rounded-lg px-3 py-2 ${currentStep === step ? 'bg-sky-100 font-bold text-sky-950' : 'text-slate-700'}`}
                            >
                                {index < steps.indexOf(currentStep) ? (
                                    <CheckCircle2
                                        size={17}
                                        className="text-emerald-700"
                                    />
                                ) : (
                                    <ChevronRight size={17} />
                                )}
                                {step}
                            </li>
                        ))}
                    </ol>
                    {draft && !draft.locked && (
                        <p className="mt-4 text-sm text-slate-700">
                            Draf tersedia hingga {time(draft.expires_at)}.
                        </p>
                    )}
                    {state?.contact && (
                        <p className="mt-3 text-sm wrap-anywhere text-slate-700">
                            Butuh bantuan?{' '}
                            <SupportContact
                                contact={state.contact}
                                url={state.contact_url}
                            />
                        </p>
                    )}
                </aside>
                <div className="min-w-0 space-y-5">
                    {error && <Alert alertRef={errorAlert}>{error}</Alert>}
                    {feedback && (
                        <p
                            className="font-medium text-emerald-800"
                            role="status"
                        >
                            {feedback}
                        </p>
                    )}
                    {!state && !error && (
                        <p className="flex items-center gap-2" role="status">
                            <LoaderCircle size={20} /> Memuat pendaftaran…
                        </p>
                    )}
                    {state?.receipt && (
                        <Panel
                            title={
                                state.receipt.updated
                                    ? 'Pembaruan data berhasil'
                                    : 'Pendaftaran diterima'
                            }
                            complete
                        >
                            <p>
                                Nomor referensi{' '}
                                <strong>{state.receipt.reference}</strong>
                            </p>
                            <p>
                                Simpan nomor referensi ini sebagai bukti
                                pendaftaran.
                            </p>
                            {state.receipt.payable && (
                                <p>
                                    Panitia akan memeriksa bukti transfer Anda.
                                </p>
                            )}
                            <div className="flex flex-wrap gap-3">
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() =>
                                        void copy(state.receipt!.reference)
                                    }
                                >
                                    <Copy size={18} /> Salin referensi
                                </button>
                                <button
                                    type="button"
                                    className="admin-button admin-primary"
                                    disabled={busy}
                                    onClick={() =>
                                        void run(async () => {
                                            await request('baru', 'POST', {
                                                reference:
                                                    state.receipt!.reference,
                                            });
                                            window.location.assign('/daftar');
                                        })
                                    }
                                >
                                    <Plus size={18} aria-hidden="true" /> Daftar
                                    / perbarui data
                                </button>
                            </div>
                        </Panel>
                    )}
                    {state && !state.receipt && !draft && (
                        <Panel
                            title={
                                lookup
                                    ? `Hasil pemeriksaan kode AZHR${suffix}`
                                    : 'Masukkan kode agency'
                            }
                        >
                            {!lookup && (
                                <div className="space-y-2 text-slate-700">
                                    <p>
                                        Siapkan foto KTP, Kartu Keluarga,
                                        paspor, dan pas foto untuk setiap
                                        peserta. Bukti transfer diperlukan jika
                                        ada biaya.
                                    </p>
                                    <p>
                                        Draf tersimpan selama 24 jam dan dapat
                                        dibuka kembali di browser yang sama.
                                    </p>
                                </div>
                            )}
                            {!state.open ? (
                                <p className="font-semibold">
                                    Pendaftaran sedang ditutup.
                                </p>
                            ) : !lookup ? (
                                <form
                                    className="max-w-xl"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        void run(async () =>
                                            setLookup(
                                                await request<Lookup>(
                                                    'kode',
                                                    'POST',
                                                    {
                                                        suffix,
                                                        challenge:
                                                            await challenge(
                                                                state.site_key,
                                                                'eligibility',
                                                                codeChallenge.current,
                                                            ),
                                                    },
                                                ),
                                            ),
                                        );
                                    }}
                                >
                                    <label
                                        className="admin-label"
                                        htmlFor="suffix"
                                    >
                                        Bagian kode setelah AZHR
                                    </label>
                                    <div className="flex items-center gap-2">
                                        <span className="rounded-lg bg-slate-100 p-3 font-semibold">
                                            AZHR
                                        </span>
                                        <input
                                            id="suffix"
                                            className="admin-input"
                                            value={suffix}
                                            inputMode="numeric"
                                            pattern="[0-9]{1,251}"
                                            aria-describedby="suffix-help"
                                            maxLength={255}
                                            required
                                            onChange={(event) =>
                                                setSuffix(
                                                    event.target.value
                                                        .trim()
                                                        .replace(
                                                            /^AZHR\s*/i,
                                                            '',
                                                        ),
                                                )
                                            }
                                        />
                                    </div>
                                    <p
                                        id="suffix-help"
                                        className="mt-2 text-sm text-slate-700"
                                    >
                                        Masukkan angka lengkap, termasuk nol di
                                        depan.
                                    </p>
                                    <button
                                        className="admin-button admin-primary mt-4"
                                        disabled={busy}
                                    >
                                        Periksa kode <ArrowRight size={18} />
                                    </button>
                                    <div
                                        ref={codeChallenge}
                                        className="mt-3 empty:hidden"
                                    />
                                </form>
                            ) : (
                                <div className="space-y-4">
                                    {lookup.status === 'reward' &&
                                        lookup.reward && (
                                            <dl className="grid gap-3 text-slate-800 sm:grid-cols-3">
                                                <div>
                                                    <dt>Nama pemilik</dt>
                                                    <dd className="font-semibold">
                                                        {lookup.reward.owner}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt>Posisi</dt>
                                                    <dd className="font-semibold">
                                                        {lookup.reward.position}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt>Jatah reward</dt>
                                                    <dd className="font-semibold">
                                                        {
                                                            lookup.reward
                                                                .allocation
                                                        }{' '}
                                                        peserta
                                                    </dd>
                                                </div>
                                            </dl>
                                        )}
                                    {lookup.status ===
                                        'self_funded_confirmation' && (
                                        <p
                                            className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-lg font-bold text-amber-950"
                                            role="status"
                                        >
                                            Kode ini belum ditemukan dalam
                                            daftar reward.
                                        </p>
                                    )}
                                    {lookup.status === 'already_registered' && (
                                        <form
                                            className="space-y-4"
                                            onSubmit={(event) => {
                                                event.preventDefault();
                                                void run(async () => {
                                                    await mutate(
                                                        'perbarui',
                                                        'POST',
                                                        {
                                                            suffix,
                                                            contact:
                                                                verificationPhone,
                                                            challenge:
                                                                await challenge(
                                                                    state.site_key,
                                                                    'draft',
                                                                    codeChallenge.current,
                                                                ),
                                                        },
                                                    );
                                                    setLookup(null);
                                                    setVerificationPhone('');
                                                });
                                            }}
                                        >
                                            <p>
                                                Kode sudah terdaftar. Masukkan
                                                nomor HP saat pendaftaran untuk
                                                memperbarui data.
                                            </p>
                                            <p>
                                                Anda hanya perlu membayar jika
                                                menambah peserta.
                                            </p>
                                            <label className="admin-label">
                                                Nomor HP terdaftar
                                                <input
                                                    className="admin-input mt-1"
                                                    type="tel"
                                                    required
                                                    value={verificationPhone}
                                                    onChange={(event) =>
                                                        setVerificationPhone(
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                            </label>
                                            <button
                                                type="submit"
                                                className="admin-button admin-primary"
                                                disabled={busy}
                                            >
                                                Perbarui data
                                            </button>
                                        </form>
                                    )}
                                    <div className="flex flex-wrap gap-3">
                                        <button
                                            type="button"
                                            className="admin-button admin-secondary"
                                            disabled={busy}
                                            onClick={() => {
                                                setLookup(null);
                                                setError('');
                                            }}
                                        >
                                            Periksa kembali kode
                                        </button>
                                        {lookup.status !==
                                            'already_registered' && (
                                            <button
                                                type="button"
                                                className="admin-button admin-secondary"
                                                disabled={busy}
                                                onClick={() =>
                                                    void run(async () => {
                                                        await mutate(
                                                            'draf',
                                                            'POST',
                                                            {
                                                                suffix,
                                                                confirmed_reward:
                                                                    lookup.reward,
                                                                confirm_self_funded:
                                                                    lookup.status ===
                                                                    'self_funded_confirmation',
                                                                challenge:
                                                                    await challenge(
                                                                        state.site_key,
                                                                        'draft',
                                                                        codeChallenge.current,
                                                                    ),
                                                            },
                                                        );
                                                        setLookup(null);
                                                    })
                                                }
                                            >
                                                {lookup.reward
                                                    ? 'Lanjut isi peserta'
                                                    : 'Lanjut dengan biaya mandiri'}
                                            </button>
                                        )}
                                    </div>
                                    <div
                                        ref={codeChallenge}
                                        className="empty:hidden"
                                    />
                                </div>
                            )}
                        </Panel>
                    )}
                    {draft?.step === 'participants' && (
                        <>
                            {!participant && (
                                <Panel title="Jumlah peserta dan posisi">
                                    {countFields}
                                </Panel>
                            )}

                            {participant && form && (
                                <Panel
                                    title={`Peserta ${slot} dari ${draft.participants.length}`}
                                >
                                    {originalCount > 0 &&
                                        draft.allocation > originalCount && (
                                            <p className="text-sky-900">
                                                Lengkapi{' '}
                                                {draft.allocation -
                                                    originalCount}{' '}
                                                jatah peserta reward baru.
                                            </p>
                                        )}
                                    <div
                                        className="flex flex-wrap gap-2"
                                        aria-label="Daftar peserta"
                                    >
                                        {draft.participants.map((row) => (
                                            <button
                                                key={row.slot}
                                                type="button"
                                                aria-pressed={row.slot === slot}
                                                onClick={() =>
                                                    void navigate(row.slot)
                                                }
                                                className="admin-button admin-secondary aria-pressed:bg-sky-100"
                                                disabled={busy}
                                            >
                                                {row.complete && (
                                                    <CheckCircle2
                                                        aria-hidden="true"
                                                        size={17}
                                                        className="registration-check text-emerald-700"
                                                    />
                                                )}{' '}
                                                Peserta {row.slot}
                                                {row.complete && (
                                                    <span className="sr-only">
                                                        , data lengkap
                                                    </span>
                                                )}
                                            </button>
                                        ))}
                                        {!draft.locked &&
                                            (!isReward ||
                                                maxCount > 0 ||
                                                currentCount > 0) && (
                                                <button
                                                    type="button"
                                                    className="admin-button admin-secondary"
                                                    disabled={busy}
                                                    aria-expanded={editCount}
                                                    aria-controls={
                                                        editCount
                                                            ? 'participant-count'
                                                            : undefined
                                                    }
                                                    onClick={() => {
                                                        setCount(
                                                            String(
                                                                Math.max(
                                                                    1,
                                                                    currentCount,
                                                                ),
                                                            ),
                                                        );
                                                        setConfirmRemoval(
                                                            false,
                                                        );
                                                        setEditCount(
                                                            !editCount,
                                                        );
                                                    }}
                                                >
                                                    {addingParticipants ? (
                                                        <Plus
                                                            size={18}
                                                            aria-hidden="true"
                                                        />
                                                    ) : (
                                                        <Pencil
                                                            size={18}
                                                            aria-hidden="true"
                                                        />
                                                    )}
                                                    {addingParticipants
                                                        ? 'Tambah'
                                                        : 'Ubah'}
                                                </button>
                                            )}
                                    </div>
                                    {editCount && (
                                        <section
                                            className="space-y-3 rounded-lg border border-sky-200 bg-sky-50 p-4"
                                            aria-label={
                                                isReward
                                                    ? 'Peserta tambahan'
                                                    : 'Jumlah peserta'
                                            }
                                        >
                                            {isReward && (
                                                <p className="font-semibold text-sky-950">
                                                    Peserta tambahan dikenai
                                                    biaya mandiri.
                                                </p>
                                            )}
                                            {countFields}
                                        </section>
                                    )}

                                    <fieldset>
                                        <legend className="admin-label">
                                            Pilihan perjalanan
                                        </legend>
                                        {slot <= originalCount && (
                                            <p className="text-sm text-slate-700">
                                                Perjalanan sudah terdaftar dan
                                                tidak dapat diubah.
                                            </p>
                                        )}
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            {(
                                                Object.keys(
                                                    tripLabels,
                                                ) as Trip[]
                                            ).map((trip) => (
                                                <label
                                                    key={trip}
                                                    className={`flex min-h-16 items-center gap-3 rounded-lg border border-slate-500 px-4 py-3 ${form.trip === trip ? 'bg-sky-100' : 'bg-white'}`}
                                                >
                                                    <input
                                                        type="radio"
                                                        name="trip"
                                                        className="size-5 shrink-0 accent-sky-800"
                                                        checked={
                                                            form.trip === trip
                                                        }
                                                        disabled={
                                                            draft.locked ||
                                                            slot <=
                                                                originalCount
                                                        }
                                                        onChange={() =>
                                                            edit('trip', trip)
                                                        }
                                                    />
                                                    <span>
                                                        <strong className="block">
                                                            {tripLabels[trip]}
                                                        </strong>
                                                        {!draft.locked &&
                                                            slot >
                                                                originalCount &&
                                                            state &&
                                                            money(
                                                                state.prices[
                                                                    participant
                                                                        .category
                                                                ][trip],
                                                            )}
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                    </fieldset>
                                    <h3 className="text-lg font-bold text-sky-950">
                                        Identitas peserta
                                    </h3>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {(
                                            [
                                                {
                                                    key: 'name',
                                                    label: 'Nama lengkap',
                                                    max: 255,
                                                },
                                                {
                                                    key: 'nik',
                                                    label: 'NIK (16 digit)',
                                                    max: 16,
                                                },
                                                {
                                                    key: 'kk_number',
                                                    label: 'Nomor KK (16 digit)',
                                                    max: 16,
                                                },
                                                {
                                                    key: 'passport_number',
                                                    label: 'Nomor paspor',
                                                    max: 32,
                                                },
                                            ] as const
                                        ).map(({ key, label, max }) => (
                                            <label
                                                className="font-semibold"
                                                key={key}
                                            >
                                                {label}
                                                <input
                                                    className="admin-input mt-2"
                                                    value={form[key]}
                                                    maxLength={max}
                                                    inputMode={
                                                        key === 'nik' ||
                                                        key === 'kk_number'
                                                            ? 'numeric'
                                                            : undefined
                                                    }
                                                    readOnly={
                                                        key === 'name' &&
                                                        slot === 1 &&
                                                        draft.allocation > 0
                                                    }
                                                    onChange={(event) =>
                                                        edit(
                                                            key,
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                            </label>
                                        ))}
                                        <label className="font-semibold">
                                            Jenis kelamin
                                            <select
                                                className="admin-input mt-2"
                                                value={form.gender}
                                                required
                                                onChange={(event) =>
                                                    edit(
                                                        'gender',
                                                        event.target
                                                            .value as Gender,
                                                    )
                                                }
                                            >
                                                <option value="" disabled>
                                                    Pilih jenis kelamin
                                                </option>
                                                {Object.entries(
                                                    genderLabels,
                                                ).map(([value, label]) => (
                                                    <option
                                                        value={value}
                                                        key={value}
                                                    >
                                                        {label}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                        {slot === 1 && (
                                            <label className="font-semibold">
                                                Nomor HP untuk pendaftaran
                                                <input
                                                    type="tel"
                                                    className="admin-input mt-2"
                                                    value={form.contact}
                                                    maxLength={32}
                                                    onChange={(event) =>
                                                        edit(
                                                            'contact',
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                            </label>
                                        )}
                                    </div>
                                    <section
                                        className="space-y-3 border-t border-sky-200 pt-5"
                                        aria-label="Foto dokumen peserta"
                                    >
                                        <h3 className="text-xl font-bold text-sky-950">
                                            Foto dokumen peserta
                                        </h3>
                                        {!draft.consent && consentPanel}
                                        {draft.consent && (
                                            <div>
                                                {types.map(({ key, label }) => (
                                                    <Photo
                                                        key={key}
                                                        slot={slot}
                                                        type={key}
                                                        label={label}
                                                        busy={busy}
                                                        doc={
                                                            participant
                                                                .documents[key]
                                                        }
                                                        upload={(
                                                            file,
                                                            anchor,
                                                        ) =>
                                                            upload(
                                                                slot,
                                                                key,
                                                                file,
                                                                anchor,
                                                            )
                                                        }
                                                        remove={() =>
                                                            void remove(
                                                                slot,
                                                                key,
                                                            )
                                                        }
                                                    />
                                                ))}
                                            </div>
                                        )}
                                    </section>
                                    <p
                                        className="flex items-center gap-2 text-sm text-slate-700"
                                        role="status"
                                    >
                                        {saveState === 'Tersimpan' && (
                                            <CheckCircle2
                                                aria-hidden="true"
                                                size={17}
                                                className="registration-check shrink-0 text-emerald-700"
                                            />
                                        )}
                                        {saveState}
                                    </p>
                                    <div className="flex flex-wrap gap-3">
                                        {slot > 1 && (
                                            <button
                                                type="button"
                                                className="admin-button admin-secondary"
                                                disabled={busy}
                                                onClick={() =>
                                                    void navigate(slot - 1)
                                                }
                                            >
                                                <ArrowLeft size={18} /> Peserta
                                                sebelumnya
                                            </button>
                                        )}
                                        {slot < draft.participants.length && (
                                            <button
                                                type="button"
                                                className="admin-button admin-primary"
                                                disabled={busy}
                                                onClick={() =>
                                                    void navigate(slot + 1)
                                                }
                                            >
                                                Peserta berikutnya{' '}
                                                <ArrowRight size={18} />
                                            </button>
                                        )}
                                        {slot === draft.participants.length &&
                                            draft.summary_ready &&
                                            savesComplete &&
                                            !editCount && (
                                                <button
                                                    type="button"
                                                    className="admin-button admin-primary"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        void run(openSummary)
                                                    }
                                                >
                                                    Lanjut ke ringkasan{' '}
                                                    <ArrowRight size={18} />
                                                </button>
                                            )}
                                    </div>
                                    {slot === draft.participants.length &&
                                        !draft.summary_ready &&
                                        savesComplete &&
                                        !editCount && (
                                            <p className="text-sm text-slate-700">
                                                {draft.participants.every(
                                                    (row) => row.complete,
                                                )
                                                    ? 'Periksa nomor HP dan jumlah peserta untuk membuka ringkasan.'
                                                    : 'Lengkapi pilihan perjalanan, identitas, dan foto semua peserta untuk membuka ringkasan.'}
                                            </p>
                                        )}
                                </Panel>
                            )}
                            {!draft.locked && (
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                'Mulai lagi dan hapus draf serta foto yang sudah tersimpan?',
                                            )
                                        )
                                            void run(async () => {
                                                await flush();
                                                await mutate('draf', 'DELETE', {
                                                    confirm: true,
                                                });
                                                setForm(null);
                                                setCheckout(null);
                                                setSuffix('');
                                            });
                                    }}
                                >
                                    Ganti kode dan hapus draf
                                </button>
                            )}
                        </>
                    )}
                    {draft?.step === 'summary' && (
                        <Panel title="Ringkasan peserta">
                            {missingGender && (
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() =>
                                        void navigate(missingGender.slot)
                                    }
                                >
                                    Isi jenis kelamin peserta{' '}
                                    {missingGender.slot}
                                </button>
                            )}
                            {checkout && (
                                <>
                                    <div
                                        className="admin-focus overflow-x-auto"
                                        role="region"
                                        aria-label="Rincian peserta"
                                        tabIndex={0}
                                    >
                                        <table className="w-full min-w-[36rem] text-left [&_td]:p-3 [&_th]:p-3">
                                            <thead className="bg-sky-50">
                                                <tr>
                                                    {[
                                                        'Peserta',
                                                        'Kategori',
                                                        'Perjalanan',
                                                        'Subsidi',
                                                        'Biaya',
                                                    ].map((label) => (
                                                        <th
                                                            scope="col"
                                                            key={label}
                                                        >
                                                            {label}
                                                        </th>
                                                    ))}
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {checkout.quote.participants.map(
                                                    (row) => (
                                                        <tr
                                                            className="border-b border-slate-200"
                                                            key={row.slot}
                                                        >
                                                            <td>
                                                                {
                                                                    draft.participants.find(
                                                                        (
                                                                            participantRow,
                                                                        ) =>
                                                                            participantRow.slot ===
                                                                            row.slot,
                                                                    )?.data.name
                                                                }
                                                            </td>
                                                            <td>
                                                                {row.category ===
                                                                'reward'
                                                                    ? 'Reward'
                                                                    : 'Biaya mandiri'}
                                                            </td>
                                                            <td>
                                                                {
                                                                    tripLabels[
                                                                        row.trip
                                                                    ]
                                                                }
                                                            </td>
                                                            <td>
                                                                {money(
                                                                    row.subsidy,
                                                                )}
                                                            </td>
                                                            <td>
                                                                {row.slot <=
                                                                originalCount
                                                                    ? 'Sudah terdaftar'
                                                                    : money(
                                                                          row.payable,
                                                                      )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                    <p className="text-xl font-bold">
                                        {originalCount
                                            ? 'Biaya tambahan'
                                            : 'Total'}{' '}
                                        {money(checkout.quote.total)}
                                    </p>
                                </>
                            )}
                            {draft.previous_transfers.length > 0 && (
                                <section
                                    className="space-y-3"
                                    aria-label="Tanggal transfer sebelumnya"
                                >
                                    <h3 className="font-semibold">
                                        Tanggal transfer sebelumnya
                                    </h3>
                                    <p className="text-sm text-slate-700">
                                        Lengkapi atau perbaiki tanggal sesuai
                                        bukti transfer yang sudah dikirim.
                                    </p>
                                    {draft.previous_transfers.map(
                                        (item, index) => (
                                            <TransferDate
                                                key={item.id}
                                                label={
                                                    index === 0
                                                        ? 'Transfer awal'
                                                        : `Transfer tambahan ${index}`
                                                }
                                                value={item.date}
                                                busy={busy}
                                                onChange={(value) =>
                                                    void saveTransferDate(
                                                        value,
                                                        item.id,
                                                    )
                                                }
                                            />
                                        ),
                                    )}
                                </section>
                            )}
                            {!draft.consent && consentPanel}
                            {draft.consent && !documentsReady && (
                                <p role="status">
                                    {invalidDocuments
                                        ? 'Ada foto yang perlu diperbaiki. Buka kembali data peserta untuk melihat rinciannya.'
                                        : draft.participants.some((row) =>
                                                Object.values(
                                                    row.documents,
                                                ).some(
                                                    (doc) =>
                                                        doc?.status ===
                                                        'processing',
                                                ),
                                            )
                                          ? 'Foto sedang diperiksa.'
                                          : hasPending
                                            ? 'Beberapa foto menunggu giliran pemeriksaan.'
                                            : 'Ada foto yang perlu diperbaiki. Buka kembali data peserta untuk melihat rinciannya.'}
                                </p>
                            )}
                            {draft.consent &&
                                documentsReady &&
                                draft.participants.some((row) =>
                                    Object.values(row.documents).some(
                                        (doc) =>
                                            doc?.status === 'manual_review',
                                    ),
                                ) && (
                                    <p
                                        className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-amber-950"
                                        role="status"
                                    >
                                        Foto dokumen tersimpan. Anda bisa
                                        melanjutkan pendaftaran.
                                    </p>
                                )}
                            {checkout?.quote.total === 0 &&
                                documentsReady &&
                                draft.consent && (
                                    <label className="flex min-h-11 items-center gap-3">
                                        <input
                                            type="checkbox"
                                            className="size-5 accent-sky-800"
                                            checked={confirm}
                                            onChange={(event) =>
                                                setConfirm(event.target.checked)
                                            }
                                        />{' '}
                                        Saya sudah memeriksa data dan siap
                                        mengirim.
                                    </label>
                                )}
                            <div className="flex flex-wrap gap-3">
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() => void navigate(slot)}
                                >
                                    <ArrowLeft size={18} /> Kembali ke peserta
                                </button>
                                {checkout && !checkout.can_submit && (
                                    <p className="self-center font-semibold">
                                        Pendaftaran belum dapat dikirim. Hubungi
                                        panitia.
                                    </p>
                                )}
                                {checkout &&
                                    checkout.can_submit &&
                                    draft.consent &&
                                    documentsReady &&
                                    !missingGender &&
                                    (checkout.quote.total === 0 ? (
                                        <button
                                            type="button"
                                            className="admin-button admin-primary"
                                            disabled={busy || !confirm}
                                            onClick={() => void submit()}
                                        >
                                            {originalCount
                                                ? 'Simpan pembaruan'
                                                : 'Kirim pendaftaran'}
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            className="admin-button admin-primary"
                                            disabled={busy}
                                            onClick={() =>
                                                void run(async () => {
                                                    if (draft.locked) {
                                                        setCheckout(
                                                            await request<Checkout>(
                                                                'ringkasan',
                                                            ),
                                                        );
                                                        await mutate(
                                                            'langkah',
                                                            'PATCH',
                                                            {
                                                                step: 'payment',
                                                                slot,
                                                            },
                                                        );
                                                        return;
                                                    }
                                                    const result =
                                                        await request<
                                                            Checkout & {
                                                                draft: Draft;
                                                            }
                                                        >(
                                                            'pembayaran',
                                                            'POST',
                                                            {
                                                                signature:
                                                                    checkout.signature,
                                                            },
                                                        );
                                                    setCheckout(result);
                                                    applyDraft(result.draft);
                                                })
                                            }
                                        >
                                            Lanjut ke pembayaran{' '}
                                            <ArrowRight size={18} />
                                        </button>
                                    ))}
                            </div>
                            <div
                                ref={submitChallenge}
                                className="empty:hidden"
                            />
                        </Panel>
                    )}
                    {draft?.step === 'payment' && checkout?.payment && (
                        <Panel title="Pembayaran">
                            {missingGender && (
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() =>
                                        void navigate(missingGender.slot)
                                    }
                                >
                                    Isi jenis kelamin peserta{' '}
                                    {missingGender.slot}
                                </button>
                            )}
                            <p className="text-2xl font-bold">
                                {money(checkout.quote.total)}
                            </p>
                            <dl className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <dt>Bank</dt>
                                    <dd className="font-semibold">
                                        {checkout.payment.name}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Pemilik rekening</dt>
                                    <dd className="font-semibold">
                                        {checkout.payment.holder}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Nomor rekening</dt>
                                    <dd className="font-semibold">
                                        {checkout.payment.account ??
                                            'Ditahan untuk pemeriksaan panitia'}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Batas pendaftaran</dt>
                                    <dd className="font-semibold">
                                        {time(checkout.payment.deadline)}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Referensi draf</dt>
                                    <dd className="font-semibold">
                                        {checkout.payment.reference}
                                    </dd>
                                </div>
                            </dl>
                            <div className="flex flex-wrap gap-3">
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={!checkout.payment.account}
                                    onClick={() =>
                                        checkout.payment?.account &&
                                        void copy(checkout.payment.account)
                                    }
                                >
                                    <Copy size={18} /> Salin rekening
                                </button>
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={!checkout.payment.account}
                                    onClick={() =>
                                        void copy(String(checkout.quote.total))
                                    }
                                >
                                    <Copy size={18} /> Salin nominal
                                </button>
                            </div>
                            <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-950">
                                Jika sudah transfer tetapi belum bisa mengirim
                                pendaftaran, hubungi panitia
                                {checkout.payment.support && (
                                    <>
                                        {' '}
                                        di{' '}
                                        <SupportContact
                                            contact={checkout.payment.support}
                                            url={checkout.payment.support_url}
                                        />
                                    </>
                                )}
                                . Jangan transfer kembali.
                            </p>
                            <div className="max-w-2xl">
                                <label
                                    htmlFor="transfer-sender-name"
                                    className="admin-label"
                                >
                                    Nama pemilik rekening pengirim
                                </label>
                                <input
                                    id="transfer-sender-name"
                                    className="admin-input"
                                    maxLength={150}
                                    required
                                    value={senderName}
                                    aria-describedby="transfer-sender-help"
                                    onChange={(event) => {
                                        const value = event.target.value;
                                        setSenderName(value);
                                        pending.current = { senderName: value };
                                        scheduleSave();
                                    }}
                                />
                                <p
                                    id="transfer-sender-help"
                                    className="mt-2 text-sm text-slate-700"
                                >
                                    Isi nama pada rekening yang digunakan untuk
                                    transfer.
                                </p>
                                {saveState && (
                                    <p
                                        className="mt-1 text-sm text-slate-700"
                                        role="status"
                                    >
                                        {saveState}
                                    </p>
                                )}
                                <div className="mt-4">
                                    <TransferDate
                                        label="Tanggal transfer (wajib)"
                                        value={draft.transfer_date}
                                        busy={busy}
                                        required
                                        onChange={(value) =>
                                            void saveTransferDate(value)
                                        }
                                    />
                                    <p className="mt-2 text-sm text-slate-700">
                                        Pilih tanggal sesuai bukti transfer.
                                    </p>
                                </div>
                                <Photo
                                    slot={0}
                                    type="transfer_proof"
                                    label="bukti transfer"
                                    doc={draft.proof}
                                    busy={busy}
                                    upload={(file, anchor) =>
                                        upload(
                                            0,
                                            'transfer_proof',
                                            file,
                                            anchor,
                                        )
                                    }
                                    remove={() =>
                                        void remove(0, 'transfer_proof')
                                    }
                                />
                            </div>
                            <label className="flex min-h-11 items-center gap-3">
                                <input
                                    type="checkbox"
                                    className="size-5 accent-sky-800"
                                    checked={confirm}
                                    onChange={(event) =>
                                        setConfirm(event.target.checked)
                                    }
                                />{' '}
                                Saya sudah memeriksa data dan siap mengirim.
                            </label>
                            <div className="flex flex-wrap gap-3">
                                <button
                                    type="button"
                                    className="admin-button admin-secondary"
                                    disabled={busy}
                                    onClick={() => void run(openSummary)}
                                >
                                    <ArrowLeft size={18} /> Kembali ke ringkasan
                                </button>
                                <button
                                    type="button"
                                    className="admin-button admin-primary"
                                    disabled={
                                        busy ||
                                        !confirm ||
                                        !checkout.can_submit ||
                                        !senderName.trim() ||
                                        !draft.transfer_date ||
                                        !accepted(draft.proof) ||
                                        !documentsReady ||
                                        !!missingGender
                                    }
                                    onClick={() => void submit()}
                                >
                                    {originalCount
                                        ? 'Simpan pembaruan'
                                        : 'Kirim pendaftaran'}
                                </button>
                            </div>
                            <div
                                ref={submitChallenge}
                                className="empty:hidden"
                            />
                        </Panel>
                    )}
                </div>
            </main>
        </div>
    );
}
