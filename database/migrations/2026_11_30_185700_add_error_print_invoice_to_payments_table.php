<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Almacena el último error de emisión fiscal (Serdimpre) visible para el admin.
            $table->text('error_print_invoice')
                ->nullable()
                ->after('serdimpre_registered_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('error_print_invoice');
        });
    }
};
