<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\AppSetting;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

class StoreController extends Controller
{
    /**
     * Ensure the requesting user is a member of the store.
     * Prevents cross-store user management by admins not assigned to that store.
     */
    private function assertMemberOf(Request $request, string $storeUid): void
    {
        if ($request->user()->hasRole('admin')) {
            return;
        }

        $isMember = $request->user()->stores()->where('store_uid', $storeUid)->exists();
        if (!$isMember) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $query = Store::query()->withCount('users');

        // Search
        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nama', 'ilike', "%{$keyword}%")
                  ->orWhere('alamat', 'ilike', "%{$keyword}%")
                  ->orWhere('telepon', 'ilike', "%{$keyword}%");
            });
        }

        // Filter
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->has('is_central')) {
            $query->where('is_central', $request->boolean('is_central'));
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSortColumns = ['nama', 'is_active', 'is_central', 'users_count', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        // Return paginated or all
        if ($request->boolean('all')) {
            $stores = $query->get();
            return $this->responseSuccess($stores, 'Daftar toko berhasil dimuat.');
        }

        $stores = $query->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($stores);
    }

    public function store(Request $request): JsonResponse
    {
        // Gating: Toko ke-2 dan seterusnya memerlukan add-on multi_store
        if (Store::count() >= 1 && !app(\App\Services\LicenseClientService::class)->hasAddon('multi_store')) {
            return response()->json([
                'status' => 'error',
                'message' => "Fitur Multi-Store membutuhkan add-on 'multi_store' yang aktif.",
            ], 403);
        }

        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'uid' => 'nullable|string|max:36',
            'alamat' => 'nullable|string',
            'telepon' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'is_central' => 'nullable|boolean',
        ]);

        $uid = $validated['uid'] ?? (string) Str::uuid();
        $isCentral = $validated['is_central'] ?? false;

        // ponytail: only one central store allowed; demote others if this becomes central
        if ($isCentral) {
            Store::where('is_central', true)->update(['is_central' => false]);
        }

        $store = Store::create([
            'uid' => $uid,
            'nama' => $validated['nama'],
            'alamat' => $validated['alamat'] ?? null,
            'telepon' => $validated['telepon'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'is_central' => $isCentral,
        ]);

        $prev = App::bound(StoreContext::class) ? App::make(StoreContext::class) : null;
        
        (new StoreSeeder())->seed($store);
        
        if ($prev) {
            App::instance(StoreContext::class, $prev);
        } else {
            App::forgetInstance(StoreContext::class);
        }

        $user = $request->user();
        $store->users()->syncWithoutDetaching([$user->uid]);
        if (empty($user->store_uid)) {
            $user->store_uid = $store->uid;
            $user->save();
        }

        return response()->json($store, 201);
    }

    public function show(Request $request, string $store_uid): JsonResponse
    {
        $store = Store::with('users')->findOrFail($store_uid);
        return response()->json($store);
    }

    public function update(Request $request, string $store_uid): JsonResponse
    {
        $this->assertMemberOf($request, $store_uid);
        $store = Store::findOrFail($store_uid);
        
        $validated = $request->validate([
            'nama' => 'sometimes|string|max:255',
            'alamat' => 'sometimes|nullable|string',
            'telepon' => 'sometimes|nullable|string',
            'is_active' => 'sometimes|boolean',
            'is_central' => 'sometimes|boolean',
        ]);

        // ponytail: only one central store allowed; demote others if this becomes central
        if (!empty($validated['is_central']) && $validated['is_central']) {
            Store::where('is_central', true)
                ->where('uid', '!=', $store->uid)
                ->update(['is_central' => false]);
        }

        $store->update($validated);

        // Sync AppSettings when store info changes
        $prev = App::bound(StoreContext::class) ? App::make(StoreContext::class) : null;
        App::instance(StoreContext::class, new StoreContext($store));

        if (array_key_exists('nama', $validated)) {
            AppSetting::setValue(AppSetting::APP_NAME, $validated['nama']);
        }
        if (array_key_exists('alamat', $validated)) {
            AppSetting::setValue(AppSetting::APP_ADDRESS, $validated['alamat']);
        }
        if (array_key_exists('telepon', $validated)) {
            AppSetting::setValue(AppSetting::APP_PHONE, $validated['telepon']);
        }

        if ($prev) {
            App::instance(StoreContext::class, $prev);
        } else {
            App::forgetInstance(StoreContext::class);
        }

        return response()->json($store);
    }

    public function users(Request $request, string $store_uid): JsonResponse
    {
        $store = Store::findOrFail($store_uid);
        $users = $store->users()->with('roles')->get();
        $users->each(function ($user) {
            $names = $user->roles->pluck('name')->all();
            $user->unsetRelation('roles');
            $user->roles = $names;
        });
        return response()->json($users);
    }

    public function assignUsers(Request $request, string $store_uid): JsonResponse
    {
        $this->assertMemberOf($request, $store_uid);
        $store = Store::findOrFail($store_uid);
        
        $validated = $request->validate([
            'user_uids' => 'required|array',
            'user_uids.*' => 'string|exists:users,uid',
        ]);

        $store->users()->syncWithoutDetaching($validated['user_uids']);
        
        $users = User::whereIn('uid', $validated['user_uids'])->get();
        foreach ($users as $user) {
            if (empty($user->store_uid)) {
                $user->store_uid = $store->uid;
                $user->save();
            }
        }

        $users = $store->users()->with('roles')->get();
        $users->each(function ($user) {
            $names = $user->roles->pluck('name')->all();
            $user->unsetRelation('roles');
            $user->roles = $names;
        });
        return response()->json($users);
    }

    public function detachUser(Request $request, string $store_uid, string $user_uid): JsonResponse
    {
        $this->assertMemberOf($request, $store_uid);
        $store = Store::findOrFail($store_uid);
        $store->users()->detach($user_uid);
        
        return response()->json(['message' => 'detached']);
    }
}
