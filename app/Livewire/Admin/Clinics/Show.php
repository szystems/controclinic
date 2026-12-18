<?php

namespace App\Livewire\Admin\Clinics;

use App\Billing\LiveSubscriptions;
use App\Models\Clinic;
use App\Models\Plan;
use Laravel\Paddle\Subscription;
use Livewire\Component;

class Show extends Component
{
    public Clinic $clinic;

    public string $manualPlanReason = '';

    public function mount(Clinic $clinic): void
    {
        $this->ensureSuperAdmin();
        $this->clinic = $clinic->load(['owner', 'plan', 'users']);
    }

    public function suspend(): void
    {
        $this->ensureSuperAdmin();
        $this->clinic->update(['status' => 'suspended']);
        session()->flash('success', __('admin.clinic_suspended'));
    }

    public function activate(): void
    {
        $this->ensureSuperAdmin();
        $this->clinic->update(['status' => 'active']);
        session()->flash('success', __('admin.clinic_activated'));
    }

    public function changePlan(int $planId): void
    {
        $this->ensureSuperAdmin();
        // Kept for backward compatibility but no longer exposed in UI.
        // Use assignManualPlan() instead.
        $plan = Plan::findOrFail($planId);

        $this->clinic->update([
            'plan_id' => $plan->id,
            'plan_type' => $plan->slug,
            'max_patients' => $plan->max_patients,
            'max_appointments_per_month' => $plan->max_appointments_per_month,
            'max_doctors' => $plan->max_doctors,
            'max_staff' => $plan->max_staff,
            'max_storage_bytes' => $plan->max_storage_bytes,
        ]);

        $this->clinic->refresh();
        session()->flash('success', __('admin.plan_changed', ['plan' => $plan->name]));
    }

    public function getSubscriptionInfoProperty(): ?array
    {
        $subscription = $this->preferredSubscription();

        if (! $subscription) {
            return null;
        }

        $paidPlan = $this->planFromSubscription($subscription);
        $priceId = $subscription->items->first()?->price_id;
        $isYearly = $paidPlan && $priceId === $paidPlan->paddle_yearly_price_id;

        return [
            'status' => $subscription->status,
            'paddle_id' => $subscription->paddle_id,
            'plan_name' => $paidPlan?->name,
            'price' => $paidPlan ? ($isYearly ? $paidPlan->yearly_price : $paidPlan->monthly_price) : null,
            'cycle' => $isYearly ? 'yearly' : 'monthly',
            'trial_ends_at' => $subscription->trial_ends_at,
            'ends_at' => $subscription->ends_at,
            'paused_at' => $subscription->paused_at,
            'is_live' => $subscription->billing_environment === LiveSubscriptions::ENVIRONMENT,
            'can_cancel' => $subscription->billing_environment === LiveSubscriptions::ENVIRONMENT
                && $subscription->status === Subscription::STATUS_ACTIVE
                && ! $subscription->ends_at,
        ];
    }

    public function cancelSubscription(): void
    {
        $this->ensureSuperAdmin();

        $subscription = $this->preferredSubscription();

        if (! $subscription || $subscription->billing_environment !== LiveSubscriptions::ENVIRONMENT) {
            session()->flash('error', __('admin.subscription_not_live'));

            return;
        }

        if ($subscription->status !== Subscription::STATUS_ACTIVE || $subscription->ends_at) {
            return;
        }

        try {
            $subscription->cancel();
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', __('admin.subscription_cancel_failed'));

            return;
        }

        activity()
            ->causedBy(auth()->user())
            ->performedOn($this->clinic)
            ->withProperties(['paddle_id' => $subscription->paddle_id])
            ->log('subscription_canceled');

        session()->flash('success', __('admin.subscription_canceled'));
    }

    private function preferredSubscription(): ?Subscription
    {
        return $this->clinic->subscriptions()
            ->orderByRaw('case when billing_environment = ? then 0 else 1 end', [LiveSubscriptions::ENVIRONMENT])
            ->latest('id')
            ->first();
    }

    public function assignManualPlan(int $planId): void
    {
        $this->ensureSuperAdmin();
        $this->validate([
            'manualPlanReason' => 'required|string|max:500',
        ]);

        $plan = Plan::findOrFail($planId);

        if ($plan->is_free) {
            return;
        }

        $this->clinic->update([
            'is_manual_plan' => true,
            'manual_plan_reason' => $this->manualPlanReason,
            'trial_ends_at' => null,
        ]);
        $this->clinic->applyPlan($plan, activate: $this->clinic->status !== 'suspended');

        $this->manualPlanReason = '';
        $this->clinic->refresh();
        session()->flash('success', __('admin.manual_plan_assigned', ['plan' => $plan->name]));
    }

    public function removeManualPlan(): void
    {
        $this->ensureSuperAdmin();

        if (! $this->clinic->isCourtesyPlan()) {
            return;
        }

        $subscription = $this->preferredSubscription();
        $hasLiveSubscription = $subscription
            && $subscription->billing_environment === LiveSubscriptions::ENVIRONMENT
            && in_array($subscription->status, LiveSubscriptions::openStatuses(), true);

        if ($hasLiveSubscription) {
            $paidPlan = $this->planFromSubscription($subscription);

            if (! $paidPlan) {
                session()->flash('error', __('admin.could_not_restore_paddle_plan'));

                return;
            }

            $this->clinic->update([
                'is_manual_plan' => false,
                'manual_plan_reason' => null,
            ]);
            $this->clinic->applyPlan($paidPlan, activate: $this->clinic->status !== 'suspended');
            $this->clinic->refresh();
            session()->flash('success', __('admin.manual_plan_removed'));

            return;
        }

        $freePlan = Plan::getFreePlan();

        if (! $freePlan) {
            session()->flash('error', __('admin.could_not_return_to_free'));

            return;
        }

        $this->clinic->update([
            'is_manual_plan' => true,
            'manual_plan_reason' => null,
            'trial_ends_at' => null,
        ]);
        $this->clinic->applyPlan($freePlan, activate: $this->clinic->status !== 'suspended');
        $this->clinic->refresh();
        session()->flash('success', __('admin.returned_to_free'));
    }

    private function planFromSubscription(Subscription $subscription): ?Plan
    {
        $priceId = $subscription->items->first()?->price_id;

        return $priceId ? Plan::findByPaddlePriceId($priceId) : null;
    }

    private function ensureSuperAdmin(): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);
    }

    public function getPatientsCountProperty(): int
    {
        return $this->clinic->patients()->count();
    }

    public function getAppointmentsThisMonthProperty(): int
    {
        return $this->clinic->appointments()
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();
    }

    public function render()
    {
        return view('livewire.admin.clinics.show', [
            'patientsCount' => $this->patientsCount,
            'appointmentsThisMonth' => $this->appointmentsThisMonth,
            'plans' => Plan::active()->ordered()->get(),
            'subscriptionInfo' => $this->subscriptionInfo,
        ])->layout('layouts.admin');
    }
}
