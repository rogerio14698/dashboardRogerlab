<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * Respuesta única para la solicitud de enlace: no revela si el correo pertenece a una cuenta.
 */
class GenericPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function __construct(protected string $status)
    {
    }

    public function toResponse($request)
    {
        /** @var Request $request */
        return back()->with('status', 'Si el correo corresponde a una cuenta, recibirás un enlace para restablecer la contraseña.');
    }
}
