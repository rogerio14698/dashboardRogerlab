<?php

namespace App\Domain\Alerts;

use App\Models\Alert;
use App\Notifications\ServerAlertNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class AlertService
{
    /** Minutos que se espera antes de reintentar un envío fallido (evita un intento y un log por ejecución). */
    private const RETRY_AFTER_FAILURE_MINUTES = 10;

    public function trigger(string $type, string $severity, string $fingerprint, array $context = []): Alert
    {
        $alert = Alert::firstOrNew(['fingerprint' => $fingerprint]);
        $reopened = ! $alert->exists || $alert->resolved_at !== null;

        $alert->fill(['type' => $type, 'severity' => $severity, 'context' => $context, 'resolved_at' => null]);

        // Mientras la alerta siga abierta se conserva su instante de inicio; una alerta nueva o reabierta empieza ahora
        // y se notifica sin esperar al cooldown de la anterior.
        if ($reopened) {
            $alert->triggered_at = now();
            $alert->notified_at = null;
        }

        $alert->save();

        if (! $alert->notified_at || $alert->notified_at->addMinutes((int) config('monitoring.alert_cooldown_minutes', 30))->isPast()) {
            $this->notify($alert, $type, $severity, $context);
        }

        return $alert;
    }

    public function resolve(string $fingerprint): void
    {
        Alert::where('fingerprint', $fingerprint)->whereNull('resolved_at')->update(['resolved_at' => now()]);
    }

    /**
     * Envío síncrono: `notified_at` solo se marca si el correo se ha entregado al transporte. Un fallo no
     * interrumpe la monitorización y se reintenta pasados unos minutos.
     */
    private function notify(Alert $alert, string $type, string $severity, array $context): void
    {
        $retryKey = 'alert.notify_failed.'.sha1($alert->fingerprint);

        if (Cache::has($retryKey)) {
            return;
        }

        try {
            Notification::route('mail', config('monitoring.admin_email'))->notifyNow(new ServerAlertNotification($type, $severity, $context));
            $alert->update(['notified_at' => now()]);
        } catch (Throwable $exception) {
            Cache::put($retryKey, true, now()->addMinutes(self::RETRY_AFTER_FAILURE_MINUTES));
            Log::warning('No se pudo enviar la notificación de alerta.', ['type' => $type, 'exception' => $exception::class]);
        }
    }
}
