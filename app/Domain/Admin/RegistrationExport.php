<?php

namespace App\Domain\Admin;

use App\Domain\Registration\DraftEditor;
use App\Domain\Registration\Gender;
use App\Domain\Registration\Trip;
use App\Models\Participant;
use App\Models\Registration;
use App\Models\RegistrationExportGrant;
use App\Models\TripDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

final class RegistrationExport
{
    /** @param array<string, string|null> $filters
     * @return resource
     */
    public static function build(array $filters, RegistrationExportGrant $grant)
    {
        $workbook = new Spreadsheet;
        $registrations = $workbook->getActiveSheet()->setTitle('Pendaftaran');
        $participants = $workbook->createSheet()->setTitle('Peserta');
        $payments = $workbook->createSheet()->setTitle('Pembayaran');
        self::header($registrations, [
            'Referensi' => 24, 'Kode AZHR' => 18, 'Pemilik' => 30, 'Posisi' => 12, 'Nomor HP' => 22,
            'Total biaya (Rp)' => 22, 'Rekening tujuan' => 42, 'Nama pemilik rekening pengirim' => 36,
            'Bukti transfer awal' => 22, 'Pemeriksaan bukti' => 24, 'Status' => 16,
            'Tautan berlaku sampai (WIB)' => 30,
        ]);
        $participantColumns = [
            'Referensi' => 24, 'Kode AZHR' => 18, 'Peserta ke-' => 14,
            'Nama peserta' => 30, 'Peran peserta' => 18, 'Kategori' => 20, 'Perjalanan' => 20, 'Jenis kelamin' => 18,
            'NIK' => 22, 'Nomor KK' => 22, 'Nomor paspor' => 20, 'Harga (Rp)' => 18, 'Subsidi (Rp)' => 18,
            'Biaya peserta (Rp)' => 22, 'Foto KTP' => 16, 'Foto KK' => 16, 'Foto paspor' => 16,
            'Foto akta kelahiran' => 24, 'Pas foto' => 16,
            'Tautan berlaku sampai (WIB)' => 30,
        ];
        self::header($payments, ['Referensi' => 24, 'Kode AZHR' => 18, 'Nominal (Rp)' => 22,
            'Rekening tujuan' => 30, 'Nama pemilik rekening pengirim' => 36, 'Bukti transfer' => 20,
            'Pemeriksaan bukti' => 24, 'Tautan berlaku sampai (WIB)' => 30, 'Tanggal transfer' => 20]);

        $registrationRow = $participantRow = $paymentRow = 2;
        $firstProofColumn = count($participantColumns) + 1;
        $maxProofs = 1;
        $expiry = $grant->expires_at->setTimezone('Asia/Jakarta')->format('d/m/Y H:i');
        $ids = RegistrationQueries::filter($filters)
            ->orderByRaw("length(ltrim(substring(agency_code from 5), '0'))")
            ->orderByRaw("ltrim(substring(agency_code from 5), '0') COLLATE \"C\"")
            ->orderBy('agency_code')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids->chunk(100) as $chunk) {
            $entries = Registration::query()->whereIn('id', $chunk)->get()->keyBy('id');
            $people = Participant::query()->whereIn('registration_id', $chunk)->orderBy('slot')->get();
            $peopleByRegistration = $people->groupBy('registration_id');
            $identityPhotos = TripDocument::query()->whereIn('participant_id', $people->modelKeys())
                ->whereIn('type', DraftEditor::TYPES)->get()->groupBy('participant_id');
            $proofs = TripDocument::query()->whereIn('registration_id', $entries->modelKeys())
                ->where('type', 'transfer_proof')->orderBy('id')->get();
            $proofsByRegistration = $proofs->groupBy('registration_id');
            $reviews = DB::table('document_reviews')->whereIn('document_id', $proofs->modelKeys())->get()->keyBy('document_id');

            foreach ($chunk as $id) {
                $entry = $entries->get($id);
                if ($entry === null) {
                    continue;
                }
                $entryProofs = $proofsByRegistration->get($entry->getKey(), collect())->values();
                $maxProofs = max($maxProofs, $entryProofs->count());
                $proof = $entryProofs->first();
                $allReviewed = $entryProofs->every(function (TripDocument $paymentProof) use ($reviews): bool {
                    $review = $reviews->get($paymentProof->getKey());

                    return $review && $review->checked && (int) $review->document_version === $paymentProof->version;
                });
                self::row($registrations, $registrationRow, [
                    $entry->reference, $entry->agency_code, $entry->owner_name, $entry->position->value,
                    $entry->whatsapp_contact, $entry->payable_total, $entry->bank_account, $entry->transfer_sender_name,
                    null, $proof === null ? null : (
                        $allReviewed ? 'Sudah diperiksa' : 'Belum diperiksa'
                    ), $entry->active ? 'Aktif' : 'Dibatalkan', $expiry,
                ]);
                self::documentLink($registrations, 'I'.$registrationRow++, $grant, $proof);

                foreach ($entryProofs as $paymentProof) {
                    $paymentReview = $reviews->get($paymentProof->getKey());
                    self::row($payments, $paymentRow, [$entry->reference, $entry->agency_code,
                        $paymentProof->payment_amount ?? $entry->payable_total, $paymentProof->payment_account ?? $entry->bank_account,
                        $paymentProof->payment_sender ?? $entry->transfer_sender_name, null,
                        $paymentReview && $paymentReview->checked && (int) $paymentReview->document_version === $paymentProof->version ? 'Sudah diperiksa' : 'Belum diperiksa', $expiry,
                        $paymentProof->transfer_date]);
                    self::documentLink($payments, 'F'.$paymentRow++, $grant, $paymentProof);
                }

                $amounts = array_column($entry->quote['participants'] ?? [], null, 'slot');
                foreach ($peopleByRegistration->get($entry->getKey(), []) as $person) {
                    $cost = $amounts[$person->slot] ?? [];
                    self::row($participants, $participantRow, [
                        $entry->reference, $entry->agency_code, $person->slot, $person->name,
                        $person->slot === 1 ? 'Utama' : 'Pendamping',
                        $person->category === 'reward' ? 'Reward' : 'Biaya mandiri',
                        match ($person->trip) {
                            Trip::Dubai => 'Dubai',
                            Trip::DubaiUmrah => 'Dubai + Umroh',
                            null => null,
                        },
                        Gender::tryFrom($person->gender ?? '')?->label(),
                        $person->nik, $person->kk_number, $person->passport_number,
                        $cost['full_price'] ?? null, $cost['subsidy'] ?? null, $cost['payable'] ?? null,
                        null, null, null, null, null, $expiry,
                    ]);
                    $photos = $identityPhotos->get($person->getKey());
                    foreach (['O' => 'ktp', 'P' => 'kk', 'Q' => 'passport', 'R' => 'birth_certificate', 'S' => 'portrait'] as $column => $type) {
                        self::documentLink($participants, $column.$participantRow, $grant, $photos?->firstWhere('type', $type));
                    }
                    foreach ($entryProofs as $index => $paymentProof) {
                        $column = Coordinate::stringFromColumnIndex($firstProofColumn + $index);
                        self::documentLink($participants, $column.$participantRow, $grant, $paymentProof);
                    }
                    $participantRow++;
                }
            }
        }

        for ($index = 0; $index < $maxProofs; $index++) {
            $participantColumns[$index === 0 ? 'Bukti transfer' : 'Bukti transfer tambahan '.$index] = 28;
        }
        self::header($participants, $participantColumns);

        $registrations->setAutoFilter('A1:L'.($registrationRow - 1));
        $participants->setAutoFilter('A1:'.$participants->getHighestColumn().($participantRow - 1));
        $payments->setAutoFilter('A1:I'.($paymentRow - 1));

        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not open a temporary file for XLSX export.');
        }
        try {
            (new Xlsx($workbook))->save($file);
            rewind($file);

            return $file;
        } catch (Throwable $exception) {
            fclose($file);
            throw $exception;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    /** @param array<string, int> $columns */
    private static function header(Worksheet $sheet, array $columns): void
    {
        self::row($sheet, 1, array_keys($columns));
        foreach (array_values($columns) as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
    }

    /** @param list<int|string|null> $values */
    private static function row(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            if ($value !== null) {
                $sheet->setCellValueExplicit([$index + 1, $row], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
    }

    private static function documentLink(Worksheet $sheet, string $cell, RegistrationExportGrant $grant, ?TripDocument $document): void
    {
        if ($document === null) {
            return;
        }

        $sheet->setCellValue($cell, 'Buka foto');
        $path = URL::temporarySignedRoute('travel.document', $grant->expires_at, [
            'grant' => $grant->getKey(), 'document' => $document->getKey(), 'version' => $document->version,
        ], absolute: false);
        $sheet->getCell($cell)->getHyperlink()->setUrl(rtrim(config('app.url'), '/').$path);
        $sheet->getStyle($cell)->getFont()->setHyperlinkTheme();
    }
}
