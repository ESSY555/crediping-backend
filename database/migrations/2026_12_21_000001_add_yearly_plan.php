<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Plan::query()->updateOrCreate(
            ['code' => 'yearly'],
            [
                'name' => 'Yearly',
                'description' => 'Pay once for a full year. Includes the Business monthly message allowance and team size.',
                'price' => 300000,
                'currency' => 'NGN',
                'interval_days' => 365,
                'utility_quota' => 1343,
                'marketing_quota' => 0,
                'allows_broadcasts' => true,
                'max_team_members' => 5,
                'is_trial_default' => false,
                'is_active' => true,
                'sort_order' => 4,
            ],
        );
    }

    public function down(): void
    {
        $plan = Plan::query()->where('code', 'yearly')->first();
        if (!$plan) {
            return;
        }

        if ($plan->subscriptions()->exists() || $plan->paymentRequestsExist()) {
            $plan->update(['is_active' => false]);
            return;
        }

        $plan->delete();
    }
};
