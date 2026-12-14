import { Head, Link } from '@inertiajs/react';

export default function Privacy() {
    return (
        <main className="min-h-dvh bg-sky-50 px-5 py-10 text-slate-900 md:px-12">
            <Head title="Privasi pendaftaran" />
            <div className="max-w-3xl space-y-5">
                <h1 className="text-3xl font-bold">Privasi pendaftaran</h1>
                <p>
                    Data peserta digunakan agar panitia dapat menyiapkan
                    perjalanan dan memeriksa kelengkapan pendaftaran. Panitia
                    dapat melihat dokumen identitas dan bukti transfer yang Anda
                    unggah.
                </p>
                <p>
                    Setelah Anda menyetujui pemeriksaan, sistem dapat mengirim
                    foto dokumen ke penyedia pemeriksaan. Hasil pemeriksaan
                    membantu panitia memeriksa kecocokan isian dengan foto.
                </p>
                <p>
                    Draf biasa tersimpan 24 jam. Jika rekening pembayaran sudah
                    ditampilkan, panitia dapat membantu memulihkan draf setelah
                    pemeriksaan identitas.
                </p>
                <p>
                    Hubungi panitia jika Anda ingin menanyakan penggunaan data
                    atau memperbaiki isian setelah pengiriman.
                </p>
                <Link href="/daftar" className="admin-button admin-primary">
                    Kembali ke pendaftaran
                </Link>
            </div>
        </main>
    );
}
