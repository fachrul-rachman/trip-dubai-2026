<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ProtectedDraftsController;
use App\Http\Controllers\Admin\RegistrationsController;
use App\Http\Controllers\Admin\RewardController;
use App\Http\Controllers\Admin\SessionController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Registration\CheckoutController;
use App\Http\Controllers\Registration\DocumentController;
use App\Http\Controllers\Registration\DraftController;
use App\Http\Controllers\Registration\TravelDocumentController;
use App\Http\Middleware\PrivateResponse;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'registration/start')->middleware(PrivateResponse::class)->name('home');

Route::get('berkas-travel/{grant}/{document}/{version}', TravelDocumentController::class)
    ->whereNumber(['grant', 'document', 'version'])
    ->middleware([PrivateResponse::class, 'signed:relative', 'throttle:300,1,trip-travel-document'])
    ->name('travel.document');

Route::prefix('daftar')->name('registration.')->middleware(PrivateResponse::class)->group(function (): void {
    Route::inertia('/', 'registration/start')->name('start');
    Route::get('status', [DraftController::class, 'state'])->middleware('throttle:120,1,trip-state')->name('state');
    Route::post('kode', [DraftController::class, 'eligibility'])->middleware('throttle:15,1,trip-code')->name('eligibility');
    Route::post('draf', [DraftController::class, 'create'])->middleware('throttle:10,1,trip-create')->name('draft.create');
    Route::post('perbarui', [DraftController::class, 'amend'])->middleware('throttle:8,1,trip-amend')->name('draft.amend');
    Route::patch('peserta', [DraftController::class, 'participants'])->middleware('throttle:60,1,trip-count');
    Route::patch('peserta/{slot}', [DraftController::class, 'save'])->whereNumber('slot')->middleware('throttle:120,1,trip-save');
    Route::patch('langkah', [DraftController::class, 'navigate'])->middleware('throttle:60,1,trip-step');
    Route::delete('draf', [DraftController::class, 'reset'])->middleware('throttle:10,1,trip-reset');
    Route::get('dokumen/{slot}/{type}', [DocumentController::class, 'show'])->whereNumber('slot')->middleware('throttle:120,1,trip-view');
    Route::post('dokumen/{slot}/{type}', [DocumentController::class, 'upload'])->whereNumber('slot')->middleware('throttle:30,1,trip-upload');
    Route::delete('dokumen/{slot}/{type}', [DocumentController::class, 'remove'])->whereNumber('slot')->middleware('throttle:30,1,trip-remove');
    Route::post('persetujuan', [DocumentController::class, 'consent'])->middleware('throttle:15,1,trip-consent');
    Route::get('ringkasan', [CheckoutController::class, 'summary'])->middleware('throttle:60,1,trip-summary');
    Route::post('pembayaran', [CheckoutController::class, 'lock'])->middleware('throttle:15,1,trip-lock');
    Route::patch('pembayaran/pengirim', [CheckoutController::class, 'saveTransferSender'])->middleware('throttle:60,1,trip-sender');
    Route::patch('pembayaran/tanggal/{proof?}', [CheckoutController::class, 'saveTransferDate'])->whereNumber('proof')->middleware('throttle:60,1,trip-transfer-date');
    Route::post('kirim', [CheckoutController::class, 'submit'])->middleware('throttle:15,1,trip-submit');
    Route::post('baru', [DraftController::class, 'startNew'])->middleware('throttle:10,1,trip-new')->name('new');
    Route::get('pulihkan', [ProtectedDraftsController::class, 'page'])->middleware('throttle:15,1,trip-recover-page')->name('recover.page');
    Route::post('pulihkan', [ProtectedDraftsController::class, 'recover'])->middleware('throttle:8,1,trip-recover')->name('recover.use');
});

Route::prefix('admin')->name('admin.')->middleware(PrivateResponse::class)->group(function (): void {
    Route::middleware('guest:admin')->group(function (): void {
        Route::get('login', [SessionController::class, 'show'])->name('login');
        Route::post('login', [SessionController::class, 'store'])->middleware('throttle:admin-login')->name('login.store');
    });

    Route::middleware('auth:admin')->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::post('logout', [SessionController::class, 'destroy'])->name('logout');
        Route::get('data-reward', [RewardController::class, 'index'])->name('rewards.index');
        Route::post('data-reward', [RewardController::class, 'store'])->name('rewards.store');
        Route::patch('data-reward/{reward}', [RewardController::class, 'update'])->whereNumber('reward')->name('rewards.update');
        Route::get('data-reward/templat', [RewardController::class, 'template'])->name('rewards.template');
        Route::post('data-reward/pratinjau', [RewardController::class, 'preview'])->middleware('throttle:10,1')->name('rewards.preview');
        Route::post('data-reward/simpan', [RewardController::class, 'commit'])->name('rewards.commit');
        Route::get('pengaturan', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('pengaturan', [SettingsController::class, 'update'])->name('settings.update');
        Route::get('pendaftaran', [RegistrationsController::class, 'index'])->name('registrations.index');
        Route::post('pendaftaran/export', [RegistrationsController::class, 'export'])->name('registrations.export');
        Route::get('pendaftaran/akses-excel', [RegistrationsController::class, 'exportAccess'])->name('registrations.export-access');
        Route::delete('pendaftaran/akses-excel/{grant}', [RegistrationsController::class, 'revokeExport'])->whereNumber('grant')->name('registrations.revoke-export');
        Route::prefix('pendaftaran/{registration:reference}')->name('registrations.')->group(function (): void {
            Route::get('/', [RegistrationsController::class, 'show'])->name('show');
            Route::patch('peserta/{slot}', [RegistrationsController::class, 'identity'])->whereNumber('slot')->name('identity');
            Route::get('dokumen/{document}', [RegistrationsController::class, 'document'])->whereNumber('document')->name('document');
            Route::post('dokumen/{document}', [RegistrationsController::class, 'replace'])->whereNumber('document')->name('replace');
            Route::put('dokumen/{document}/pemeriksaan', [RegistrationsController::class, 'checklist'])->whereNumber('document')->name('checklist');
            Route::post('batalkan', [RegistrationsController::class, 'cancel'])->name('cancel');
        });
        Route::get('draft-pembayaran', [ProtectedDraftsController::class, 'index'])->name('payment-drafts.index');
        Route::prefix('draft-pembayaran/{draft}')->whereNumber('draft')->name('payment-drafts.')->group(function (): void {
            Route::get('bukti', [ProtectedDraftsController::class, 'proof'])->name('proof');
            Route::post('pulihkan', [ProtectedDraftsController::class, 'grant'])->name('grant');
            Route::patch('rekening', [ProtectedDraftsController::class, 'hold'])->name('hold');
            Route::delete('/', [ProtectedDraftsController::class, 'remove'])->name('remove');
        });
    });
});
