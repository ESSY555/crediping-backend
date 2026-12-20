<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_synced_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_connection_id')->constrained('whatsapp_connections')->cascadeOnDelete();
            $table->string('whatsapp_user_id', 80)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('phone_normalized', 32)->nullable();
            $table->string('name')->nullable();
            $table->string('first_name')->nullable();
            $table->string('username')->nullable();
            $table->string('import_status', 20)->default('pending');
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('import_run_id')->nullable();
            $table->string('last_action', 16)->default('add');
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'whatsapp_user_id']);
            $table->index(['business_id', 'phone_normalized']);
            $table->index(['business_id', 'import_status']);
            $table->index(['business_id', 'import_run_id']);
        });

        Schema::create('whatsapp_contact_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_connection_id')->constrained('whatsapp_connections')->cascadeOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32)->default('queued');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('contacts_received')->default(0);
            $table->unsignedInteger('eligible_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('skipped_existing_count')->default(0);
            $table->unsignedInteger('excluded_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_contact_sync_runs');
        Schema::dropIfExists('whatsapp_synced_contacts');
    }
};
