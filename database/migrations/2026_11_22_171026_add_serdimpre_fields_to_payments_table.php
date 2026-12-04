<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
     public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Solo true cuando Serdimpre confirme la factura.
            $table->boolean('registered_serdimpre')
                ->default(false);

            // Estado del proceso fiscal.
            $table->string('serdimpre_status', 30)
                ->default('pending')
                ->index();

            // Fecha de confirmación fiscal.
            $table->timestamp('serdimpre_registered_at')
                ->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn([
                'registered_serdimpre',
                'serdimpre_status',
                'serdimpre_registered_at',
            ]);
        });
    }
};
