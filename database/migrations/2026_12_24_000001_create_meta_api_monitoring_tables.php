<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_api_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('whatsapp_connection_id')->nullable()->constrained('whatsapp_connections')->nullOnDelete();
            $table->string('waba_id', 64)->nullable();
            $table->string('phone_number_id', 64)->nullable();
            $table->string('method', 10);
            $table->string('endpoint', 120);
            $table->string('family', 60);
            $table->string('priority', 20)->default('standard');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->boolean('success')->default(false);
            $table->boolean('rate_limited')->default(false);
            $table->boolean('cache_hit')->default(false);
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->string('recovery_status', 20)->default('none');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['endpoint', 'created_at']);
            $table->index(['family', 'created_at']);
            $table->index(['business_id', 'created_at']);
            $table->index(['whatsapp_connection_id', 'created_at']);
            $table->index(['rate_limited', 'created_at']);
            $table->index(['success', 'created_at']);
        });

        Schema::create('meta_api_usage_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('family', 60);
            $table->string('scope_type', 30);
            $table->string('scope_key', 80);
            $table->unsignedTinyInteger('call_count')->nullable();
            $table->unsignedTinyInteger('total_cputime')->nullable();
            $table->unsignedTinyInteger('total_time')->nullable();
            $table->unsignedTinyInteger('usage_percent')->nullable();
            $table->unsignedInteger('estimated_time_to_regain')->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('recorded_at');

            $table->unique(['family', 'scope_type', 'scope_key']);
            $table->index(['recorded_at']);
        });

        Schema::create('meta_api_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('severity', 20);
            $table->string('type', 60);
            $table->string('title', 160);
            $table->string('description', 500);
            $table->string('endpoint', 120)->nullable();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('whatsapp_connection_id')->nullable()->constrained('whatsapp_connections')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->string('fingerprint', 80);
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['fingerprint', 'status']);
        });

        Schema::create('meta_api_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->string('component', 60)->unique();
            $table->string('status', 20);
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_api_heartbeats');
        Schema::dropIfExists('meta_api_alerts');
        Schema::dropIfExists('meta_api_usage_snapshots');
        Schema::dropIfExists('meta_api_requests');
    }
};
