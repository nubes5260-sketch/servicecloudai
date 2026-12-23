<?php

use App\Http\Controllers\Api\SaludController;
use App\Http\Controllers\Api\TicketApiController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Middleware\VerificarSuscripcion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| API JSON v1 (prefijo /api). Autenticación con token Bearer de Laravel Sanctum.
| Documentación: docs/API.md
*/
Route::prefix('v1')->name('api.')->group(function () {
    Route::post('/token', [TokenController::class, 'store'])->middleware('throttle:api-login')->name('token.store');
    // Salud agregada (base, caché, IA y Reportes) para el monitoreo externo; sin token
    Route::get('/salud', SaludController::class)->middleware('throttle:60,1')->name('salud');

    Route::middleware(['auth:sanctum', 'throttle:api', VerificarSuscripcion::class])->group(function () {
        Route::delete('/token', [TokenController::class, 'destroy'])->name('token.destroy');
        // También es el endpoint de introspección de tokens para los microservicios de IA y Reportes
        Route::get('/yo', fn (Request $request) => [
            'id' => $request->user()->id,
            'organizacion_id' => $request->user()->organizacion_id,
            'nombre' => $request->user()->nombre,
            'email' => $request->user()->email,
            'rol' => $request->user()->rolPrincipal()?->value,
            'organizacion' => $request->user()->organizacion?->razon_social,
            'plan' => $request->user()->organizacion?->plan?->nombre,
        ])->name('yo');

        Route::get('/tickets', [TicketApiController::class, 'index'])->name('tickets.index');
        Route::post('/tickets', [TicketApiController::class, 'store'])->name('tickets.store');
        Route::get('/tickets/{ticket}', [TicketApiController::class, 'show'])->name('tickets.show');
    });
});
