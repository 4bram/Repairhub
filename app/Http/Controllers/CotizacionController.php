<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\Seguimiento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CotizacionController extends Controller
{
    private function orden(Request $r, bool $cliente, bool $lock = false): Orden
    {
        abort_unless($r->user()->activo, 403);

        $q = Orden::query();

        if ($cliente) {
            $q->whereHas('cliente', fn ($c) => $c
                ->where('usuario_id', $r->user()->id)
                ->whereColumn(
                    'clientes.establecimiento_id',
                    'ordenes_servicio.establecimiento_id'
                ));
        } else {
            $m = $r->attributes->get('membresia');

            $q->where('establecimiento_id', $m->establecimiento_id);

            if ($m->rol === 'tecnico') {
                $q->where('tecnico_membresia_id', $m->id);
            }
        }

        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->findOrFail($r->route('orden_id'));
    }

    private function ultima(Orden $orden)
    {
        return DB::table('cotizaciones')
            ->where('orden_id', $orden->id)
            ->orderByDesc('version')
            ->first();
    }

    private function respuesta(Orden $orden)
    {
        $c = $this->ultima($orden);

        if ($c) {
            $c->detalles = DB::table('detalles_cotizacion')
                ->where('cotizacion_id', $c->id)
                ->orderBy('id')
                ->get();

            $c->autorizacion = DB::table('autorizaciones')
                ->where('cotizacion_id', $c->id)
                ->first();
        }

        return response()
            ->json(['cotizacion' => $c])
            ->header('Cache-Control', 'private, no-store');
    }

    public function taller(Request $r)
    {
        return $this->respuesta($this->orden($r, false));
    }

    public function cliente(Request $r)
    {
        return $this->respuesta($this->orden($r, true));
    }

    public function enviar(Request $r)
    {
        $d = $r->validate([
            'detalles' => 'required|array|min:1|max:30',
            'detalles.*.concepto' => 'required|string|max:150',
            'detalles.*.tipo' => 'required|in:refaccion,mano_obra,otro',
            'detalles.*.cantidad' => 'required|numeric|min:0.01|max:100|decimal:0,2',
            'detalles.*.precio_unitario' => 'required|numeric|min:0|max:100000|decimal:0,2',
            'impuestos' => 'required|numeric|min:0|max:100000|decimal:0,2',
            'observaciones' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($r, $d) {

            $o = $this->orden($r, false, true);

            abort_unless(
                in_array($o->estado, [
                    'en_diagnostico',
                    'esperando_autorizacion'
                ], true),
                422,
                'La orden no admite cotizaciones en este estado.'
            );

            $prev = $this->ultima($o);

            abort_if(
                $prev &&
                $prev->estado === 'aprobada' &&
                $o->estado === 'esperando_autorizacion',
                422,
                'La cotización ya fue aprobada.'
            );

            // Sustituir cotizaciones anteriores.
            DB::table('cotizaciones')
                ->where('orden_id', $o->id)
                ->whereIn('estado', [
                    'borrador',
                    'enviada',
                    'aprobada'
                ])
                ->update(['estado' => 'sustituida']);

            // 1. Crear la cotización como borrador.
            $id = DB::table('cotizaciones')->insertGetId([
                'orden_id' => $o->id,
                'version' => ($prev->version ?? 0) + 1,
                'estado' => 'borrador',
                'subtotal' => 0,
                'impuestos' => $d['impuestos'],
                'observaciones' => $d['observaciones'] ?? null,
                'enviada_en' => null,
            ]);

            // 2. Insertar los conceptos mientras es borrador.
            // PostgreSQL recalcula el subtotal mediante triggers.
            foreach ($d['detalles'] as $item) {
                DB::table('detalles_cotizacion')->insert([
                    'cotizacion_id' => $id,
                    'concepto' => $item['concepto'],
                    'tipo' => $item['tipo'],
                    'cantidad' => $item['cantidad'],
                    'precio_unitario' => $item['precio_unitario'],
                ]);
            }

            // 3. Publicar la cotización una vez completa.
            DB::table('cotizaciones')
                ->where('id', $id)
                ->update([
                    'estado' => 'enviada',
                    'enviada_en' => now(),
                ]);

            // 4. Actualizar el estado de la orden.
            $o->estado = 'esperando_autorizacion';
            $o->save();

            // 5. Registrar el seguimiento.
            Seguimiento::create([
                'orden_id' => $o->id,
                'usuario_id' => $r->user()->id,
                'estado' => $o->estado,
                'descripcion' => 'Cotización enviada al cliente.',
                'visible_cliente' => true,
            ]);

            return $this->respuesta($o);
        });
    }

    public function decidir(Request $r)
    {
        $d = $r->validate([
            'decision' => 'required|in:aprobada,rechazada',
            'observaciones' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($r, $d) {

            $o = $this->orden($r, true, true);
            $c = $this->ultima($o);

            abort_unless(
                $c &&
                (string) $c->id === (string) $r->route('cotizacion_id'),
                404
            );

            abort_unless(
                $o->estado === 'esperando_autorizacion' &&
                $c->estado === 'enviada',
                409,
                'La cotización ya no está pendiente.'
            );

            abort_if(
                $c->vigencia_hasta &&
                now()->gte(
                    \Illuminate\Support\Carbon::parse($c->vigencia_hasta)
                ),
                409,
                'La cotización venció.'
            );

            DB::table('autorizaciones')->insert([
                'cotizacion_id' => $c->id,
                'cliente_id' => $o->cliente_id,
                'decision' => $d['decision'],
                'medio_verificacion' => 'cuenta',
                'observaciones' => $d['observaciones'] ?? null,
            ]);

            DB::table('cotizaciones')
                ->where('id', $c->id)
                ->update(['estado' => $d['decision']]);

            Seguimiento::create([
                'orden_id' => $o->id,
                'usuario_id' => $r->user()->id,
                'estado' => $o->estado,
                'descripcion' => 'Cotización '.$d['decision'].' por el cliente.',
                'visible_cliente' => true,
            ]);

            return $this->respuesta($o);
        });
    }
}
