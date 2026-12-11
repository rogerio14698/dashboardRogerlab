<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // El administrador se decide antes de tocar la tabla: si es ambiguo, se aborta sin cambios.
        $adminId = $this->resolveAdminId();

        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 32)->nullable()->after('password');
        });

        if ($adminId !== null) {
            DB::table('users')->where('id', $adminId)->update(['role' => 'admin']);
        }
    }

    /**
     * Devuelve el id del administrador, null si no hay usuarios, o lanza una excepción si no es identificable.
     * Un usuario es administrador solo si su correo coincide con monitoring.admin_email; la existencia de una única cuenta no basta.
     */
    private function resolveAdminId(): ?int
    {
        $users = DB::table('users')->select('id', 'email')->get();

        if ($users->isEmpty()) {
            return null;
        }

        $adminEmail = strtolower(trim((string) config('monitoring.admin_email')));
        $matches = $adminEmail === ''
            ? collect()
            : $users->filter(fn (object $user): bool => strtolower($user->email) === $adminEmail);

        if ($matches->count() === 1) {
            return (int) $matches->first()->id;
        }

        throw new \RuntimeException(
            'No se puede identificar al administrador de forma inequívoca ('.$users->count().' usuarios, '
            .$matches->count().' coinciden con ADMIN_EMAIL). Defina ADMIN_EMAIL con el correo del administrador '
            .'y vuelva a ejecutar la migración; no se ha modificado la tabla users.'
        );
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
