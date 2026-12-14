<?php

namespace App\Domain\Admin;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Throwable;
use ZipArchive;

final class RewardWorkbook
{
    public const MAX_ROWS = 1000;

    public const MAX_KILOBYTES = 2048;

    private const COLUMNS = ['A' => 'Kode AZHR', 'B' => 'Nama pemilik', 'C' => 'Posisi', 'D' => 'Jatah reward'];

    /** @return list<array{number: int, cells: array<string, mixed>, hasFormula: bool}> */
    public function read(string $path): array
    {
        $this->checkArchive($path);

        $reader = new XlsxReader;
        $reader->setReadDataOnly(true)->setReadEmptyCells(false)->setAllowExternalImages(false);

        try {
            $sheets = $reader->listWorksheetInfo($path);
            if (count($sheets) !== 1 || $sheets[0]['totalRows'] > self::MAX_ROWS + 1 || $sheets[0]['totalColumns'] > 4) {
                throw new InvalidArgumentException('Gunakan satu lembar sesuai templat, maksimal 1.000 baris data.');
            }

            $book = $reader->load($path);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new InvalidArgumentException('Berkas XLSX tidak dapat dibaca. Gunakan templat yang tersedia.');
        }

        try {
            $sheet = $book->getSheet(0);
            foreach (self::COLUMNS as $column => $title) {
                if ($sheet->getCell($column.'1')->getValue() !== $title) {
                    throw new InvalidArgumentException('Judul kolom berbeda dari templat. Unduh templat dan isi mulai baris kedua.');
                }
            }

            $rows = [];
            for ($number = 2; $number <= $sheets[0]['totalRows']; $number++) {
                $cells = [];
                $hasFormula = false;
                foreach (self::COLUMNS as $column => $title) {
                    $cell = $sheet->getCell($column.$number);
                    $value = $cell->getValue();
                    $cells[$column] = $value instanceof RichText ? $value->getPlainText() : $value;
                    $hasFormula = $hasFormula || $cell->getDataType() === DataType::TYPE_FORMULA;
                }

                if (array_filter($cells, fn (mixed $value) => $value !== null && $value !== '') !== []) {
                    $rows[] = ['number' => $number, 'cells' => $cells, 'hasFormula' => $hasFormula];
                }
            }

            if ($rows === []) {
                throw new InvalidArgumentException('Isi paling sedikit satu baris data reward.');
            }

            return $rows;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function writeTemplate(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Data Reward');
        $sheet->freezePane('A2');
        foreach (self::COLUMNS as $column => $title) {
            $sheet->setCellValueExplicit($column.'1', $title, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth($column === 'B' ? 36 : 20);
        }
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);

        try {
            new XlsxWriter($book)->save('php://output');
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function checkArchive(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException('Berkas XLSX tidak dapat dibaca.');
        }

        try {
            $bytes = 0;
            if ($zip->numFiles > 128) {
                throw new InvalidArgumentException('Berkas XLSX terlalu kompleks. Salin data ke templat baru.');
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false || preg_match('~(?:^|/)(?:vbaProject\.bin|activeX|embeddings|externalLinks)(?:/|$)~i', $entry['name']) === 1) {
                    throw new InvalidArgumentException('Gunakan XLSX tanpa makro, berkas tertanam, atau tautan ke buku kerja lain.');
                }

                $bytes += $entry['size'];
                if ($bytes > 8_388_608) {
                    throw new InvalidArgumentException('Isi berkas XLSX terlalu besar. Salin data ke templat baru.');
                }
            }
        } finally {
            $zip->close();
        }
    }
}
