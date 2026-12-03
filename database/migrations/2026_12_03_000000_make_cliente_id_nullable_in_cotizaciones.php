<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Una cotización a "cliente varios" (público general) no tiene fila en clientes: se guarda sin cliente.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('cliente_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // no se revierte: volver a NOT NULL fallaría si ya hay cotizaciones sin cliente
    }
};
