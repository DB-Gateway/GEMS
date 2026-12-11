<?php

use App\Http\Controllers\PortalAuthController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PortalPasswordController;
use App\Http\Controllers\PortalUserManagementController;
use App\Http\Middleware\ConfirmPortalAdministratorPassword;
use App\Http\Middleware\RequirePortalAccount;
use App\Http\Middleware\RequirePortalAdministrator;
use Illuminate\Support\Facades\Route;

Route::get('/login', [PortalAuthController::class, 'create'])->name('login');
Route::post('/login', [PortalAuthController::class, 'store'])->name('login.store');
Route::get('/login/accounts', [PortalAuthController::class, 'accounts'])->name('login.accounts');
Route::post('/login/accounts', [PortalAuthController::class, 'select'])->name('login.select');
Route::post('/logout', [PortalAuthController::class, 'destroy'])->name('logout');

Route::middleware(RequirePortalAccount::class)->group(function () {
    Route::get('/account/password', [PortalPasswordController::class, 'edit'])->name('password.change');
    Route::post('/account/password', [PortalPasswordController::class, 'update'])->name('password.update');
    Route::get('/', [PortalController::class, 'index'])->name('portal');
    Route::get('/mobile/{slug}/download', [PortalController::class, 'download'])->name('mobile.download');
    Route::get('/mobile/{slug}/open', [PortalController::class, 'openMobile'])->name('mobile.open');
    Route::middleware(RequirePortalAdministrator::class)->prefix('admin')->name('admin.')->group(function () {
        Route::get('/users', [PortalUserManagementController::class, 'index'])->name('users.index');
        Route::middleware(ConfirmPortalAdministratorPassword::class)->group(function () {
            Route::post('/password/confirm', [PortalUserManagementController::class, 'confirmPassword'])->name('password.confirm');
            Route::post('/users/read', [PortalUserManagementController::class, 'read'])->name('users.read');
            Route::post('/users', [PortalUserManagementController::class, 'store'])->name('users.store');
            Route::post('/users/{user}/read', [PortalUserManagementController::class, 'show'])->whereNumber('user')->name('users.show');
            Route::put('/users/{user}', [PortalUserManagementController::class, 'update'])->whereNumber('user')->name('users.update');
            Route::post('/users/{user}/password', [PortalUserManagementController::class, 'password'])->whereNumber('user')->name('users.password');
            Route::delete('/users/{user}', [PortalUserManagementController::class, 'destroy'])->whereNumber('user')->name('users.destroy');
            Route::post('/users/{user}/connections', [PortalUserManagementController::class, 'mapping'])->whereNumber('user')->name('users.mapping');
            Route::delete('/users/{user}/connections/{source}', [PortalUserManagementController::class, 'removeMapping'])->whereNumber('user')->name('users.mapping.destroy');
        });
    });

    foreach (array_keys(config('portal.cards')) as $slug) {
        Route::get('/modules/'.$slug, [PortalController::class, 'launch'])
            ->defaults('slug', $slug)->name('modules.'.$slug);
    }
});
