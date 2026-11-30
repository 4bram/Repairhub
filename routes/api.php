<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EstablecimientoController;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\PublicoController;
use App\Http\Controllers\EquipoController;

Route::post(
    '/auth/google/exchange',
    [OAuthController::class, 'intercambiarCodigo']
)->middleware('throttle:10,1');

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/ping', fn () => response()->json(['ok' => true]));

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/registro', [AuthController::class, 'registro'])->middleware('throttle:5,1');
Route::get(
    '/public/establecimientos',
    [PublicoController::class, 'establecimientos']
);
Route::prefix('publico/{slug}')
    ->where(['slug' => '[a-z0-9]+(-[a-z0-9]+)*'])
    ->group(function () {
        Route::get('/', [PublicoController::class, 'mostrar']);
        Route::post('/citas', [
            PublicoController::class,
            'solicitarCita'
        ])->middleware([
            'auth:sanctum',
            'throttle:5,1'
        ]);
    });
    
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/establecimientos', [EstablecimientoController::class, 'index']);
    Route::post('/establecimientos', [EstablecimientoController::class, 'store']);
    Route::delete('/establecimientos/{id}', [EstablecimientoController::class, 'destroy']);

    Route::prefix('establecimientos/{establecimiento_id}')
    ->where(['establecimiento_id' => '[0-9]+'])
    ->group(function () {
        Route::get('/', [EstablecimientoController::class, 'show'])->middleware('membresia');
        Route::put('/', [EstablecimientoController::class, 'update'])->middleware('membresia:administrador');
    });

    Route::get('/categorias-equipos', [EquipoController::class, 'categorias']);

    Route::prefix('establecimientos/{establecimiento_id}')
        ->where(['establecimiento_id' => '[0-9]+'])
        ->group(base_path('routes/negocio.php'));
});
// Portal del cliente
require __DIR__ . '/portal.php';