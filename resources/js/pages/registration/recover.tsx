import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { request } from '@/registration/requests';

export default function Recover() {
    const [token] = useState(() =>
        typeof window === 'undefined' ? '' : window.location.hash.slice(1),
    );
    const [confirmed, setConfirmed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    return (
        <main className="min-h-dvh bg-sky-50 px-5 py-10 text-slate-900 md:px-12">
            <Head title="Pulihkan draf pembayaran" />
            <form
                className="admin-panel max-w-2xl space-y-5"
                onSubmit={(event) => {
                    event.preventDefault();
                    setBusy(true);
                    setError('');
                    void request('pulihkan', 'POST', {
                        confirm: confirmed,
                        token,
                    })
                        .then(() => window.location.replace('/daftar'))
                        .catch((failure: unknown) => {
                            setError(
                                failure instanceof Error
                                    ? failure.message
                                    : 'Tautan pemulihan tidak dapat dipakai.',
                            );
                            setBusy(false);
                        });
                }}
            >
                <h1 className="text-3xl font-bold">Pulihkan draf pembayaran</h1>
                {token ? (
                    <>
                        <p>
                            Setelah dipulihkan, lanjutkan pengisian di browser
                            ini. Jika sudah transfer, jangan transfer lagi.
                        </p>
                        <label className="flex min-h-11 items-center gap-2">
                            <input
                                className="size-5 accent-sky-800"
                                type="checkbox"
                                checked={confirmed}
                                onChange={(event) =>
                                    setConfirmed(event.target.checked)
                                }
                            />{' '}
                            Saya ingin memulihkan draf ini.
                        </label>
                        <button
                            className="admin-button admin-primary"
                            disabled={busy || !confirmed}
                        >
                            Pulihkan draf
                        </button>
                    </>
                ) : (
                    <p>Tautan tidak lengkap. Hubungi panitia untuk bantuan.</p>
                )}
                {error && (
                    <p className="text-red-800" role="alert">
                        {error}
                    </p>
                )}
            </form>
        </main>
    );
}
