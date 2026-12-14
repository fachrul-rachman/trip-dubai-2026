<?php

namespace App\Providers;

use App\Domain\Admin\AdminPhone;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Event::listen(DiagnosingHealth::class, static function (): void {
            DB::selectOne('select 1');
        });

        RateLimiter::for('admin-login', function (Request $request): array {
            $phone = $request->input('phone');
            $normalized = is_string($phone) && strlen($phone) <= 32 ? AdminPhone::normalize($phone) : null;
            $ip = $request->ip() ?? 'unknown';
            $limited = fn (Request $request, array $headers) => redirect()->route('admin.login', [], 303, $headers)
                ->withErrors(['phone' => 'Terlalu banyak percobaan masuk. Coba lagi dalam satu menit.']);

            return [
                Limit::perMinute(20)->by($ip)->response($limited),
                Limit::perMinute(5)->by(hash('sha256', $ip.':'.$normalized))->response($limited),
            ];
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
