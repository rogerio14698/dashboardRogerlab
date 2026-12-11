<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditUnavailableException;
use App\Domain\Cloudflare\CloudflareClient;
use App\Domain\Cloudflare\RecordComparator;
use App\Domain\Integrations\IntegrationException;
use App\Http\Requests\CloudflareRecordRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DomainController extends Controller
{
    public function __construct(private readonly CloudflareClient $cloudflare, private readonly AuditLogger $audit)
    {
    }

    /**
     * Lista paginada de los registros DNS de una zona autorizada. Si Cloudflare no está configurado o no responde,
     * se muestra un aviso en lugar de una lista vacía que parezca un resultado válido.
     */
    public function index(Request $request): View
    {
        $zones = $this->cloudflare->allowedZones();
        $zone = $request->query('zone');
        $zone = is_string($zone) && in_array($zone, $zones, true) ? $zone : ($zones[0] ?? null);
        $page = max(1, min(1000, (int) $request->query('page', 1)));
        $dominios = [];
        $pagination = ['page' => 1, 'total_pages' => 1, 'total_count' => 0];
        $error = null;

        if (! $this->cloudflare->configured()) {
            $error = 'La integración con Cloudflare no está configurada (CLOUDFLARE_API_TOKEN y CLOUDFLARE_ZONE_ID).';
        } else {
            try {
                $result = $this->cloudflare->listRecords($zone, $page);
                $dominios = $result['records'];
                $pagination = array_intersect_key($result, array_flip(['page', 'total_pages', 'total_count']));
            } catch (IntegrationException $exception) {
                $error = $exception->getMessage();
            }
        }

        return view('dashboard.domains', [
            'dominios' => $dominios,
            'error' => $error,
            'zones' => $zones,
            'zone' => $zone,
            'pagination' => $pagination,
            'types' => CloudflareRecordRequest::TYPES,
        ]);
    }

    public function edit(Request $request, string $id): View|RedirectResponse
    {
        $zone = $this->zoneFrom($request);

        try {
            $record = $this->cloudflare->getRecord($zone, $id);
            $this->assertEditable($record);
        } catch (IntegrationException $exception) {
            return redirect()->route('domains.index', ['zone' => $zone])->with('error', $exception->getMessage());
        }

        return view('dashboard.domains-edit', ['record' => $record, 'zone' => $zone, 'types' => CloudflareRecordRequest::TYPES]);
    }

    public function store(CloudflareRecordRequest $request): RedirectResponse
    {
        $zone = $request->validated('zone');
        $payload = $request->payload();
        $back = redirect()->route('domains.index', ['zone' => $zone]);

        try {
            $this->cloudflare->assertNameInZone($zone, $payload['name']);
            $record = $this->audit->perform(
                'cloudflare.dns.create', $payload['name'], ['zone' => $zone, 'record' => $payload],
                fn (): array => $this->cloudflare->createRecord($zone, $payload),
                fn (array $record): array => [$record['name'], ['zone' => $zone, 'id' => $record['id']]],
                ['zone' => $zone],
            );
        } catch (AuditUnavailableException|IntegrationException $exception) {
            return $back->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->unexpected($exception, $back->withInput());
        }

        return $back->with('success', "Registro {$record['type']} {$record['name']} creado.");
    }

    public function update(CloudflareRecordRequest $request, string $id): RedirectResponse
    {
        $zone = $request->validated('zone');
        $payload = $request->payload();
        $back = redirect()->route('domains.index', ['zone' => $zone]);

        try {
            // El tipo real se lee de Cloudflare: el enviado por el formulario no es de fiar y no puede cambiar.
            $before = $this->cloudflare->getRecord($zone, $id);
            $this->assertEditable($before);

            if ($before['type'] !== $payload['type']) {
                throw new IntegrationException('Cloudflare', 'El tipo de un registro no se puede cambiar: elimina el registro y crea uno nuevo.', 422);
            }

            $this->cloudflare->assertNameInZone($zone, $payload['name']);

            // Solo se envían los campos con cambios semánticos (nombre relativo/FQDN, mayúsculas, IPv6 y TXT equivalentes no cuentan).
            $changes = RecordComparator::changes($before, $payload, $this->cloudflare->zoneName($zone));

            if ($changes === []) {
                return $back->with('success', 'No había cambios que guardar.');
            }

            $record = $this->audit->perform(
                'cloudflare.dns.update', $before['name'], ['zone' => $zone, 'id' => $id, 'before' => $before, 'changes' => $changes],
                fn (): array => $this->cloudflare->updateRecord($zone, $id, $changes),
                fn (array $record): array => [$record['name'], ['zone' => $zone, 'id' => $id]],
                ['zone' => $zone, 'id' => $id],
            );
        } catch (AuditUnavailableException|IntegrationException $exception) {
            return $back->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->unexpected($exception, $back);
        }

        return $back->with('success', "Registro {$record['type']} {$record['name']} actualizado.");
    }

    /** Paso de confirmación: muestra el registro real y exige escribir su nombre. No borra nada. */
    public function confirmDelete(Request $request, string $id): View|RedirectResponse
    {
        $zone = $this->zoneFrom($request);

        try {
            $record = $this->cloudflare->getRecord($zone, $id);
        } catch (IntegrationException $exception) {
            return redirect()->route('domains.index', ['zone' => $zone])->with('error', $exception->getMessage());
        }

        return view('dashboard.domains-delete', ['record' => $record, 'zone' => $zone]);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $request->validate([
            'zone' => ['required', 'string', Rule::in($this->cloudflare->allowedZones())],
            'confirm_name' => ['required', 'string', 'max:253'],
        ]);
        $zone = (string) $request->input('zone');
        $back = redirect()->route('domains.index', ['zone' => $zone]);

        try {
            // La confirmación se compara en el servidor con el nombre REAL del registro, leído de Cloudflare ahora.
            $record = $this->cloudflare->getRecord($zone, $id);

            if (strtolower(trim((string) $request->input('confirm_name'))) !== strtolower($record['name'])) {
                return redirect()->route('domains.confirm-delete', [$id, 'zone' => $zone])
                    ->with('error', 'El nombre escrito no coincide con el del registro: no se ha borrado nada.');
            }

            $this->audit->perform(
                'cloudflare.dns.delete', $record['name'], ['zone' => $zone, 'id' => $id, 'record' => $record],
                fn () => $this->cloudflare->deleteRecord($zone, $id),
                fn (): array => [$record['name'], ['zone' => $zone, 'id' => $id]],
                ['zone' => $zone, 'id' => $id],
            );
        } catch (AuditUnavailableException|IntegrationException $exception) {
            return $back->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->unexpected($exception, $back);
        }

        return $back->with('success', "Registro {$record['type']} {$record['name']} eliminado.");
    }

    /** El resultado `failed` ya lo ha registrado perform(); aquí solo se informa sin detalles internos. */
    private function unexpected(\Throwable $exception, RedirectResponse $response): RedirectResponse
    {
        report($exception);

        return $response->with('error', 'La operación ha fallado por un error inesperado. Revisa el registro de la aplicación.');
    }
    /** @throws IntegrationException */
    private function assertEditable(array $record): void
    {
        if (! in_array($record['type'], CloudflareRecordRequest::TYPES, true)) {
            throw new IntegrationException('Cloudflare', "Los registros {$record['type']} no se pueden editar desde el panel.", 422);
        }
    }

    private function zoneFrom(Request $request): string
    {
        $zone = $request->query('zone');

        abort_unless(is_string($zone) && $this->cloudflare->isAllowedZone($zone), 404);

        return $zone;
    }
}
