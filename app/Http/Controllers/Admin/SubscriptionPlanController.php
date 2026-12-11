<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Profession;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionPlanController extends Controller
{
    /**
     * Resolve an array of profession identifiers (numeric IDs or string slugs) into numeric Profession IDs.
     *
     * @param  array<int, mixed>  $rawIdentifiers
     * @return list<int>
     */
    protected function resolveProfessionIds(array $rawIdentifiers): array
    {
        $numericIds = [];
        $slugs = [];

        foreach ($rawIdentifiers as $val) {
            if ($val === null || $val === '') {
                continue;
            }
            if (is_numeric($val)) {
                $numericIds[] = (int) $val;
            } elseif (is_string($val)) {
                $slugs[] = trim($val);
            }
        }

        if (empty($numericIds) && empty($slugs)) {
            return [];
        }

        return Profession::query()
            ->where(function ($q) use ($numericIds, $slugs) {
                if (! empty($numericIds)) {
                    $q->whereIn('id', $numericIds);
                }
                if (! empty($slugs)) {
                    $q->orWhereIn('slug', $slugs);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * List all subscription plans for admin management.
     */
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search') ?? $request->query('q') ?? $request->query('query');
        $isActive = $request->query('is_active');
        $professionId = $request->query('profession_id');

        $query = SubscriptionPlan::query()
            ->with(['professions:id,name,slug', 'profession:id,name,slug'])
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

        if ($professionId !== null && $professionId !== '') {
            $resolvedIds = $this->resolveProfessionIds([$professionId]);
            if (! empty($resolvedIds)) {
                $query->whereHas('professions', fn ($q) => $q->whereIn('professions.id', $resolvedIds));
            } else {
                $query->whereRaw('1 = 0');
            }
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
    public function publicIndex(Request $request): JsonResponse
    {
        $professionId = $request->query('profession_id');

        $query = SubscriptionPlan::query()
            ->where('is_active', true)
            ->with(['professions:id,name,slug', 'profession:id,name,slug'])
            ->orderBy('sort_order')
            ->orderBy('price_month')
            ->orderBy('id');

        if ($professionId !== null && $professionId !== '') {
            $resolvedIds = $this->resolveProfessionIds([$professionId]);
            $query->where(function ($q) use ($resolvedIds) {
                $q->whereDoesntHave('professions');
                if (! empty($resolvedIds)) {
                    $q->orWhereHas('professions', fn ($pq) => $pq->whereIn('professions.id', $resolvedIds));
                }
            });
        }

        $plans = $query->get();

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
            'profession_id' => ['nullable'],
            'profession_ids' => ['nullable', 'array'],
            'profession_ids.*' => ['required'],
        ]);

        $features = isset($validated['features'])
            ? array_values(array_filter(array_map('trim', $validated['features']), fn ($f) => $f !== ''))
            : [];

        $professionIds = [];
        if (array_key_exists('profession_ids', $validated)) {
            $professionIds = $this->resolveProfessionIds($validated['profession_ids'] ?? []);
        } elseif (array_key_exists('profession_id', $validated) && $validated['profession_id'] !== null) {
            $professionIds = $this->resolveProfessionIds([$validated['profession_id']]);
        }

        $plan = SubscriptionPlan::create([
            'name' => trim($validated['name']),
            'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
            'price_month' => (float) $validated['price_month'],
            'price_3_months' => (float) $validated['price_3_months'],
            'price_year' => (float) $validated['price_year'],
            'features' => $features,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 0,
            'profession_id' => $professionIds[0] ?? null,
        ]);

        if (! empty($professionIds)) {
            $plan->professions()->sync($professionIds);
        }

        return response()->json($plan->load(['professions:id,name,slug', 'profession:id,name,slug']), 201);
    }

    /**
     * Display a single subscription plan.
     */
    public function show(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        return response()->json($subscriptionPlan->load(['professions:id,name,slug', 'profession:id,name,slug']));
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
            'profession_id' => ['nullable'],
            'profession_ids' => ['nullable', 'array'],
            'profession_ids.*' => ['required'],
        ]);

        $syncProfessions = false;
        $professionIds = [];
        if (array_key_exists('profession_ids', $validated)) {
            $syncProfessions = true;
            $professionIds = $this->resolveProfessionIds($validated['profession_ids'] ?? []);
            unset($validated['profession_ids']);
            $validated['profession_id'] = $professionIds[0] ?? null;
        } elseif (array_key_exists('profession_id', $validated)) {
            $syncProfessions = true;
            $professionIds = $validated['profession_id'] !== null
                ? $this->resolveProfessionIds([$validated['profession_id']])
                : [];
            $validated['profession_id'] = $professionIds[0] ?? null;
        }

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

        if ($syncProfessions) {
            $subscriptionPlan->professions()->sync($professionIds);
        }

        return response()->json($subscriptionPlan->fresh(['professions:id,name,slug', 'profession:id,name,slug']));
    }

    /**
     * Delete a subscription plan.
     */
    public function destroy(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $subscriptionPlan->delete();

        return response()->json([
            'message' => 'Plan supprimé avec succès.',
        ]);
    }
}
