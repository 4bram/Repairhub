<?php

namespace App\Services;

use App\Models\Orden;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class NotificacionService
{
    public function enviarFolio(Orden $orden): string
    {
        try {
            // Solo notificar a la cuenta vinculada a la orden.
            $cliente = $orden->cliente;
            $usuario = $cliente?->usuario;
            if (!$cliente || (int) $cliente->establecimiento_id !== (int) $orden->establecimiento_id
                || !$usuario || !$usuario->activo || !filter_var($usuario->correo, FILTER_VALIDATE_EMAIL)) {
                return 'sin_destinatario';
            }

            $key = config('services.brevo.key');
            $sender = config('services.brevo.sender');
            $frontend = rtrim((string) config('app.frontend_url'), '/');
            if (!$key || !filter_var($sender, FILTER_VALIDATE_EMAIL) || !filter_var($frontend, FILTER_VALIDATE_URL)) {
                return 'no_configurado';
            }

            $enlace = $frontend . '/seguimiento/' . rawurlencode($orden->folio);
            $respuesta = Http::acceptJson()->withHeaders(['api-key' => $key])
                ->connectTimeout(4)->timeout(10)
                ->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => ['name' => config('services.brevo.name', 'RepairHub'), 'email' => $sender],
                    'to' => [['email' => $usuario->correo]],
                    'subject' => 'RepairHub: tu folio de reparación',
                    'textContent' => "Tu orden de servicio ha sido registrada.\n\nFolio: {$orden->folio}\nConsulta tu reparación: {$enlace}\n\nInicia sesión con la cuenta con la que solicitaste tu cita.",
                ]);

            if ($respuesta->successful()) {
                return 'aceptado';
            }

            Log::warning('Brevo rechazó la notificación de folio', [
                'orden_id' => $orden->id, 'http_status' => $respuesta->status(),
            ]);
        } catch (Throwable $e) {
            // No registrar claves, destinatarios ni cuerpo de la respuesta.
            Log::warning('No fue posible notificar el folio', [
                'orden_id' => $orden->id, 'tipo' => class_basename($e),
            ]);
        }

        return 'fallido';
    }
}
