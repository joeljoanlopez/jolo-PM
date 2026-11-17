<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sincronizaciones pedidas por el webhook (E09.1). Una fila por proyecto
        // como mucho: es lo que agrupa varios avisos seguidos en uno.
        Schema::create('pending_syncs', function (Blueprint $table) {
            $table->foreignId('project_id')->primary()->constrained()->cascadeOnDelete();
            // Texto con microsegundos: dos avisos en el mismo segundo son
            // distintos, y así no se pierde uno que llegue durante la sincronización.
            $table->string('requested_at', 26);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_syncs');
    }
};
