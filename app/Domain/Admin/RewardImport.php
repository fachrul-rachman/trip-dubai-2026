<?php

namespace App\Domain\Admin;

use App\Domain\Registration\AgencyCode;
use App\Domain\Registration\Position;
use App\Domain\Registration\ProgramRules;
use App\Domain\Registration\RegistrationRevision;
use App\Models\Registration;
use App\Models\RegistrationDraft;
use App\Models\RewardEligibility;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @phpstan-type RewardData array{agency_code: string, owner_name: string, position: string, allocation: int}
 * @phpstan-type ImportRow array{number: int, data: RewardData, errors: list<string>}
 * @phpstan-type ReviewedRow array{number: int, data: RewardData, errors: list<string>, status: 'invalid'|'add'|'update'|'same', previous: RewardData|null}
 */
final class RewardImport
{
    /**
     * @param  list<array{number: int, cells: array<string, mixed>, hasFormula: bool}>  $rows
     * @return list<ReviewedRow>
     */
    public function preview(array $rows): array
    {
        $input = array_map($this->normalize(...), $rows);
        $counts = array_count_values(array_map(fn (array $row) => $row['data']['agency_code'], $input));

        foreach ($input as &$row) {
            $code = $row['data']['agency_code'];
            if ($code !== '' && $counts[$code] > 1) {
                $row['errors'][] = 'Kode AZHR muncul lebih dari satu kali di berkas.';
            }
        }
        unset($row);

        return $this->review($input);
    }

    /** @param list<ReviewedRow> $approved */
    public function commit(array $approved, bool $confirmUpdates, int $adminId): int
    {
        $statuses = array_column($approved, 'status');
        if ($approved === [] || in_array('invalid', $statuses, true)) {
            throw new InvalidArgumentException('Perbaiki semua baris bermasalah dan unggah kembali.');
        }

        if (in_array('update', $statuses, true) && ! $confirmUpdates) {
            throw new InvalidArgumentException('Centang persetujuan untuk memperbarui data yang sudah ada.');
        }

        return DB::transaction(function () use ($approved, $adminId): int {
            // Serialize imports, and keep a draft or registration from becoming locked during this commit.
            $this->lockWrites();

            if ($this->review($approved) !== $approved) {
                throw new InvalidArgumentException('Data berubah sejak pratinjau. Unggah ulang untuk meninjau data terbaru.');
            }

            $changed = 0;
            foreach ($approved as $row) {
                if ($row['status'] === 'same') {
                    continue;
                }

                $reward = RewardEligibility::query()->firstOrNew(['agency_code' => $row['data']['agency_code']]);
                $reward->fill($row['data']);
                $fields = array_keys($reward->getDirty());
                $reward->saveOrFail();
                AdminAudit::record($adminId, 'reward.'.$row['status'], 'reward_eligibility', (int) $reward->getKey(), $fields);
                $changed++;
            }

            return $changed;
        }, attempts: 3);
    }

    /** @param array{number: int, cells: array<string, mixed>, hasFormula: bool} $row */
    public function update(RewardEligibility $reward, array $row, string $revision, int $adminId): void
    {
        $normalized = $this->normalize($row);
        if ($normalized['errors'] !== []) {
            throw new InvalidArgumentException($normalized['errors'][0]);
        }

        DB::transaction(function () use ($reward, $normalized, $revision, $adminId): void {
            $this->lockWrites();
            $current = RewardEligibility::query()->whereKey($reward->getKey())->firstOrFail();
            if (! hash_equals(self::revision($current), $revision)) {
                throw new InvalidArgumentException('Data reward sudah berubah. Muat ulang daftar sebelum mengedit kembali.');
            }

            $data = $normalized['data'];
            $previous = self::snapshot($current);
            if ($previous === $data) {
                return;
            }

            if ($this->protectedCodes([$previous['agency_code'], $data['agency_code']]) !== []) {
                if (RegistrationDraft::query()->whereIn('agency_code', [$previous['agency_code'], $data['agency_code']])
                    ->whereNotNull('payment_locked_at')->exists()) {
                    throw new InvalidArgumentException('Selesaikan draf pembayaran yang sudah terkunci sebelum mengedit data reward.');
                }
                $registration = Registration::query()->where('agency_code', $previous['agency_code'])
                    ->where('reward_eligibility_id', $current->getKey())->where('active', true)->lockForUpdate()->first();
                if ($registration === null) {
                    throw new InvalidArgumentException('Kode terhubung ke pendaftaran yang sudah dikirim.');
                }
                if ($data['allocation'] <= max($previous['allocation'], $registration->reward_allocation) || [
                    ...$previous, 'allocation' => $data['allocation'],
                ] !== $data) {
                    throw new InvalidArgumentException('Untuk kode yang sudah terdaftar, hanya penambahan jatah reward yang diizinkan.');
                }
                if ($data['allocation'] > ProgramRules::limit()) {
                    throw new InvalidArgumentException('Jatah reward melebihi batas jumlah peserta.');
                }
                RegistrationRevision::increaseRewardAllocation($registration, $data['allocation'], $adminId);
            }
            if ($previous['agency_code'] !== $data['agency_code'] && RewardEligibility::query()->where('agency_code', $data['agency_code'])->exists()) {
                throw new InvalidArgumentException('Kode AZHR ini sudah terdaftar di Data Reward.');
            }

            $current->fill($data);
            $fields = array_keys($current->getDirty());
            $current->saveOrFail();
            AdminAudit::record($adminId, 'reward.update', 'reward_eligibility', (int) $current->getKey(), $fields);
        }, attempts: 3);
    }

    public static function revision(RewardEligibility $reward): string
    {
        return hash('sha256', serialize(self::snapshot($reward)));
    }

    /** @return RewardData */
    private static function snapshot(RewardEligibility $reward): array
    {
        return [
            'agency_code' => $reward->agency_code,
            'owner_name' => $reward->owner_name,
            'position' => $reward->position->value,
            'allocation' => $reward->allocation,
        ];
    }

    private function lockWrites(): void
    {
        DB::statement('LOCK TABLE reward_eligibilities IN SHARE ROW EXCLUSIVE MODE');
        DB::statement('LOCK TABLE registration_drafts, registrations IN SHARE MODE');
    }

    /** @param list<string> $codes
     * @return array<string, true>
     */
    private function protectedCodes(array $codes): array
    {
        $locked = DB::table('registration_drafts')->whereIn('agency_code', $codes)
            ->whereNotNull('payment_locked_at')->pluck('agency_code')->all();
        $submitted = DB::table('registrations')->whereIn('agency_code', $codes)->pluck('agency_code')->all();

        return array_fill_keys([...$locked, ...$submitted], true);
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return list<ReviewedRow>
     */
    private function review(array $rows): array
    {
        $codes = array_values(array_unique(array_filter(array_map(fn (array $row) => $row['data']['agency_code'], $rows))));
        $rewards = RewardEligibility::query()->whereIn('agency_code', $codes)->get()->keyBy('agency_code');
        $protected = $this->protectedCodes($codes);

        $reviewed = [];
        foreach ($rows as $row) {
            $data = $row['data'];
            $code = $data['agency_code'];
            $current = $rewards->get($code);
            $previous = $current === null ? null : self::snapshot($current);

            if ($previous !== $data && isset($protected[$code])) {
                $row['errors'][] = 'Kode terhubung ke draf pembayaran atau pendaftaran yang sudah dikirim.';
            }

            $reviewed[] = [
                'number' => $row['number'],
                'data' => $data,
                'errors' => $row['errors'],
                'status' => match (true) {
                    $row['errors'] !== [] => 'invalid',
                    $previous === null => 'add',
                    $previous === $data => 'same',
                    default => 'update',
                },
                'previous' => $previous,
            ];
        }

        return $reviewed;
    }

    /**
     * @param  array{number: int, cells: array<string, mixed>, hasFormula: bool}  $row
     * @return ImportRow
     */
    private function normalize(array $row): array
    {
        $cells = $row['cells'];
        $errors = [];
        $code = '';

        try {
            $code = AgencyCode::fromFullCode(is_string($cells['A']) ? $cells['A'] : '');
        } catch (InvalidArgumentException) {
            $errors[] = 'Isi kode lengkap dengan awalan AZHR diikuti angka. Sertakan nol di depan.';
        }

        $name = is_string($cells['B']) ? trim($cells['B']) : '';
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            $errors[] = 'Isi nama pemilik yang valid, maksimal 255 karakter.';
        }

        $position = is_string($cells['C']) ? strtoupper(trim($cells['C'])) : '';
        if (Position::tryFrom($position) === null) {
            $errors[] = 'Pilih posisi MP, MD, RD, atau BDD.';
        }

        $allocation = $cells['D'];
        if (is_string($allocation)) {
            $allocation = trim($allocation);
            $allocation = ctype_digit($allocation) ? (int) $allocation : null;
        } elseif (is_float($allocation) && $allocation >= 1 && $allocation <= 2_147_483_647 && floor($allocation) === $allocation) {
            $allocation = (int) $allocation;
        }
        if (! is_int($allocation) || $allocation < 1 || $allocation > 2_147_483_647) {
            $errors[] = 'Isi jatah reward dengan bilangan bulat positif.';
            $allocation = 0;
        }

        if ($row['hasFormula']) {
            $errors[] = 'Ganti rumus dengan nilai biasa sebelum mengunggah berkas.';
        }

        return [
            'number' => $row['number'],
            'data' => [
                'agency_code' => $code,
                'owner_name' => mb_substr($name, 0, 255),
                'position' => mb_substr($position, 0, 3),
                'allocation' => $allocation,
            ],
            'errors' => $errors,
        ];
    }
}
