<?php

use Illuminate\Support\Facades\Route;
use Modules\Servers\Linode\Http\Controllers\ShellController;

/*
 * Client web console. The module's routes are loaded standalone through
 * loadRoutesFrom(), so the full client middleware stack and the "client."
 * name prefix are declared here rather than inherited from routes/client.php.
 */
Route::prefix('client')
    ->middleware(['web', 'banned.ip', 'client.permission', 'auth', '2fa', 'throttle:60,1'])
    ->name('client.')
    ->group(function () {
        Route::post('services/{service}/vps/shell', [ShellController::class, 'exec'])
            ->name('services.vps.shell');
    });
