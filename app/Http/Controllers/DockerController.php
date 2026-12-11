<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditUnavailableException;
use App\Domain\Docker\DockerManager;
use App\Domain\Integrations\IntegrationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DockerController extends Controller
{
    private const LABELS = ['start' => 'iniciar', 'stop' => 'detener', 'restart' => 'reiniciar'];

    public function __construct(private readonly DockerManager $docker, private readonly AuditLogger $audit)
    {
    }

    /** Paso de confirmación: muestra el contenedor real y pide confirmar. No modifica nada. */
    public function confirm(string $id, string $action): View
    {
        $this->assertAction($action);

        try {
            $container = $this->docker->find($id);
        } catch (IntegrationException $exception) {
            abort($exception->status ?? 502, $exception->getMessage());
        }

        return view('dashboard.docker-confirm', [
            'container' => $container,
            'action' => $action,
            'label' => self::LABELS[$action],
            'protectionUnset' => $this->docker->protectionUnconfigured(),
            'protected' => $action !== 'start' && $this->docker->isProtected($container),
        ]);
    }

    public function execute(Request $request, string $id, string $action): RedirectResponse
    {
        $this->assertAction($action);
        abort_unless($request->boolean('confirm'), 422, 'Falta la confirmación explícita de la operación.');

        // Solo se audita con el id si es un identificador válido; un valor arbitrario no llega al registro.
        $target = preg_match(DockerManager::ID_PATTERN, $id) === 1 ? substr($id, 0, 12) : '[id no válido]';

        try {
            $container = $this->audit->perform(
                "docker.container.{$action}", $target, [],
                fn (): array => $this->docker->perform($id, $action),
                fn (array $container): array => [$container['name'], ['id' => substr($container['id'], 0, 12), 'image' => $container['image']]],
            );
        } catch (AuditUnavailableException|IntegrationException $exception) {
            return redirect()->route('monitoring.docker')->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('monitoring.docker')->with('error', 'La operación ha fallado por un error inesperado. Revisa el registro de la aplicación.');
        }

        return redirect()->route('monitoring.docker')
            ->with('success', 'Se ha pedido a Docker '.self::LABELS[$action].' el contenedor '.$container['name'].'. El estado mostrado se actualiza con la siguiente captura.');
    }

    private function assertAction(string $action): void
    {
        abort_unless(in_array($action, DockerManager::ACTIONS, true), 404);
    }
}
