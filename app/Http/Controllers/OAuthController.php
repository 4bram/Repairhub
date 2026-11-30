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
            $etapa = 'validacion_sesion';

            $stateEnSesion = $request->session()->has('state');

            $etapa = 'socialite';

            $googleUser = Socialite::driver('google')->user();

            $etapa = 'servicio_google';

            $usuario = $googleOAuthService->autenticar($googleUser);

            $etapa = 'autenticacion';

            Auth::guard('web')->login($usuario);

            $etapa = 'regeneracion_sesion';

            $request->session()->regenerate();

            $etapa = 'redireccion';

            $frontend = rtrim(config('app.frontend_url'), '/');

            return redirect()->away(
                $frontend . '/auth/callback'
            )->withHeaders([
                'X-OAuth-Status' => 'success',
            ]);

        } catch (Throwable $e) {

            report($e);

            return redirect()->away(
                rtrim(config('app.frontend_url'), '/')
                . '/login?error=oauth'
            )->withHeaders([
                'X-OAuth-Status' => 'failed',
                'X-OAuth-Stage' => $etapa,
                'X-OAuth-Exception' => class_basename($e),
                'X-OAuth-Session-State' =>
                    ($stateEnSesion ?? false) ? 'present' : 'missing',
            ]);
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
