import { Link, router } from '@inertiajs/react';
import AdminLayout from '@/admin/admin-layout';
import { money, positions, trip } from '@/admin/operations';

type Metrics = {
    eligible: number;
    registered: number;
    unregistered: number;
    allocated: number;
    reported: number;
    manual: number;
};
type Row = { category: string; trip: string; total: number };

export default function Dashboard({
    totals,
    breakdown,
    position,
}: {
    totals: Metrics;
    breakdown: Row[];
    position: string | null;
}) {
    const filters = position ? `position=${position}&` : '';
    const filtered = (query: string) =>
        `/admin/pendaftaran?${filters}state=active${query ? `&${query}` : ''}`;
    const count = (type: string, category: string) =>
        breakdown.find(
            (item) => item.trip === type && item.category === category,
        )?.total ?? 0;
    const metrics = [
        {
            label: 'Agency penerima reward',
            value: totals.eligible,
            href: `/admin/data-reward?${filters}`,
        },
        {
            label: 'Agency reward sudah mendaftar',
            value: totals.registered,
            href: `/admin/data-reward?${filters}registered=yes`,
        },
        {
            label: 'Agency reward belum mendaftar',
            value: totals.unregistered,
            href: `/admin/data-reward?${filters}registered=no`,
        },
        { label: 'Jatah reward', value: totals.allocated },
        {
            label: 'Total biaya pendaftaran',
            value: money(totals.reported),
            href: filtered(''),
        },
        {
            label: 'Bukti transfer menunggu pemeriksaan',
            value: totals.manual,
            href: filtered('documents=manual_review'),
        },
    ];
    return (
        <AdminLayout title="Dashboard">
            <label className="admin-label max-w-56">
                Posisi
                <select
                    className="admin-input mt-2"
                    value={position ?? ''}
                    onChange={(event) =>
                        router.get(
                            '/admin',
                            { position: event.target.value },
                            { preserveScroll: true },
                        )
                    }
                >
                    <option value="">Semua posisi</option>
                    {positions.map((item) => (
                        <option key={item}>{item}</option>
                    ))}
                </select>
            </label>
            <dl className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {metrics.map(({ label, value, href }) => (
                    <div className="admin-panel" key={label}>
                        <dt className="text-slate-700">
                            {href ? (
                                <Link
                                    className="admin-focus font-medium text-sky-900 underline"
                                    href={href}
                                >
                                    {label}
                                </Link>
                            ) : (
                                label
                            )}
                        </dt>
                        <dd className="mt-2 text-2xl font-bold tabular-nums">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
            <section
                className="admin-panel mt-5"
                aria-labelledby="breakdown-title"
            >
                <h2 className="text-xl font-semibold" id="breakdown-title">
                    Peserta aktif menurut perjalanan
                </h2>
                <div
                    className="admin-focus mt-4 overflow-x-auto"
                    role="region"
                    aria-label="Tabel jumlah peserta"
                    tabIndex={0}
                >
                    <table className="w-full min-w-[27rem] text-left [&_td]:p-3 [&_th]:p-3">
                        <thead className="bg-sky-50">
                            <tr>
                                <th scope="col">Perjalanan</th>
                                <th scope="col">Reward</th>
                                <th scope="col">Biaya mandiri</th>
                                <th scope="col">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            {['dubai', 'dubai_umrah'].map((type) => (
                                <tr
                                    key={type}
                                    className="border-b border-slate-200"
                                >
                                    <th scope="row">{trip(type)}</th>
                                    {['reward', 'self_funded'].map((item) => (
                                        <td key={item}>
                                            <Link
                                                className="admin-focus inline-flex min-h-11 items-center font-semibold text-sky-900 underline"
                                                href={filtered(
                                                    `trip=${type}&category=${item}`,
                                                )}
                                            >
                                                {count(type, item)}
                                            </Link>
                                        </td>
                                    ))}
                                    <td>
                                        {count(type, 'reward') +
                                            count(type, 'self_funded')}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="font-semibold">
                                <th scope="row">Jumlah</th>
                                {['reward', 'self_funded'].map((item) => (
                                    <td key={item}>
                                        {count('dubai', item) +
                                            count('dubai_umrah', item)}
                                    </td>
                                ))}
                                <td>
                                    {breakdown.reduce(
                                        (total, row) =>
                                            total + Number(row.total),
                                        0,
                                    )}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </AdminLayout>
    );
}
