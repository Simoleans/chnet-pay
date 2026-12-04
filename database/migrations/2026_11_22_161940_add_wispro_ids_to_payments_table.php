<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('wispro_id')
                  ->nullable()
                  ->after('wispro_registered')
                  ->comment('id de wispro');

            $table->unsignedBigInteger('wispro_public_id')
                  ->nullable()
                  ->after('wispro_id')
                  ->comment('public_id de wispro');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['wispro_id', 'wispro_public_id']);
        });
    }
};
