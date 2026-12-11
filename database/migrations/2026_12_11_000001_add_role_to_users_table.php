<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 32)->nullable()->after('password');
        });

        // Hoy existe un único administrador: se le asigna el rol para no perder el acceso al desplegar.
        $adminEmail = strtolower((string) config('monitoring.admin_email'));
        $updated = DB::table('users')->whereRaw('lower(email) = ?', [$adminEmail])->update(['role' => 'admin']);

        if ($updated === 0 && DB::table('users')->count() === 1) {
            DB::table('users')->update(['role' => 'admin']);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
