import { Head, Link } from '@inertiajs/react';
import {
    ClipboardList,
    CreditCard,
    Gift,
    LayoutDashboard,
    LogOut,
    Menu,
    Settings,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';

const navigation = [
    { label: 'Dashboard', href: '/admin', icon: LayoutDashboard },
    { label: 'Data Reward', href: '/admin/data-reward', icon: Gift },
    { label: 'Pendaftaran', href: '/admin/pendaftaran', icon: ClipboardList },
    {
        label: 'Draft Pembayaran',
        href: '/admin/draft-pembayaran',
        icon: CreditCard,
    },
    { label: 'Pengaturan', href: '/admin/pengaturan', icon: Settings },
];

export default function AdminLayout({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    const [menuOpen, setMenuOpen] = useState(false);

    return (
        <div className="min-h-dvh bg-sky-50/60 text-slate-900 lg:grid lg:grid-cols-[16rem_minmax(0,1fr)]">
            <Head title={title} />
            <a
                className="sr-only focus:not-sr-only focus:absolute focus:z-10 focus:bg-white focus:p-4"
                href="#main-content"
            >
                Langsung ke isi halaman
            </a>
            <aside className="border-b border-sky-200 bg-white lg:sticky lg:top-0 lg:h-dvh lg:overflow-y-auto lg:border-r lg:border-b-0">
                <div className="flex min-h-16 items-center justify-between gap-4 px-4 lg:min-h-20 lg:px-6">
                    <Link
                        href="/admin"
                        className="admin-focus inline-flex min-h-11 items-center rounded text-lg font-bold text-sky-900"
                    >
                        Trip AMG{' '}
                        <span className="ml-2 text-sm font-medium text-slate-600">
                            Admin
                        </span>
                    </Link>
                    <button
                        type="button"
                        className="admin-button admin-secondary lg:hidden"
                        aria-expanded={menuOpen}
                        aria-controls="admin-navigation"
                        onClick={() => setMenuOpen(!menuOpen)}
                    >
                        <Menu size={19} /> Menu
                    </button>
                </div>
                <div
                    className={`${menuOpen ? 'block' : 'hidden'} px-4 pb-4 lg:block lg:pb-0`}
                    id="admin-navigation"
                >
                    <nav aria-label="Menu admin" className="space-y-1">
                        {navigation.map(({ label, href, icon: Icon }) => {
                            const current = title === label;
                            const style =
                                'flex min-h-11 items-center gap-3 rounded-lg px-3 py-2 font-medium';
                            return href ? (
                                <Link
                                    key={label}
                                    href={href}
                                    aria-current={current ? 'page' : undefined}
                                    className={`${style} admin-focus ${current ? 'bg-sky-100 text-sky-950' : 'text-slate-700 hover:bg-slate-100'}`}
                                >
                                    <Icon size={19} /> {label}
                                </Link>
                            ) : (
                                <span
                                    key={label}
                                    className={`${style} text-slate-500`}
                                    aria-disabled="true"
                                >
                                    <Icon size={19} /> {label}{' '}
                                    <span className="sr-only">
                                        belum tersedia
                                    </span>
                                </span>
                            );
                        })}
                    </nav>
                    <div className="mt-5 border-t border-slate-200 pt-3">
                        <Link
                            href="/admin/logout"
                            method="post"
                            as="button"
                            className="admin-button admin-secondary w-full justify-start"
                        >
                            <LogOut size={19} /> Keluar
                        </Link>
                    </div>
                </div>
            </aside>
            <main
                id="main-content"
                className="min-w-0 px-4 py-6 sm:px-7 lg:px-8 lg:py-8"
            >
                <h1 className="mb-6 text-3xl font-bold tracking-tight lg:text-4xl">
                    {title}
                </h1>
                {children}
            </main>
        </div>
    );
}
