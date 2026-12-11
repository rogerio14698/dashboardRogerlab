<?php

return [
    'server_ip' => env('SERVER_IP', '152.228.234.57'),
    'admin_name' => env('ADMIN_NAME', 'Roger Lucas'),
    'admin_email' => env('ADMIN_EMAIL', 'rogerlucas@rogerlab.es'),
    'admin_password' => env('ADMIN_PASSWORD'),
    'subdomains' => env('MONITORED_SUBDOMAINS', ''),
    // Fallos consecutivos de uptime necesarios para abrir una alerta.
    'uptime_failure_threshold' => (int) env('UPTIME_FAILURE_THRESHOLD', 3),
    'alert_cooldown_minutes' => env('ALERT_COOLDOWN_MINUTES', 30),
    'ram_threshold' => env('ALERT_RAM_THRESHOLD', 90),
    'disk_threshold' => env('ALERT_DISK_THRESHOLD', 85),
    // Rutas (separadas por comas) cuya ocupación se mide y vigila.
    'disk_paths' => env('MONITOR_DISK_PATHS', '/'),
    // Días de conservación del histórico; 0 desactiva la limpieza de esa tabla.
    'retention_days' => [
        'system_metrics' => (int) env('RETENTION_SYSTEM_METRICS_DAYS', 30),
        'docker_containers' => (int) env('RETENTION_DOCKER_DAYS', 14),
        'subdomain_checks' => (int) env('RETENTION_UPTIME_DAYS', 90),
        'seo_checks' => (int) env('RETENTION_SEO_DAYS', 90),
        'n8n_executions' => (int) env('RETENTION_N8N_DAYS', 90),
        // La auditoría no se purga por defecto (0): activar solo si se archiva antes.
        'activity_logs' => (int) env('RETENTION_AUDIT_DAYS', 0),
        'alerts' => (int) env('RETENTION_ALERTS_DAYS', 180),
    ],
];
