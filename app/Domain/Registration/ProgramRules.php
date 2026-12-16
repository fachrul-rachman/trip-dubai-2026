<?php

namespace App\Domain\Registration;

use App\Domain\Admin\AdminPhone;
use App\Models\ProgramSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class ProgramRules
{
    public static function open(ProgramSetting $setting): bool
    {
        $now = now();

        return $setting->opens_at !== null && $setting->closes_at !== null
            && $now->greaterThanOrEqualTo($setting->opens_at) && $now->lessThan($setting->closes_at);
    }

    public static function limit(): int
    {
        return (int) (config('trip.participant_limit') ?: 32);
    }

    public static function supportUrl(?string $contact): ?string
    {
        $contact = trim($contact ?? '');
        if (preg_match('~\A(?:https?://)?wa\.me/([1-9][0-9]{7,14})/?\z~i', $contact, $matches) === 1) {
            return 'https://wa.me/'.$matches[1];
        }

        $phone = AdminPhone::normalize($contact);

        return $phone === null ? null : 'https://wa.me/'.substr($phone, 1);
    }

    public static function code(string $suffix): string
    {
        $pattern = config('trip.agency_suffix') ?: '[0-9]+';

        try {
            $code = AgencyCode::fromSuffix($suffix);
            if (@preg_match('~\A(?:'.str_replace('~', '\\~', (string) $pattern).')\z~D', substr($code, 4)) === 1) {
                return $code;
            }
        } catch (InvalidArgumentException) {
            // Do not expose input or configuration in the public validation response.
        }

        throw ValidationException::withMessages(['suffix' => 'Isi bagian kode setelah AZHR dengan angka. Sertakan nol di depan.']);
    }

    public static function challenge(Request $request, string $action): void
    {
        $secret = config('trip.turnstile_secret_key');
        if (app()->isProduction() && (! $secret || ! config('trip.turnstile_site_key')
            || ! config('trip.participant_limit'))) {
            abort(503, 'Pendaftaran belum dibuka. Hubungi panitia.');
        }

        if (! $secret) {
            return;
        }

        $token = $request->input('challenge');
        if (is_string($token) && $token !== '' && strlen($token) <= 2048) {
            try {
                $result = Http::asForm()->timeout(5)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret, 'response' => $token,
                ]);

                if ($result->json('success') === true && $result->json('action') === $action
                    && $result->json('hostname') === $request->getHost()) {
                    return;
                }
            } catch (Throwable) {
                // The public operation fails closed if verification is unavailable.
            }
        }

        throw ValidationException::withMessages(['challenge' => 'Pemeriksaan keamanan belum berhasil. Coba sekali lagi.']);
    }
}
