<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditUnavailableException;
use App\Domain\Integrations\IntegrationException;
use App\Domain\Ovh\OvhVpsService;
use App\Http\Requests\OvhRebootRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class OvhController extends Controller
{
    public function __construct(private readonly OvhVpsService $ovh, private readonly AuditLogger $audit)
    {
    }

    public function index(): View
    {
        $vps = [];
        $services = [];
        $error = null;

        if (! $this->ovh->configured()) {
            $error = 'La integración con OVHcloud no está configurada (OVH_APPLICATION_KEY, OVH_APPLICATION_SECRET y OVH_CONSUMER_KEY).';
        } else {
            try {
                $vps = $this->ovh->vps();
                $services = $this->ovh->services();
            } catch (IntegrationException $exception) {
                $error = $exception->getMessage();
            }
        }

        return view('dashboard.ovh', compact('vps', 'services', 'error'));
    }

    public function reboot(OvhRebootRequest $request, string $name): RedirectResponse
    {
        try {
            $this->audit->perform(
                'ovh.vps.reboot', $name, [],
                fn (): array => $this->ovh->reboot($name),
                fn (array $task): array => [$name, ['task' => $task]],
            );
        } catch (AuditUnavailableException|IntegrationException $exception) {
            return redirect()->route('ovh.index')->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            // El resultado `failed` ya está registrado por perform(); aquí solo se informa sin detalles internos.
            report($exception);

            return redirect()->route('ovh.index')->with('error', 'El reinicio ha fallado por un error inesperado. Revisa el registro de la aplicación.');
        }

        return redirect()->route('ovh.index')->with('success', 'OVHcloud ha aceptado la petición de reinicio de '.$name.'. El estado del VPS puede tardar en reflejarse.');
    }
}
