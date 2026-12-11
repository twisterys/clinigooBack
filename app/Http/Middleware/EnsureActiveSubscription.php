<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSubscription
{
    /**
     * Block professionals without an active, non-expired subscription from
     * accessing operational endpoints (dashboard, care requests, visits).
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if (! $user || ! $user->isProfessional()) {
            return response()->json([
                'message' => 'Accès réservé aux professionnels de santé.',
            ], 403);
        }

        $profile = $user->professionalProfile;

        if (! $profile || ! $profile->hasActiveSubscription()) {
            return response()->json([
                'code' => 'SUBSCRIPTION_REQUIRED',
                'message' => 'Un abonnement actif est requis pour accéder à cette fonctionnalité.',
                'subscription_status' => $profile?->subscription_status ?? 'none',
            ], 402);
        }

        return $next($request);
    }
}
