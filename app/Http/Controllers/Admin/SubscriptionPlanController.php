<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionPlanController extends Controller
{
    /**
     * List all subscription plans for admin management.
     */
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search') ?? $request->query('q') ?? $request->query('query');
        $isActive = $request->query('is_active');

        $query = SubscriptionPlan::query()
            ->orderBy('sort_order')
            ->orderBy('price_month')
            ->orderBy('id');

        if (! empty($search)) {
            $term = trim((string) $search);
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            });
        }

        if ($isActive !== null && $isActive !== '') {
            $query->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN));
        }

        $plans = $query->get();

        return response()->json([
            'data' => $plans,
            'total' => $plans->count(),
        ]);
    }

    /**
     * List active subscription plans for public/professional consumption.
     */
    public function publicIndex(): JsonResponse
    {
        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('price_month')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $plans,
            'total' => $plans->count(),
        ]);
    }

    /**
     * Create a new subscription plan with prices for 1 month, 3 months, and 1 year.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:subscription_plans,name'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_month' => ['required', 'numeric', 'min:0'],
            'price_3_months' => ['required', 'numeric', 'min:0'],
            'price_year' => ['required', 'numeric', 'min:0'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $features = isset($validated['features'])
            ? array_values(array_filter(array_map('trim', $validated['features']), fn ($f) => $f !== ''))
            : [];

        $plan = SubscriptionPlan::create([
            'name' => trim($validated['name']),
            'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
            'price_month' => (float) $validated['price_month'],
            'price_3_months' => (float) $validated['price_3_months'],
            'price_year' => (float) $validated['price_year'],
            'features' => $features,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        return response()->json($plan, 201);
    }

    /**
     * Display a single subscription plan.
     */
    public function show(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        return response()->json($subscriptionPlan);
    }

    /**
     * Update an existing subscription plan.
     */
    public function update(Request $request, SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:120',
                Rule::unique('subscription_plans', 'name')->ignore($subscriptionPlan->id),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_month' => ['sometimes', 'required', 'numeric', 'min:0'],
            'price_3_months' => ['sometimes', 'required', 'numeric', 'min:0'],
            'price_year' => ['sometimes', 'required', 'numeric', 'min:0'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = trim($validated['name']);
        }

        if (array_key_exists('description', $validated)) {
            $validated['description'] = $validated['description'] !== null
                ? trim((string) $validated['description'])
                : null;
        }

        if (isset($validated['features'])) {
            $validated['features'] = array_values(
                array_filter(array_map('trim', $validated['features']), fn ($f) => $f !== '')
            );
        }

        $subscriptionPlan->update($validated);

        return response()->json($subscriptionPlan->fresh());
    }

    /**
     * Delete a subscription plan.
     */
    public function destroy(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $subscriptionPlan->delete();

        return response()->json([
            'message' => 'Plan d\'abonnement supprimé avec succès.',
        ]);
    }
}
