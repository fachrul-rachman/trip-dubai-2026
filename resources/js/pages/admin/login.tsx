import { Head, useForm } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import { FieldError } from '@/admin/form-feedback';

export default function Login() {
    const form = useForm({ phone: '', password: '' });

    return (
        <div className="grid min-h-dvh bg-sky-50/70 text-slate-900 lg:grid-cols-2">
            <Head title="Masuk Admin" />
            <header className="flex items-end border-b border-sky-200 bg-sky-100 px-6 py-10 sm:px-10 lg:items-center lg:border-r lg:border-b-0 lg:px-16">
                <div>
                    <p className="text-lg font-bold text-sky-900">Trip AMG</p>
                    <p className="mt-2 text-3xl font-bold tracking-tight sm:text-4xl lg:text-5xl">
                        Dubai &amp; Umroh
                    </p>
                </div>
            </header>
            <main className="flex items-start px-6 py-10 sm:px-10 lg:items-center lg:px-16">
                <form
                    className="w-full max-w-md"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post('/admin/login', {
                            onFinish: () => form.reset('password'),
                        });
                    }}
                >
                    <h1 className="text-3xl font-bold tracking-tight">
                        Masuk sebagai admin
                    </h1>
                    <div className="mt-7">
                        <label htmlFor="phone" className="admin-label">
                            Nomor HP
                        </label>
                        <input
                            id="phone"
                            name="phone"
                            type="tel"
                            autoComplete="username"
                            required
                            maxLength={32}
                            className="admin-input"
                            value={form.data.phone}
                            onChange={(event) =>
                                form.setData('phone', event.target.value)
                            }
                            aria-invalid={!!form.errors.phone}
                            aria-describedby={
                                form.errors.phone ? 'phone-error' : undefined
                            }
                        />
                        <FieldError name="phone" message={form.errors.phone} />
                    </div>
                    <div className="mt-5">
                        <label htmlFor="password" className="admin-label">
                            Kata sandi
                        </label>
                        <input
                            id="password"
                            name="password"
                            type="password"
                            autoComplete="current-password"
                            required
                            maxLength={72}
                            className="admin-input"
                            value={form.data.password}
                            onChange={(event) =>
                                form.setData('password', event.target.value)
                            }
                            aria-invalid={!!form.errors.password}
                            aria-describedby={
                                form.errors.password
                                    ? 'password-error'
                                    : undefined
                            }
                        />
                        <FieldError
                            name="password"
                            message={form.errors.password}
                        />
                    </div>
                    <button
                        className="admin-button admin-primary mt-7 w-full"
                        disabled={form.processing}
                    >
                        <LogIn size={19} />{' '}
                        {form.processing ? 'Sedang masuk…' : 'Masuk'}
                    </button>
                </form>
            </main>
        </div>
    );
}
