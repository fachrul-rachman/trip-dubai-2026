<?php

namespace App\Domain\Registration;

use App\Models\TripDocument;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class DocumentStorage
{
    public static function diskForObject(string $key): FilesystemAdapter
    {
        $disk = DB::table('trip_storage_objects')->where('object_key', $key)->value('disk');

        return Storage::disk($disk ?? 'local');
    }

    public static function store(UploadedFile $file): string
    {
        $diskName = (string) config('trip.document_disk');
        abort_unless($diskName === 's3' || ($diskName === 'local' && ! app()->isProduction()), 503, 'Penyimpanan dokumen belum tersedia.');

        $bytes = $file->getContent();
        $information = @getimagesizefromstring($bytes);
        if ($information === false || ! in_array($information[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $information[0] < 128 || $information[1] < 128 || $information[0] * $information[1] > 12_000_000) {
            throw ValidationException::withMessages(['image' => 'Gunakan foto JPEG, PNG, atau WebP yang jelas dan tidak terlalu besar.']);
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['image' => 'Foto tidak dapat dibuka. Ambil atau pilih foto lain.']);
        }

        if ($information[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file->getPathname());
            $orientation = $exif['Orientation'] ?? 1;
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($image, in_array($orientation, [2, 5, 7], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
            }
            $angle = match ($orientation) {
                3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0
            };
            if ($angle !== 0) {
                $rotated = imagerotate($image, $angle, 0);
                if ($rotated !== false) {
                    $image = $rotated;
                }
            }
        }

        $stream = tmpfile();
        if ($stream === false) {
            abort(503, 'Foto belum dapat disimpan. Coba sekali lagi.');
        }

        $key = 'trip-documents/'.Str::uuid().'.jpg';

        try {
            if (! imagejpeg($image, $stream, 92)) {
                throw ValidationException::withMessages(['image' => 'Foto tidak dapat diproses. Pilih foto lain.']);
            }
            rewind($stream);
            DB::table('trip_storage_objects')->insert(['object_key' => $key, 'disk' => $diskName]);

            try {
                $disk = Storage::disk($diskName);
                if ($disk instanceof AwsS3V3Adapter) {
                    // R2 uses bucket-level access and does not support an object ACL.
                    $disk->getClient()->putObject([
                        'Bucket' => config('filesystems.disks.s3.bucket'),
                        'Key' => $key,
                        'Body' => $stream,
                        'ContentType' => 'image/jpeg',
                        'CacheControl' => 'private, no-store',
                    ]);
                    $saved = true;
                } else {
                    $saved = $disk->put($key, $stream);
                }
            } catch (Throwable) {
                $saved = false;
            }

            abort_unless($saved === true, 503, 'Foto belum dapat disimpan. Coba sekali lagi.');

            return $key;
        } finally {
            fclose($stream);
        }
    }

    public static function view(TripDocument $document): StreamedResponse
    {
        try {
            $stream = self::diskForObject($document->object_key)->readStream($document->object_key);
        } catch (Throwable) {
            $stream = null;
        }
        abort_unless(is_resource($stream), 404, 'Foto tidak tersedia.');

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function travelView(TripDocument $document): Response
    {
        try {
            $disk = self::diskForObject($document->object_key);
            if ($disk instanceof AwsS3V3Adapter) {
                $url = $disk->temporaryUrl($document->object_key, now()->addMinutes(5));

                return redirect()->away($url);
            }
        } catch (Throwable) {
            abort(503, 'Foto belum dapat dibuka. Coba kembali.');
        }

        return self::view($document);
    }
}
