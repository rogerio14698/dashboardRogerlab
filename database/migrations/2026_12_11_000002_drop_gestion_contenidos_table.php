<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| DESTRUCTIVA: elimina definitivamente la tabla `gestion_contenidos` del módulo retirado, incluidos
| sus registros y las credenciales de conexión que pudieran estar guardadas en claro.
| Haga y verifique una copia de la base de datos antes de ejecutarla (docs/despliegue-manual.md).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('gestion_contenidos');
    }

    /** Recrea solo la estructura original, vacía: los registros eliminados no se pueden recuperar. */
    public function down(): void
    {
        Schema::create('gestion_contenidos', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('database_name');
            $table->string('upload_path')->nullable();
            $table->string('driver')->default('mysql');
            $table->string('host')->default('127.0.0.1');
            $table->unsignedInteger('port')->default(3306);
            $table->string('username')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }
};
