<?php

namespace App\Http\Controllers;

use App\Models\Cita;
use App\Models\Cliente;
use App\Models\Establecimiento;
use App\Models\Servicio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicoController extends Controller
{
    private function negocio(Request $request): Establecimiento
    {
        return Establecimiento::where('slug', $request->route('slug'))
            ->where('activo', true)
            ->firstOrFail();
    }

    public function mostrar(Request $request)
    {
        $e = $this->negocio($request);

        $servicios = Servicio::where('establecimiento_id', $e->id)
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'descripcion', 'precio_base', 'duracion_estimada_minutos']);

        return response()->json([
            'nombre' => $e->nombre,
            'slug' => $e->slug,
            'descripcion' => $e->descripcion,
            'telefono' => $e->telefono,
            'correo' => $e->correo,
            'direccion' => $e->direccion,
            'horario_atencion' => $e->horario_atencion,
            'servicios' => $servicios,
        ]);
    }

    public function solicitarCita(Request $request)
    {
        $e = $this->negocio($request);

        // Obtener al usuario autenticado mediante Sanctum.
        $usuario = $request->user();

        abort_unless(
            $usuario && $usuario->activo,
            403,
            'La cuenta no está disponible.'
        );

        // Validar los datos de la solicitud.
        $datos = $request->validate([
            'telefono' => ['nullable', 'string', 'max:25'],
            'servicio_id' => ['nullable', 'integer'],
            'fecha_programada' => [
                'required',
                'date',
                'after:now',
                'before:+1 year'
            ],
            'descripcion_problema' => [
                'required',
                'string',
                'max:2000'
            ],
        ]);

        // La identidad procede de la cuenta, no del formulario.
        $identidad = validator([
            'nombre' => $usuario->nombre,
            'correo' => strtolower(trim($usuario->correo)),
        ], [
            'nombre' => ['required', 'string', 'max:120'],
            'correo' => ['required', 'email', 'max:180'],
        ])->validate();

        // Comprobar que el servicio pertenece al establecimiento.
        if (
            !empty($datos['servicio_id']) &&
            !Servicio::where('establecimiento_id', $e->id)
                ->where('activo', true)
                ->whereKey($datos['servicio_id'])
                ->exists()
        ) {
            return response()->json([
                'message' => 'El servicio seleccionado no está disponible'
            ], 422);
        }

        $cita = DB::transaction(function () use (
            $e,
            $datos,
            $usuario,
            $identidad
        ) {
            // Serializar solicitudes concurrentes del mismo usuario.
            DB::table('usuarios')
                ->where('id', $usuario->id)
                ->lockForUpdate()
                ->first();

            // Buscar un cliente vinculado a esta cuenta
            // dentro del establecimiento seleccionado.
            $cliente = Cliente::where(
                    'establecimiento_id',
                    $e->id
                )
                ->where('usuario_id', $usuario->id)
                ->first();

            if (!$cliente) {

                // No apropiarse automáticamente de registros
                // históricos mediante coincidencia de correo.
                $clienteExistente = Cliente::where(
                        'establecimiento_id',
                        $e->id
                    )
                    ->whereRaw(
                        'lower(correo) = ?',
                        [$identidad['correo']]
                    )
                    ->exists();

                abort_if(
                    $clienteExistente,
                    409,
                    'Contacta al taller para vincular tu registro de cliente con tu cuenta.'
                );

                // Crear el cliente vinculado automáticamente.
                $cliente = Cliente::create([
                    'establecimiento_id' => $e->id,
                    'usuario_id' => $usuario->id,
                    'nombre' => $identidad['nombre'],
                    'correo' => $identidad['correo'],
                    'telefono' => $datos['telefono']
                        ?? $usuario->telefono,
                ]);
            }

            // Registrar la cita pendiente.
            return Cita::create([
                'establecimiento_id' => $e->id,
                'cliente_id' => $cliente->id,
                'servicio_id' => $datos['servicio_id'] ?? null,
                'fecha_programada' => $datos['fecha_programada'],
                'descripcion_problema' =>
                    $datos['descripcion_problema'],
                'estado' => 'pendiente',
            ]);
        });

        return response()->json([
            'message' =>
                'Solicitud recibida. El negocio la confirmará pronto.',
            'cita' => [
                'id' => $cita->id,
                'cliente_id' => $cita->cliente_id,
                'fecha_programada' =>
                    $cita->fresh()->fecha_programada,
                'estado' => 'pendiente',
            ],
        ], 201);
    }

    public function establecimientos()
    {
        $establecimientos = \App\Models\Establecimiento::where('activo', true)
            ->get()
            ->map(function ($est) {
                $servicios = \App\Models\Servicio::where('establecimiento_id', $est->id)
                    ->where('activo', true)
                    ->pluck('nombre');

                return [
                    'id' => $est->id,
                    'nombre' => $est->nombre,
                    'slug' => $est->slug,
                    'descripcion' => $est->descripcion,
                    'telefono' => $est->telefono,
                    'correo' => $est->correo,
                    'direccion' => $est->direccion,
                    'activo' => $est->activo,
                    'servicios' => $servicios,
                ];
            });

        return response()->json($establecimientos);
    }
}