<?php

namespace App\Domain\Audit;

use App\Domain\Integrations\IntegrationException;
use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registro de auditoría de operaciones administrativas (tabla `activity_logs`, solo de alta: el modelo impide
 * modificar o borrar filas individuales). Redacta cualquier clave que parezca un secreto antes de guardar.
 *
 * Vocabulario de `result`: `attempt` (intención registrada antes de actuar), `success` y `failed`.
 *
 * Operaciones sensibles: `attempt()` es estricto (si no se puede auditar, la operación no debe ejecutarse) y el
 * resultado se registra después con `record()` enlazándolo con `attempt_id`.
 */
class AuditLogger
{
    public const ATTEMPT = 'attempt';

    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    private const SENSITIVE = '/token|secret|password|passwd|authorization|api[_-]?key|consumer|signature|cookie|credential/i';

    /**
     * Registra la intención antes de ejecutar una operación sensible.
     *
     * @throws AuditUnavailableException si no se puede escribir la auditoría.
     */
    public function attempt(string $action, ?string $target = null, array $context = [], ?int $userId = null): ActivityLog
    {
        try {
            return $this->write($action, $target, self::ATTEMPT, $context, $userId);
        } catch (Throwable $exception) {
            Log::error('No se pudo registrar la auditoría previa; la operación se cancela.', ['action' => $action, 'exception' => $exception::class]);

            throw new AuditUnavailableException('No se puede registrar la auditoría: la operación se ha cancelado.', 0, $exception);
        }
    }

    /**
     * Registra un resultado. Un fallo aquí no puede deshacer la operación ya realizada: se registra en el log
     * de la aplicación con nivel de error.
     *
     * @param  ActivityLog|null  $attempt  Intención previa a la que se enlaza el resultado.
     */
    public function record(string $action, ?string $target = null, string $result = self::SUCCESS, array $context = [], ?int $userId = null, ?ActivityLog $attempt = null): ?ActivityLog
    {
        if ($attempt !== null) {
            $context['attempt_id'] = $attempt->getKey();
        }

        try {
            return $this->write($action, $target, $result, $context, $userId);
        } catch (Throwable $exception) {
            Log::error('No se pudo registrar la auditoría.', ['action' => $action, 'result' => $result, 'exception' => $exception::class]);

            return null;
        }
    }

    /**
     * Ejecuta una operación sensible con intento previo y cierre garantizado del resultado.
     *
     * - Si el intento no se puede registrar, lanza AuditUnavailableException y la operación NO se ejecuta.
     * - Si la operación lanza cualquier excepción, se registra `failed` (solo mensaje de IntegrationException,
     *   que es seguro; para el resto, únicamente la clase) y se relanza la excepción ORIGINAL intacta.
     * - Si termina bien, se registra `success`. Si ese registro falla, la operación ya está hecha: se deja un log
     *   crítico y el intento queda sin resultado, detectable con `php artisan audit:orphans`.
     * - Se escribe como mucho un resultado por intento.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @param  callable(T): array{0: ?string, 1: array<string, mixed>}|null  $onSuccess  Devuelve [destino, contexto].
     * @param  array<string, mixed>  $failureContext  Contexto adicional (sin secretos) para el resultado `failed`.
     * @return T
     *
     * @throws AuditUnavailableException
     */
    public function perform(string $action, ?string $target, array $attemptContext, callable $operation, ?callable $onSuccess = null, array $failureContext = [], ?int $userId = null): mixed
    {
        $attempt = $this->attempt($action, $target, $attemptContext, $userId);

        try {
            $result = $operation();
        } catch (Throwable $exception) {
            $detail = $exception instanceof IntegrationException
                ? ['error' => $exception->getMessage(), 'status' => $exception->status]
                : ['error' => $exception::class];

            if ($this->record($action, $target, self::FAILED, $failureContext + $detail, $userId, $attempt) === null) {
                $this->inconsistent($action, $target, $attempt, self::FAILED, $userId);
            }

            throw $exception;
        }

        [$successTarget, $successContext] = $onSuccess ? $onSuccess($result) : [$target, []];

        if ($this->record($action, $successTarget ?? $target, self::SUCCESS, $successContext, $userId, $attempt) === null) {
            $this->inconsistent($action, $target, $attempt, self::SUCCESS, $userId);
        }

        return $result;
    }

    /**
     * Intentos sin resultado con más de $minutes minutos: o bien la operación murió a medias (proceso
     * terminado, fallo de BD) o bien se ejecutó y no se pudo registrar el resultado.
     *
     * @return Collection<int, ActivityLog>
     */
    public function orphanedAttempts(int $minutes = 10): Collection
    {
        $attempts = ActivityLog::query()->where('result', self::ATTEMPT)
            ->where('created_at', '<', now()->subMinutes($minutes))->orderBy('id')->limit(500)->get();

        if ($attempts->isEmpty()) {
            return $attempts;
        }

        $closed = ActivityLog::query()->where('id', '>', $attempts->first()->id)
            ->whereIn('result', [self::SUCCESS, self::FAILED])->get(['context'])
            ->pluck('context.attempt_id')->filter()->all();

        return $attempts->reject(fn (ActivityLog $log): bool => in_array($log->id, $closed, true))->values();
    }

    private function inconsistent(string $action, ?string $target, ActivityLog $attempt, string $result, ?int $userId): void
    {
        Log::critical('Auditoría inconsistente: la operación ya se ejecutó pero no se pudo registrar su resultado.', [
            'action' => $action, 'target' => $target, 'attempt_id' => $attempt->getKey(), 'result' => $result, 'user_id' => $userId ?? Auth::id(),
        ]);
    }

    private function write(string $action, ?string $target, string $result, array $context, ?int $userId): ActivityLog
    {
        if (! app()->runningInConsole() && request()->ip() !== null) {
            $context['ip'] = request()->ip();
        }

        return ActivityLog::create([
            'user_id' => $userId ?? Auth::id(),
            'action' => Str::limit($action, 120, ''),
            'target' => $target === null ? null : Str::limit($target, 250, ''),
            'context' => $this->redact($context),
            'result' => Str::limit($result, 60, ''),
        ]);
    }

    /** @return array<string, mixed> */
    private function redact(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $clean[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $clean[$key] = $this->redact($value);
            } else {
                $clean[$key] = is_string($value) ? Str::limit($value, 500, '…') : $value;
            }
        }

        return $clean;
    }
}
