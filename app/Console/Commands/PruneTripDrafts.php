<?php

namespace App\Console\Commands;

use App\Domain\Registration\DraftEditor;
use App\Models\RegistrationDraft;
use App\Models\TripDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PruneTripDrafts extends Command
{
    protected $signature = 'trip:prune-drafts';

    protected $description = 'Remove expired ordinary trip drafts and unreferenced private uploads';

    public function handle(): int
    {
        RegistrationDraft::query()->whereNull('payment_locked_at')->where('expires_at', '<=', now()->toIso8601String())
            ->eachById(function (RegistrationDraft $candidate): void {
                DB::transaction(function () use ($candidate): void {
                    $draft = RegistrationDraft::query()->whereKey($candidate->getKey())->lockForUpdate()->first();
                    if ($draft === null || $draft->payment_locked_at !== null || $draft->expires_at->isFuture()) {
                        return;
                    }

                    TripDocument::query()->whereIn('participant_id', DraftEditor::slots($draft)->pluck('id'))->delete();
                    $draft->deleteOrFail();
                });
            });

        DB::table('payment_draft_recoveries')->where('expires_at', '<=', now()->toIso8601String())->delete();
        $failed = false;
        DB::table('trip_storage_objects')->where('created_at', '<', now()->subHours(2)->toIso8601String())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('documents')->whereColumn('documents.object_key', 'trip_storage_objects.object_key'))
            ->chunkById(100, function ($objects) use (&$failed): void {
                foreach ($objects as $object) {
                    $failed = ! $this->pruneObject($object->object_key) || $failed;
                }
            }, 'object_key');

        if ($failed) {
            $this->warn('Some uploads were not removed and will be retried.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function pruneObject(string $key): bool
    {
        return DB::transaction(function () use ($key): bool {
            $object = DB::table('trip_storage_objects')->where('object_key', $key)->lockForUpdate()->first();
            if ($object === null || TripDocument::query()->where('object_key', $key)->exists()) {
                return true;
            }

            try {
                if (! Storage::disk($object->disk)->delete($key)) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }

            DB::table('trip_storage_objects')->where('object_key', $key)->delete();

            return true;
        });
    }
}
