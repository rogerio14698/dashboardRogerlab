<?php

namespace App\Domain\Authorization;

/**
 * Permisos semánticos del panel. Cada Gate se registra con el mismo nombre (p. ej. `database.manage`).
 */
enum Permission: string
{
    case DashboardView = 'dashboard.view';
    case MonitoringView = 'monitoring.view';
    case SystemManage = 'system.manage';
    case DockerView = 'docker.view';
    case DockerManage = 'docker.manage';
    case DatabaseView = 'database.view';
    case DatabaseManage = 'database.manage';
    case BackupView = 'backup.view';
    case BackupManage = 'backup.manage';
    case CloudflareView = 'cloudflare.view';
    case CloudflareManage = 'cloudflare.manage';
    case N8nView = 'n8n.view';
    case SeoView = 'seo.view';
    case SeoManage = 'seo.manage';
    case ContentView = 'content.view';
    case ContentManage = 'content.manage';
    case UsersManage = 'users.manage';
}
