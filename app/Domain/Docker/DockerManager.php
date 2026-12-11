<?php

namespace App\Domain\Docker;

use App\Domain\Integrations\IntegrationException;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * Operaciones permitidas sobre contenedores. Nunca ejecuta comandos: solo start, stop y restart de un
 * contenedor que existe en el Engine y no está protegido. El identificador se valida y se comprueba contra la
 * lista real de contenedores antes de llamar al socket.
 */
class DockerManager
{
    public const ACTIONS = ['start', 'stop', 'restart'];

    public const ID_PATTERN = '/^[a-f0-9]{12,64}$/';

    /** Etiqueta que marca un contenedor como crítico: nunca se detiene ni reinicia desde el panel. */
    public const PROTECTED_LABEL = 'rogerlab.protected';

    public function __construct(private readonly DockerClientInterface $docker)
    {
    }

    /** @return list<array{id: string, name: string, image: string, state: string, status: string, labels: array<string, string>}> */
    public function containers(): array
    {
        try {
            $raw = $this->docker->containers();
        } catch (RuntimeException|ConnectionException) {
            throw new IntegrationException('Docker', 'No se ha podido consultar Docker. Comprueba que el socket está disponible.');
        }

        return array_values(array_map(static fn (array $c): array => [
            'id' => (string) ($c['Id'] ?? ''),
            'name' => ltrim((string) ($c['Names'][0] ?? ''), '/'),
            'names' => self::normalizeNames($c['Names'] ?? []),
            'image' => (string) ($c['Image'] ?? ''),
            'state' => (string) ($c['State'] ?? ''),
            'status' => (string) ($c['Status'] ?? ''),
            'labels' => is_array($c['Labels'] ?? null) ? array_map('strval', $c['Labels']) : [],
        ], array_filter($raw, 'is_array')));
    }

    /** @throws IntegrationException */
    public function find(string $id): array
    {
        $this->assertId($id);

        foreach ($this->containers() as $container) {
            if ($container['id'] !== '' && str_starts_with($container['id'], $id)) {
                return $container;
            }
        }

        throw new IntegrationException('Docker', 'El contenedor no existe.', 404);
    }

    /**
     * @return array{id: string, name: string, image: string, state: string, status: string} Contenedor afectado.
     *
     * @throws IntegrationException
     */
    public function perform(string $id, string $action): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new IntegrationException('Docker', 'Acción no permitida.', 422);
        }

        $container = $this->find($id);

        if ($action !== 'start' && $this->isProtected($container)) {
            throw new IntegrationException('Docker', 'Este contenedor está protegido y no se puede detener ni reiniciar desde el panel.', 403);
        }

        try {
            $this->docker->action($container['id'], $action);
        } catch (RuntimeException|ConnectionException) {
            throw new IntegrationException('Docker', 'Docker no ha podido completar la operación.');
        }

        return $container;
    }

    /** Un nombre de contenedor se compara sin barra inicial, sin espacios y sin distinguir mayúsculas. */
    public static function normalizeName(string $name): string
    {
        return strtolower(ltrim(trim($name), '/'));
    }

    /**
     * @param  mixed  $names  Lista `Names` de Docker (cada nombre puede llevar barra inicial).
     * @return list<string>
     */
    public static function normalizeNames(mixed $names): array
    {
        if (! is_array($names)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $name): string => is_string($name) ? self::normalizeName($name) : '',
            $names,
        ))));
    }

    /** @return list<string> Nombres normalizados de DOCKER_PROTECTED_CONTAINERS. */
    public function protected(): array
    {
        return self::normalizeNames(explode(',', (string) config('services.docker.protected')));
    }

    /**
     * Protegido si CUALQUIERA de sus nombres figura en DOCKER_PROTECTED_CONTAINERS, si lleva la etiqueta
     * `rogerlab.protected=true`, o (mejor esfuerzo) si el hostname del proceso es el id corto de ese contenedor.
     *
     * Solo las dos primeras son protección explícita y fiable. El hostname no lo es: coincide con el id corto
     * solo en la configuración por defecto de Docker, y si el panel no corre en ese contenedor (otro contenedor,
     * `hostname:` personalizado, `network_mode: host`, ejecución en el host) simplemente no se detecta.
     *
     * @param  array{id: string, name?: string, names?: list<string>, labels?: array<string, string>}  $container
     */
    public function isProtected(array $container): bool
    {
        $names = self::normalizeNames(array_merge($container['names'] ?? [], isset($container['name']) ? [$container['name']] : []));

        if (array_intersect($names, $this->protected()) !== []) {
            return true;
        }

        if (strtolower(trim((string) ($container['labels'][self::PROTECTED_LABEL] ?? ''))) === 'true') {
            return true;
        }

        $self = $this->selfHostname();

        return $self !== null && preg_match('/^[a-f0-9]{12}$/', $self) === 1 && str_starts_with($container['id'], $self);
    }

    /** True si DOCKER_PROTECTED_CONTAINERS está vacío: no hay protección explícita por nombre. */
    public function protectionUnconfigured(): bool
    {
        return $this->protected() === [];
    }

    /**
     * Nombres de DOCKER_PROTECTED_CONTAINERS que no coinciden con ningún contenedor conocido (posible errata).
     *
     * @param  iterable<list<string>>  $knownNames  Nombres normalizados de cada contenedor.
     * @return list<string>
     */
    public function unmatchedProtectedNames(iterable $knownNames): array
    {
        $known = [];
        foreach ($knownNames as $names) {
            $known = array_merge($known, $names);
        }

        return array_values(array_diff($this->protected(), $known));
    }

    protected function selfHostname(): ?string
    {
        $hostname = gethostname();

        return is_string($hostname) && $hostname !== '' ? strtolower($hostname) : null;
    }

    private function assertId(string $id): void
    {
        if (! preg_match(self::ID_PATTERN, $id)) {
            throw new IntegrationException('Docker', 'Identificador de contenedor no válido.', 422);
        }
    }
}
