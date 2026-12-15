<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API de personal por organización (URL base y token configurables desde la
 * web). El token se guarda cifrado con APP_KEY y nunca se envía al navegador.
 * Sin registro, las fuentes usan PEOPLE_API_URL / PEOPLE_API_TOKEN del .env.
 * Sin borrado físico: la conexión se desactiva con el interruptor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_api_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->string('base_url', 500);
            $table->text('token')->nullable()->comment('Cifrado con APP_KEY');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->string('last_test_message', 255)->nullable();
            $table->unsignedInteger('last_test_count')->nullable();
            $table->json('last_test_fields')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_api_connections');
    }
};
