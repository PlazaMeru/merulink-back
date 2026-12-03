<?php

namespace App\Http\Middleware;

use App\Helpers\ApiResponseHelper;
use App\Models\BiometricDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateBiometricDevice
{
    /**
     * Autentica al dispositivo biométrico mediante su token Bearer.
     *
     * Solo se guarda el hash SHA-256 del token, por lo que se compara contra
     * el hash del token recibido. Si el dispositivo es válido y está activo,
     * queda disponible en $request->attributes como 'biometric_device'.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        $device = $token
            ? BiometricDevice::where('token_hash', hash('sha256', $token))
                ->where('status', true)
                ->first()
            : null;

        if (! $device) {
            return ApiResponseHelper::createResponse(
                'fail',
                'unauthorized_device',
                'Dispositivo no autorizado.',
                null,
                401
            );
        }

        $request->attributes->set('biometric_device', $device);

        return $next($request);
    }
}
