<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->string('onboarding_flow', 32)->default('cloud_api')->after('onboarding_source');
            $table->boolean('is_on_biz_app')->default(false)->after('platform_type');
            $table->timestamp('contacts_sync_requested_at')->nullable()->after('templates_synced_at');
            $table->timestamp('history_sync_requested_at')->nullable()->after('contacts_sync_requested_at');
            $table->timestamp('contacts_synced_at')->nullable()->after('history_sync_requested_at');
            $table->timestamp('history_synced_at')->nullable()->after('contacts_synced_at');
            $table->timestamp('history_share_declined_at')->nullable()->after('history_synced_at');
            $table->string('contacts_sync_request_id', 80)->nullable()->after('history_share_declined_at');
            $table->string('history_sync_request_id', 80)->nullable()->after('contacts_sync_request_id');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('whatsapp_user_id', 80)->nullable()->after('phone_normalized');
            $table->index(['business_id', 'whatsapp_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'whatsapp_user_id']);
            $table->dropColumn('whatsapp_user_id');
        });

        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->dropColumn([
                'onboarding_flow', 'is_on_biz_app',
                'contacts_sync_requested_at', 'history_sync_requested_at',
                'contacts_synced_at', 'history_synced_at', 'history_share_declined_at',
                'contacts_sync_request_id', 'history_sync_request_id',
            ]);
        });
    }
};
