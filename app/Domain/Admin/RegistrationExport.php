<?php

namespace App\Domain\Admin;

use App\Domain\Registration\Gender;
use App\Domain\Registration\Trip;
use App\Models\Participant;
use App\Models\Registration;
use App\Models\TripDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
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
    public static function build(array $filters)
    {
        $workbook = new Spreadsheet;
        $registrations = $workbook->getActiveSheet()->setTitle('Pendaftaran');
        $participants = $workbook->createSheet()->setTitle('Peserta');
        self::header($registrations, [
            'Referensi' => 24, 'Kode AZHR' => 18, 'Pemilik' => 30, 'Posisi' => 12, 'Nomor HP' => 22,
            'Total biaya (Rp)' => 22, 'Rekening tujuan' => 42, 'Nama pemilik rekening pengirim' => 36,
            'Bukti transfer' => 20, 'Pemeriksaan bukti' => 24, 'Status' => 16,
        ]);
        self::header($participants, [
            'Referensi' => 24, 'Peserta ke-' => 14, 'Nama peserta' => 30, 'Kategori' => 20, 'Perjalanan' => 20,
            'NIK' => 22, 'Nomor KK' => 22, 'Nomor paspor' => 20, 'Harga (Rp)' => 18, 'Subsidi (Rp)' => 18,
            'Biaya peserta (Rp)' => 22, 'Foto KTP' => 16, 'Foto KK' => 16, 'Foto paspor' => 16, 'Jenis kelamin' => 18,
        ]);

        $registrationRow = $participantRow = 2;
        RegistrationQueries::filter($filters)->chunkById(100, static function (Collection $entries) use (
            $registrations, $participants, &$registrationRow, &$participantRow,
        ): void {
            $people = Participant::query()->whereIn('registration_id', $entries->modelKeys())->orderBy('slot')->get();
            $peopleByRegistration = $people->groupBy('registration_id');
            $identityPhotos = TripDocument::query()->whereIn('participant_id', $people->modelKeys())
                ->whereIn('type', ['ktp', 'kk', 'passport'])->get()->groupBy('participant_id');
            $proofs = TripDocument::query()->whereIn('registration_id', $entries->modelKeys())
                ->where('type', 'transfer_proof')->get()->keyBy('registration_id');
            $reviews = DB::table('document_reviews')->whereIn('document_id', $proofs->modelKeys())->get()->keyBy('document_id');

            foreach ($entries as $entry) {
                $proof = $proofs->get($entry->getKey());
                $review = $proof === null ? null : $reviews->get($proof->getKey());
                self::row($registrations, $registrationRow, [
                    $entry->reference, $entry->agency_code, $entry->owner_name, $entry->position->value,
                    $entry->whatsapp_contact, $entry->payable_total, $entry->bank_account, $entry->transfer_sender_name,
                    null, $proof === null ? null : (
                        $review && $review->checked && (int) $review->document_version === $proof->version ? 'Sudah diperiksa' : 'Belum diperiksa'
                    ), $entry->active ? 'Aktif' : 'Dibatalkan',
                ]);
                self::documentLink($registrations, 'I'.$registrationRow++, $entry, $proof);

                $amounts = array_column($entry->quote['participants'] ?? [], null, 'slot');
                foreach ($peopleByRegistration->get($entry->getKey(), []) as $person) {
                    $cost = $amounts[$person->slot] ?? [];
                    self::row($participants, $participantRow, [
                        $entry->reference, $person->slot, $person->name,
                        $person->category === 'reward' ? 'Reward' : 'Biaya mandiri',
                        match ($person->trip) {
                            Trip::Dubai => 'Dubai',
                            Trip::DubaiUmrah => 'Dubai + Umroh',
                            null => null,
                        },
                        $person->nik, $person->kk_number, $person->passport_number,
                        $cost['full_price'] ?? null, $cost['subsidy'] ?? null, $cost['payable'] ?? null,
                        null, null, null, Gender::tryFrom($person->gender ?? '')?->label(),
                    ]);
                    $photos = $identityPhotos->get($person->getKey());
                    foreach (['L' => 'ktp', 'M' => 'kk', 'N' => 'passport'] as $column => $type) {
                        self::documentLink($participants, $column.$participantRow, $entry, $photos?->firstWhere('type', $type));
                    }
                    $participantRow++;
                }
            }
        });

        $registrations->setAutoFilter('A1:K'.($registrationRow - 1));
        $participants->setAutoFilter('A1:O'.($participantRow - 1));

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

    private static function documentLink(Worksheet $sheet, string $cell, Registration $registration, ?TripDocument $document): void
    {
        if ($document === null) {
            return;
        }

        $sheet->setCellValue($cell, 'Buka foto');
        $path = route('admin.registrations.document', [$registration->reference, $document->getKey()], absolute: false);
        $sheet->getCell($cell)->getHyperlink()->setUrl(rtrim(config('app.url'), '/').$path);
        $sheet->getStyle($cell)->getFont()->setHyperlinkTheme();
    }
}
