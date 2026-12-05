<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes (v1)
|--------------------------------------------------------------------------
|
| Every route here is versioned. The health surfaces are unauthenticated by
| design: an orchestrator must be able to probe a service before it has any
| credentials, and they expose nothing but status.
|
*/

Route::prefix('v1')->group(function (): void {
    Route::get('/health', [HealthController::class, 'live'])->name('api.v1.health');
    Route::get('/ready', [HealthController::class, 'ready'])->name('api.v1.ready');
    Route::get('/version', [HealthController::class, 'version'])->name('api.v1.version');
});
