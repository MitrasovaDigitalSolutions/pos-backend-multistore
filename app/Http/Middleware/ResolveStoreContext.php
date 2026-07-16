<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveStoreContext
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('multistore.enabled', false)) {
            $user = $request->user();
            if ($user) {
                app()->instance(StoreContext::class, new StoreContext(new \App\Models\Store([
                    'uid' => $user->store_uid,
                    'nama' => $user->store_uid,
                ])));
            }
            return $next($request);
        }

        $user = $request->user();
        if (!$user) {
            abort(401);
        }

        $isAdmin = $user->hasRole('admin');

        $userStores = $user->stores()->pluck('store_uid')->all();

        if (empty($userStores) && !$isAdmin) {
            abort(403, 'User is not assigned to any store.');
        }

        $headerStoreUid = $request->header('X-Store-UID');

        if ($headerStoreUid) {
            if (!$isAdmin && !in_array($headerStoreUid, $userStores, true)) {
                abort(403, 'Access denied for the requested store.');
            }
            $activeStoreUid = $headerStoreUid;
        } elseif ($isAdmin) {
            // ponytail: admin without explicit header defaults to central store, fallback first active
            $activeStoreUid = Store::where('is_active', true)->orderByDesc('is_central')->value('uid')
                ?? abort(400, 'No active store available.');
        } elseif (count($userStores) === 1) {
            $activeStoreUid = $userStores[0];
        } else {
            abort(400, 'X-Store-UID header is required for multi-store users.');
        }

        $store = Store::where('uid', $activeStoreUid)
            ->where('is_active', true)
            ->first();

        if (!$store) {
            abort(404, 'Store not found or inactive.');
        }

        app()->instance(StoreContext::class, new StoreContext($store));

        return $next($request);
    }
}
