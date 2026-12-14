<?php

namespace App\Jobs;

use App\Domain\Registration\DocumentStorage;
use App\Domain\Registration\Screening;
use App\Models\TripDocument;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ScreenTripDocument implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public int $uniqueFor = 1200;

    public function __construct(public int $documentId, public int $version)
    {
        $this->onQueue('trip-documents');
    }

    public function uniqueId(): string
    {
        return $this->documentId.':'.$this->version;
    }

    public function handle(Screening $screening): void
    {
        $document = TripDocument::query()->find($this->documentId);
        if ($document === null || $document->version !== $this->version || ! in_array($document->ai_status, ['pending', 'processing'], true)) {
            return;
        }

        $expected = Screening::expected($document);
        if ($expected === null) {
            return;
        }

        if (! Screening::automaticEnabled()) {
            $this->finish('manual_review', 'provider_disabled', Screening::MANUAL_MESSAGE, null);

            return;
        }

        if ($this->scope()->update(['ai_status' => 'processing', 'correction_message' => null]) === 0) {
            return;
        }

        $key = config()->string('trip.openai_key');
        $model = config()->string('trip.openai_model');

        try {
            $contents = DocumentStorage::diskForObject($document->object_key)->get($document->object_key);
            if ($contents === null) {
                $this->finish('manual_review', 'storage_unavailable', 'Dokumen akan diperiksa panitia.', $model);

                return;
            }

            [$status, $reason, $message] = $screening->compare($document->type, $screening->extract($contents, $key, $model), $expected);
            $this->finish($status, $reason, $message, $model);
        } catch (Throwable) {
            if ($this->attempts() < $this->tries && $this->job !== null) {
                $this->release(10 * $this->attempts());
            } else {
                $this->finish('manual_review', 'provider_unavailable', 'Dokumen akan diperiksa panitia.', $model);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->finish('manual_review', 'verification_timeout', 'Dokumen akan diperiksa panitia.', config('trip.openai_model'));
    }

    /** @return Builder<TripDocument> */
    private function scope(): Builder
    {
        return TripDocument::query()->whereKey($this->documentId)->where('version', $this->version)->whereIn('ai_status', ['pending', 'processing']);
    }

    private function finish(string $status, string $reason, ?string $message, ?string $model): void
    {
        $this->scope()->update([
            'ai_status' => $status, 'ai_reason' => $reason, 'correction_message' => $message,
            'ai_model' => $model, 'ai_checked_at' => now()->toIso8601String(),
        ]);
    }
}
