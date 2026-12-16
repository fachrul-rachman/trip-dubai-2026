<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => route('admin.login'));
        $middleware->redirectUsersTo(fn (Request $request) => route('admin.dashboard'));
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['nik', 'kk_number', 'passport_number', 'gender', 'name', 'phone', 'bank_account', 'transfer_sender_name', 'contact', 'token', 'challenge', 'preview_token']);
        $exceptions->report(function (QueryException $exception): bool {
            Log::error('A database operation failed.', ['sqlstate' => (string) $exception->getCode()]);

            return false;
        });
        $exceptions->render(function (QueryException $exception, Request $request) {
            if ($request->is('admin', 'admin/*', 'daftar', 'daftar/*')) {
                $message = 'Layanan sedang tidak tersedia. Coba lagi atau hubungi panitia.';

                return $request->expectsJson() ? response()->json(['message' => $message], 503) : response($message, 503);
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
