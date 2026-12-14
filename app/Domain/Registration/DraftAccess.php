<?php

namespace App\Domain\Registration;

use App\Models\RegistrationDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

final class DraftAccess
{
    public const COOKIE = 'trip_registration';

    public const MISSING = 'Draf tidak tersedia atau sudah berakhir. Jika Anda sudah transfer, hubungi panitia.';

    public static function token(): string
    {
        return Str::random(64);
    }

    public static function cookie(Request $request, string $token): Cookie
    {
        return cookie(self::COOKIE, $token, 60 * 24 * 30, '/', null, $request->isSecure() || app()->isProduction(), true, false, 'lax');
    }

    public static function digest(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && strlen($token) === 64 ? hash('sha256', $token) : null;
    }

    public static function current(Request $request, bool $lock = false): ?RegistrationDraft
    {
        $digest = self::digest($request);
        if ($digest === null) {
            return null;
        }

        $query = RegistrationDraft::query()->where('token_digest', $digest)
            ->where(fn ($query) => $query->where('expires_at', '>', now()->toIso8601String())->orWhereNotNull('payment_locked_at'));

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public static function required(Request $request): RegistrationDraft
    {
        return self::current($request, lock: true) ?? abort(410, self::MISSING);
    }
}
