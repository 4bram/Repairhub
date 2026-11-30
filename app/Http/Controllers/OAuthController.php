<?php

namespace App\Http\Controllers;

use App\Services\GoogleOAuthService;
use App\Services\CodigoOAuthService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;
use Illuminate\Support\Facades\Log;
class OAuthController extends Controller
{
    public function redirigirGoogle(): RedirectResponse
    {
        return Socialite::driver('google')
            ->scopes(['openid', 'email', 'profile'])
            ->redirect();
    }

    public function callbackGoogle(
        Request $request,
        GoogleOAuthService $googleOAuthService
    ): RedirectResponse {
        $etapa = 'inicio';

        try {
            Log::info('OAuth: inicio del callback', [
                'tiene_codigo' => $request->filled('code'),
                'tiene_state' => $request->filled('state'),
                'state_en_sesion' => $request->session()->has('state'),
                'driver_sesion' => config('session.driver'),
            ]);

            $etapa = 'socialite';

            $googleUser = Socialite::driver('google')->user();

            Log::info('OAuth: identidad de Google obtenida');

            $etapa = 'servicio_google';

            $usuario = $googleOAuthService->autenticar($googleUser);

            Log::info('OAuth: usuario identificado correctamente');

            $etapa = 'autenticacion';

            Auth::guard('web')->login($usuario);

            Log::info('OAuth: autenticacion completada');

            $etapa = 'regeneracion_sesion';

            $request->session()->regenerate();

            Log::info('OAuth: sesion regenerada');

            $etapa = 'redireccion';

            $frontend = rtrim(config('app.frontend_url'), '/');

            return redirect()->away(
                $frontend . '/auth/callback'
            );

        } catch (Throwable $e) {

            Log::error('OAuth: error durante el callback', [
                'etapa' => $etapa,
                'excepcion' => get_class($e),
                'archivo' => basename($e->getFile()),
                'linea' => $e->getLine(),
            ]);

            report($e);

            return redirect()->away(
                rtrim(config('app.frontend_url'), '/')
                . '/login?error=oauth'
            );
        }
    }

    public function intercambiarCodigo(
        Request $request,
        CodigoOAuthService $codigoOAuthService
    ): JsonResponse {
        $datos = $request->validate([
            'code' => ['required', 'string', 'size:64'],
        ]);

        $token = $codigoOAuthService->intercambiar(
            $datos['code']
        );

        if (!$token) {
            return response()->json([
                'mensaje' => 'Código inválido, utilizado o expirado.'
            ], 401);
        }

        return response()->json([
            'token' => $token,
            'tipo_token' => 'Bearer',
        ]);
    }
}
