import { Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '@/admin/admin-layout';
import { SuccessNotice } from '@/admin/form-feedback';
import { date, Pagination } from '@/admin/operations';
import type { Page } from '@/admin/operations';

type Export = {
    id: number;
    filename: string;
    expires_at: string;
    revoked_at: string | null;
    available: boolean;
};

export default function ExportAccess({
    page,
    notice,
}: {
    page: Page<Export>;
    notice: string | null;
}) {
    return (
        <AdminLayout title="Akses Excel">
            <Link
                href="/admin/pendaftaran"
                className="admin-button admin-secondary mb-4"
            >
                <ArrowLeft size={18} aria-hidden="true" /> Kembali ke
                pendaftaran
            </Link>
            <SuccessNotice message={notice} />
            <section className="admin-panel">
                <h2 className="text-xl font-semibold">
                    Tautan foto dalam Excel
                </h2>
                <p className="mt-1 text-slate-700">
                    Setiap unduhan memiliki masa akses 90 hari. Cabut akses bila
                    file sudah tidak diperlukan. Tautan foto yang sudah terbuka
                    di Cloudflare dapat tetap berlaku hingga lima menit.
                </p>
                {page.data.length === 0 ? (
                    <p className="mt-4 text-slate-700">
                        Belum ada Excel yang dibagikan.
                    </p>
                ) : (
                    <div
                        className="admin-focus mt-4 overflow-x-auto"
                        role="region"
                        aria-label="Daftar akses Excel"
                        tabIndex={0}
                    >
                        <table className="w-full min-w-[40rem] text-left [&_td]:p-3 [&_th]:p-3">
                            <thead className="bg-sky-50">
                                <tr>
                                    <th scope="col">File Excel</th>
                                    <th scope="col">Akses berakhir</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.data.map((entry) => (
                                    <tr
                                        key={entry.id}
                                        className="border-b border-slate-200"
                                    >
                                        <td className="wrap-anywhere">
                                            {entry.filename}
                                        </td>
                                        <td>{date(entry.expires_at)}</td>
                                        <td>
                                            {entry.available
                                                ? 'Aktif'
                                                : entry.revoked_at
                                                  ? 'Dicabut'
                                                  : 'Kedaluwarsa'}
                                        </td>
                                        <td>
                                            {entry.available && (
                                                <button
                                                    type="button"
                                                    className="admin-button admin-secondary text-red-800"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                'Cabut semua tautan foto dalam Excel ini?',
                                                            )
                                                        ) {
                                                            router.delete(
                                                                `/admin/pendaftaran/akses-excel/${entry.id}`,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    Cabut akses
                                                </button>
                                            )}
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
