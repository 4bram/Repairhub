<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PortalClienteController;

Route::middleware('auth:sanctum')
    ->prefix('portal')
    ->group(function () {

        Route::get('/ordenes/{orden_id}/cotizacion', [\App\Http\Controllers\CotizacionController::class, 'cliente'])->whereNumber('orden_id');
        Route::post('/ordenes/{orden_id}/cotizaciones/{cotizacion_id}/decision', [\App\Http\Controllers\CotizacionController::class, 'decidir'])->whereNumber(['orden_id','cotizacion_id'])->middleware('throttle:15,1');

        // Listar órdenes propias.
        Route::get(
            '/ordenes',
            [PortalClienteController::class, 'index']
        );

        // Consulta exacta por folio, siempre limitada a las órdenes propias.
        Route::get('/ordenes/folio/{folio}', [PortalClienteController::class, 'porFolio'])
            ->where('folio', '[A-Za-z0-9-]{1,80}')->middleware('throttle:30,1');

        // Consultar una orden propia.
        Route::get(
            '/ordenes/{orden_id}',
            [PortalClienteController::class, 'show']
        )->whereNumber('orden_id');

        // Historial visible de la orden.
        Route::get(
            '/ordenes/{orden_id}/seguimientos',
            [PortalClienteController::class, 'seguimientos']
        )->whereNumber('orden_id');

        // Evidencias visibles.
        Route::get(
            '/ordenes/{orden_id}/evidencias',
            [PortalClienteController::class, 'evidencias']
        )->whereNumber('orden_id');

        // Descargar una evidencia autorizada.
        Route::get(
            '/ordenes/{orden_id}/evidencias/{evidencia_id}/archivo',
            [PortalClienteController::class, 'archivo']
        )->whereNumber([
            'orden_id',
            'evidencia_id',
        ]);

    });