import { Link } from '@inertiajs/react';
import { FieldError } from './form-feedback';

export const positions = ['MP', 'MD', 'RD', 'BDD'];
export const money = (amount: number) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(amount);
export const date = (value: string | null) =>
    value
        ? new Intl.DateTimeFormat('id-ID', {
              dateStyle: 'medium',
              timeStyle: 'short',
              timeZone: 'Asia/Jakarta',
          }).format(new Date(value)) + ' WIB'
        : '—';
export const trip = (value: string | null) =>
    value === 'dubai_umrah'
        ? 'Dubai + Umroh'
        : value === 'dubai'
          ? 'Dubai'
          : '—';
export const category = (value: string) =>
    value === 'reward' ? 'Reward' : 'Biaya mandiri';
export const docStatus = (value: string | null) =>
    ({
        valid: 'Data sesuai',
        invalid: 'Perlu koreksi',
        manual_review: 'Perlu diperiksa panitia',
        processing: 'Sedang diperiksa',
        pending: 'Menunggu pemeriksaan',
    })[value ?? ''] ?? 'Belum ada';

export type Page<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export function Pagination({ page }: { page: Page<unknown> }) {
    if (page.last_page < 2) return null;
    return (
        <nav
            className="mt-4 flex flex-wrap items-center gap-3"
            aria-label="Pindah halaman"
        >
            {page.prev_page_url && (
                <Link
                    className="admin-button admin-secondary"
                    href={page.prev_page_url}
                >
                    Sebelumnya
                </Link>
            )}
            <p>
                Halaman {page.current_page} dari {page.last_page}
            </p>
            {page.next_page_url && (
                <Link
                    className="admin-button admin-secondary"
                    href={page.next_page_url}
                >
                    Berikutnya
                </Link>
            )}
        </nav>
    );
}

export function FormErrors({
    errors,
}: {
    errors: Record<string, string | undefined>;
}) {
    return (
        <>
            {Object.entries(errors).map(([key, text]) => (
                <FieldError key={key} name={key} message={text} />
            ))}
        </>
    );
}
