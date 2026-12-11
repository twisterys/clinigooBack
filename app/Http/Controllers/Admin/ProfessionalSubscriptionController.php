<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProfessionalProfile;
use App\Models\ProfessionalSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ProfessionalSubscriptionController extends Controller
{
    /**
     * Format a subscription for the admin panel.
     *
     * @return array<string, mixed>
     */
    protected function formatSubscription(ProfessionalSubscription $sub): array
    {
        $profile = $sub->professionalProfile;
        $user = $profile?->user;
        $daysRemaining = null;
        if ($sub->isCurrentlyActive() && $sub->expires_at) {
            $daysRemaining = max(0, (int) now()->diffInDays($sub->expires_at, false));
        }

        return [
            'id' => $sub->id,
            'professional_profile_id' => $sub->professional_profile_id,
            'subscription_plan_id' => $sub->subscription_plan_id,
            'duration' => $sub->duration,
            'price' => (float) $sub->price,
            'status' => $sub->status,
            'is_currently_active' => $sub->isCurrentlyActive(),
            'days_remaining' => $daysRemaining,
            'starts_at' => $sub->starts_at?->toIso8601String(),
            'expires_at' => $sub->expires_at?->toIso8601String(),
            'cancelled_at' => $sub->cancelled_at?->toIso8601String(),
            'notes' => $sub->notes,
            'created_at' => $sub->created_at?->toIso8601String(),
            'professional' => $profile ? [
                'id' => $profile->id,
                'user_id' => $profile->user_id,
                'full_name' => $profile->full_name ?: ($user?->name ?? 'Professionnel'),
                'email' => $user?->email,
                'phone' => $profile->phone,
                'status' => $profile->status?->value,
                'profession_name' => $profile->profession?->name,
            ] : null,
            'plan' => $sub->plan ? [
                'id' => $sub->plan->id,
                'name' => $sub->plan->name,
                'price_month' => (float) $sub->plan->price_month,
                'price_3_months' => (float) $sub->plan->price_3_months,
                'price_year' => (float) $sub->plan->price_year,
            ] : null,
            'managed_by' => $sub->managedBy ? [
                'id' => $sub->managedBy->id,
                'name' => $sub->managedBy->name,
            ] : null,
        ];
    }

    /**
     * List all professional subscriptions with search, status/plan filters, and live KPI counts.
     */
    public function index(Request $request): JsonResponse
    {
        // Auto-expire any active subscriptions whose expires_at is now in the past
        ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => ProfessionalSubscription::STATUS_EXPIRED]);

        $counts = [
            'all' => ProfessionalSubscription::count(),
            'active' => ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_ACTIVE)->count(),
            'expiring_soon' => ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_ACTIVE)
                ->whereNotNull('expires_at')
                ->whereBetween('expires_at', [now(), now()->addDays(7)])
                ->count(),
            'expired' => ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_EXPIRED)->count(),
            'suspended' => ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_SUSPENDED)->count(),
            'cancelled' => ProfessionalSubscription::where('status', ProfessionalSubscription::STATUS_CANCELLED)->count(),
            'total_revenue' => (float) ProfessionalSubscription::whereIn('status', [
                ProfessionalSubscription::STATUS_ACTIVE,
                ProfessionalSubscription::STATUS_EXPIRED,
            ])->sum('price'),
        ];

        $search = trim((string) ($request->query('search') ?? ''));
        $status = (string) ($request->query('status') ?? '');
        $planId = $request->query('plan_id');

        $query = ProfessionalSubscription::with([
            'professionalProfile.user',
            'professionalProfile.profession',
            'plan',
            'managedBy',
        ])->orderByDesc('created_at');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('professionalProfile', function ($pq) use ($search) {
                    $pq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                })->orWhereHas('plan', function ($plq) use ($search) {
                    $plq->where('name', 'like', "%{$search}%");
                });
            });
        }

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($planId !== null && $planId !== '' && is_numeric($planId)) {
            $query->where('subscription_plan_id', (int) $planId);
        }

        $items = $query->get();

        return response()->json([
            'data' => $items->map(fn (ProfessionalSubscription $s) => $this->formatSubscription($s))->values()->all(),
            'counts' => $counts,
        ]);
    }

    /**
     * Admin manually assigns an active subscription to a professional.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'professional_profile_id' => ['required', 'integer', 'exists:professional_profiles,id'],
            'subscription_plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'duration' => ['required', 'string', 'in:month,3_months,year'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User|null $admin */
        $admin = Auth::guard('admin')->user();
        /** @var ProfessionalProfile $profile */
        $profile = ProfessionalProfile::findOrFail($validated['professional_profile_id']);
        /** @var SubscriptionPlan $plan */
        $plan = SubscriptionPlan::findOrFail($validated['subscription_plan_id']);

        $startsAt = isset($validated['starts_at']) ? Carbon::parse($validated['starts_at']) : now();
        $expiresAt = isset($validated['expires_at'])
            ? Carbon::parse($validated['expires_at'])
            : ProfessionalSubscription::computeExpiresAt($startsAt, $validated['duration']);
        $price = array_key_exists('price', $validated) && $validated['price'] !== null
            ? (float) $validated['price']
            : ProfessionalSubscription::priceForDuration($plan, $validated['duration']);

        /** @var ProfessionalSubscription $subscription */
        $subscription = DB::transaction(function () use ($profile, $plan, $validated, $startsAt, $expiresAt, $price, $admin) {
            $profile->subscriptions()
                ->where('status', ProfessionalSubscription::STATUS_ACTIVE)
                ->update([
                    'status' => ProfessionalSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ]);

            $sub = ProfessionalSubscription::create([
                'professional_profile_id' => $profile->id,
                'subscription_plan_id' => $plan->id,
                'duration' => $validated['duration'],
                'price' => $price,
                'status' => $expiresAt->isPast()
                    ? ProfessionalSubscription::STATUS_EXPIRED
                    : ProfessionalSubscription::STATUS_ACTIVE,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
                'managed_by' => $admin?->id,
            ]);

            $profile->syncSubscriptionSummary($sub);

            return $sub;
        });

        $subscription->load(['professionalProfile.user', 'professionalProfile.profession', 'plan', 'managedBy']);

        return response()->json([
            'message' => 'Abonnement attribué avec succès.',
            'subscription' => $this->formatSubscription($subscription),
        ], 201);
    }

    /**
     * Admin changes a subscription's lifecycle status: activate, suspend, cancel, or renew.
     */
    public function updateStatus(Request $request, ProfessionalSubscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:activate,suspend,cancel,renew'],
            'duration' => ['nullable', 'string', 'in:month,3_months,year'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User|null $admin */
        $admin = Auth::guard('admin')->user();
        $action = $validated['action'];
        $profile = $subscription->professionalProfile;

        DB::transaction(function () use ($subscription, $profile, $action, $validated, $admin) {
            $duration = $validated['duration'] ?? $subscription->duration;

            if ($action === 'activate') {
                // Cancel any other active subscription for this profile
                if ($profile) {
                    $profile->subscriptions()
                        ->where('id', '!=', $subscription->id)
                        ->where('status', ProfessionalSubscription::STATUS_ACTIVE)
                        ->update([
                            'status' => ProfessionalSubscription::STATUS_CANCELLED,
                            'cancelled_at' => now(),
                        ]);
                }

                $expiresAt = ($subscription->expires_at && $subscription->expires_at->isFuture())
                    ? $subscription->expires_at
                    : ProfessionalSubscription::computeExpiresAt(now(), $duration);

                $subscription->forceFill([
                    'status' => ProfessionalSubscription::STATUS_ACTIVE,
                    'starts_at' => $subscription->starts_at ?? now(),
                    'expires_at' => $expiresAt,
                    'cancelled_at' => null,
                    'managed_by' => $admin?->id,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $subscription->notes,
                ])->save();
            } elseif ($action === 'suspend') {
                $subscription->forceFill([
                    'status' => ProfessionalSubscription::STATUS_SUSPENDED,
                    'managed_by' => $admin?->id,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $subscription->notes,
                ])->save();
            } elseif ($action === 'cancel') {
                $subscription->forceFill([
                    'status' => ProfessionalSubscription::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'managed_by' => $admin?->id,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $subscription->notes,
                ])->save();
            } elseif ($action === 'renew') {
                $base = ($subscription->expires_at && $subscription->expires_at->isFuture())
                    ? $subscription->expires_at
                    : now();
                $newExpires = ProfessionalSubscription::computeExpiresAt($base, $duration);

                $subscription->forceFill([
                    'duration' => $duration,
                    'status' => ProfessionalSubscription::STATUS_ACTIVE,
                    'expires_at' => $newExpires,
                    'cancelled_at' => null,
                    'managed_by' => $admin?->id,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $subscription->notes,
                ])->save();
            }

            if ($profile) {
                $profile->syncSubscriptionSummary($subscription);
            }
        });

        $subscription->load(['professionalProfile.user', 'professionalProfile.profession', 'plan', 'managedBy']);

        return response()->json([
            'message' => match ($action) {
                'activate' => 'Abonnement activé avec succès.',
                'suspend' => 'Abonnement suspendu.',
                'cancel' => 'Abonnement annulé.',
                'renew' => 'Abonnement renouvelé avec succès.',
            },
            'subscription' => $this->formatSubscription($subscription),
        ]);
    }

    /**
     * Delete a subscription record.
     */
    public function destroy(ProfessionalSubscription $subscription): JsonResponse
    {
        $profile = $subscription->professionalProfile;
        $subscription->delete();

        if ($profile) {
            $profile->syncSubscriptionSummary(null);
        }

        return response()->json([
            'message' => 'Abonnement supprimé avec succès.',
        ]);
    }
}
