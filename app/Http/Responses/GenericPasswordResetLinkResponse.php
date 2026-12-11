<?php

namespace App\Http\Responses;

use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * Respuesta única para la solicitud de enlace: no revela si el correo pertenece a una cuenta.
 */
class GenericPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function toResponse($request)
    {
        return back()->with('status', 'Si el correo corresponde a una cuenta, recibirás un enlace para restablecer la contraseña.');
    }
}
