<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            'starter' => ['name' => 'Starter', 'description' => 'Invoices, payment reminders and receipts over WhatsApp for a small business.', 'price' => 15000, 'utility_quota' => 522, 'max_team_members' => 2, 'sort_order' => 11],
            'business' => ['name' => 'Business', 'description' => 'More monthly messages and a bigger team for a growing business.', 'price' => 30000, 'utility_quota' => 1343, 'max_team_members' => 5, 'sort_order' => 12],
            'professional' => ['name' => 'Professional', 'description' => 'High-volume invoicing and reminders across a large customer base.', 'price' => 60000, 'utility_quota' => 2985, 'max_team_members' => 15, 'sort_order' => 13],
        ];

        foreach ($defaults as $code => $fallback) {
            $plan = Plan::query()->where('code', $code)->first();

            Plan::query()->updateOrCreate(
                ['code' => $code . '-yearly'],
                [
                    'name' => $plan?->name ?? $fallback['name'],
                    'description' => $plan?->description ?? $fallback['description'],
                    'price' => (float) ($plan?->price ?? $fallback['price']) * 12,
                    'currency' => $plan?->currency ?? 'NGN',
                    'interval_days' => 365,
                    'utility_quota' => $plan?->utility_quota ?? $fallback['utility_quota'],
                    'marketing_quota' => $plan?->marketing_quota ?? 0,
                    'allows_broadcasts' => $plan?->allows_broadcasts ?? true,
                    'max_team_members' => $plan?->max_team_members ?? $fallback['max_team_members'],
                    'is_trial_default' => false,
                    'is_active' => $plan?->is_active ?? true,
                    'sort_order' => $fallback['sort_order'],
                ],
            );
        }

        $legacy = Plan::query()->where('code', 'yearly')->first();
        if ($legacy) {
            if ($legacy->subscriptions()->exists() || $legacy->paymentRequestsExist()) {
                $legacy->update(['is_active' => false]);
            } else {
                $legacy->delete();
            }
        }
    }

    public function down(): void
    {
        Plan::query()->whereIn('code', ['starter-yearly', 'business-yearly', 'professional-yearly'])->each(function (Plan $plan) {
            if ($plan->subscriptions()->exists() || $plan->paymentRequestsExist()) {
                $plan->update(['is_active' => false]);
                return;
            }
            $plan->delete();
        });
    }
};
