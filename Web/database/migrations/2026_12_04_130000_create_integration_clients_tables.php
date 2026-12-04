<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * API de integración para otros sistemas de Mr. Lana (decisión del dueño, 4-dic-2026):
 * un cliente por sistema, con token propio (sólo se guarda su SHA-256), permisos por
 * recurso (scopes), lista opcional de IP, límite de peticiones y webhooks salientes.
 *
 * Sin borrado físico: un cliente se revoca (y se reactiva) con motivo y bitácora.
 * Las entregas de webhooks y el uso diario se conservan como historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->json('scopes');
            $table->string('status', 10)->default('active')->comment('active | revoked');
            $table->string('token_prefix', 20)->comment('Parte visible del token (mrc_xxxxxxxx)');
            $table->string('token_hash', 64)->unique()->comment('SHA-256 del token completo');
            $table->timestamp('token_rotated_at')->nullable();
            $table->json('allowed_ips')->nullable()->comment('IP o rangos CIDR permitidos; vacío = cualquiera');
            $table->unsignedSmallInteger('rate_limit_per_minute')->nullable()->comment('Nulo = valor de config/integrations.php');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->unsignedBigInteger('request_count')->default(0);
            $table->foreignId('responsible_user_id')->constrained('users')->restrictOnDelete()
                ->comment('Usuario responsable: sus permisos y su alcance limitan lo que el token puede hacer');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 255)->nullable();
            $table->boolean('webhook_enabled')->default(false);
            $table->string('webhook_url', 500)->nullable();
            $table->text('webhook_secret')->nullable()->comment('Cifrado con APP_KEY');
            $table->json('webhook_events')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('integration_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('integration_client_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('event', 60);
            $table->json('payload');
            $table->boolean('is_test')->default(false);
            $table->string('status', 12)->default('pending')->comment('pending | delivered | failed');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('response_excerpt', 500)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['integration_client_id', 'created_at'], 'iwd_client_created_index');
            $table->index(['status', 'next_attempt_at'], 'iwd_status_next_index');
        });

        Schema::create('integration_client_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_client_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('writes')->default(0);
            $table->unique(['integration_client_id', 'date']);
        });

        // Permisos del módulo «Sistemas conectados» (PermissionCatalog `api_clients`) para los
        // roles existentes; las organizaciones nuevas los reciben del catálogo. Idempotente.
        $now = now();
        $ids = [];
        foreach (['api_clients.view', 'api_clients.manage'] as $name) {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            $ids[] = $id ?? DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        }
        $roles = ['Administrador general', 'Administrador de plataforma', 'Administrador RH'];
        foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
            foreach ($ids as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_client_usage');
        Schema::dropIfExists('integration_webhook_deliveries');
        Schema::dropIfExists('integration_clients');
    }
};
