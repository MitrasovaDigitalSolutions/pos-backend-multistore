<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserStoreRequest;
use App\Http\Requests\UserUpdateRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\ActivityLog;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /**
     * Role ranking (higher number = more privileged). Used to enforce that an
     * actor may only assign or manage roles at or below their own level.
     */
    private const ROLE_LEVELS = [
        'admin' => 4,
        'manajer_toko' => 3,
        'supervisor' => 2,
        'kasir' => 1,
    ];

    /**
     * The highest role level held by the given user (0 if none recognized).
     */
    private function userLevel(User $user): int
    {
        $level = 0;
        foreach ($user->getRoleNames() as $role) {
            $level = max($level, self::ROLE_LEVELS[$role] ?? 0);
        }

        return $level;
    }

    /**
     * The highest level among a set of role names.
     */
    private function rolesLevel(array $roles): int
    {
        $level = 0;
        foreach ($roles as $role) {
            $level = max($level, self::ROLE_LEVELS[$role] ?? 0);
        }

        return $level;
    }

    /**
     * Ensure the actor may assign the requested roles (none above their level).
     */
    private function assertCanAssignRoles(User $actor, array $roles): void
    {
        if ($this->rolesLevel($roles) > $this->userLevel($actor)) {
            abort(403, 'Anda tidak dapat memberikan role yang lebih tinggi dari role Anda.');
        }
    }

    /**
     * Ensure the actor may manage (modify/deactivate) the target user.
     */
    private function assertCanManage(User $actor, User $target): void
    {
        if ($this->userLevel($target) > $this->userLevel($actor)) {
            abort(403, 'Anda tidak dapat mengelola pengguna dengan role yang lebih tinggi.');
        }
    }

    /**
     * Block deactivating the last remaining active admin.
     */
    private function assertNotLastActiveAdmin(User $target): void
    {
        if (!$target->hasRole('admin')) {
            return;
        }

        $activeAdmins = User::role('admin')->where('status', 'active')->count();
        if ($activeAdmins <= 1) {
            throw ValidationException::withMessages([
                'status' => ['Tidak dapat menonaktifkan admin aktif terakhir.'],
            ]);
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->with(['roles', 'permissions', 'stores']);

        // Scope to active store in multistore mode.
        // Admin may fetch all users when no store header is sent; a store header still scopes them.
        // Non-admin must send X-Store-UID; without it we refuse instead of guessing.
        $storeUid = StoreContext::uid();
        $isAdmin = $request->user()?->hasRole('admin') ?? false;
        if (StoreContext::enabled()) {
            if (!$isAdmin && !$storeUid) {
                abort(400, 'Header X-Store-UID wajib diisi untuk mengambil daftar user.');
            }
            if ($storeUid && !$request->boolean('all_stores')) {
                if (!$isAdmin || $request->header('X-Store-UID')) {
                    $query->whereHas('stores', fn($q) => $q->where('store_uid', $storeUid));
                }
            }
        }

        // Search by name, username, or email
        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'ilike', "%{$keyword}%")
                  ->orWhere('username', 'ilike', "%{$keyword}%")
                  ->orWhere('email', 'ilike', "%{$keyword}%");
            });
        }

        // Filter by role
        if ($request->filled('role')) {
            $role = $request->input('role');
            $query->role($role);
        }

        // Filter by status (active/inactive)
        if ($request->filled('status')) {
            $status = $request->input('status');
            $query->where('status', $status);
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'name');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        
        $allowedSortColumns = ['name', 'username', 'email', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('name', 'asc');
        }

        $users = $query->paginate($request->input('per_page', 15));
        
        // Transform the paginated collection items to UserResource
        $users->getCollection()->transform(fn($user) => new UserResource($user));

        return $this->responsePaginated($users);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(UserStoreRequest $request): JsonResponse
    {
        $this->assertCanAssignRoles($request->user(), $request->roles);

        $user = User::create([
            'name' => $request->name,
            'username' => $request->username,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'status' => $request->status ?? 'active',
            'store_uid' => $request->store_uid,
        ]);

        $user->syncRoles($request->roles);

        // Assign user to the active store in multistore mode
        if (StoreContext::enabled() && StoreContext::uid()) {
            $user->stores()->syncWithoutDetaching([StoreContext::uid()]);
        }

        ActivityLog::log('create_user', "User '{$user->name}' was created.", $user, ['new' => $user->toArray()]);

        return $this->responseSuccess(
            new UserResource($user),
            'User berhasil ditambahkan.',
            201
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user_uid): JsonResponse
    {
        $user_uid->load(['roles', 'permissions', 'stores']);
        return $this->responseSuccess(new UserResource($user_uid), 'Detail user berhasil dimuat.');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UserUpdateRequest $request, User $user_uid): JsonResponse
    {
        $actor = $request->user();
        $this->assertCanManage($actor, $user_uid);
        $this->assertCanAssignRoles($actor, $request->roles);

        // Prevent deactivating the last active admin.
        if ($request->status === 'inactive' && $user_uid->status === 'active') {
            $this->assertNotLastActiveAdmin($user_uid);
        }

        $userData = [
            'name' => $request->name,
            'username' => $request->username,
            'email' => $request->email,
            'status' => $request->status,
            'store_uid' => $request->store_uid,
        ];

        if ($request->filled('password')) {
            $userData['password'] = Hash::make($request->password);
        }

        $oldData = array_intersect_key($user_uid->getOriginal(), $userData);

        $user_uid->update($userData);
        $user_uid->syncRoles($request->roles);

        $changes = $user_uid->getChanges();
        if (!empty($changes)) {
            // Exclude security sensitive fields from JSON properties logs
            unset($changes['password']);
            unset($oldData['password']);
            ActivityLog::log('update_user', "User '{$user_uid->name}' was updated.", $user_uid, [
                'old' => array_intersect_key($oldData, $changes),
                'new' => $changes
            ]);
        }

        return $this->responseSuccess(
            new UserResource($user_uid->fresh(['roles', 'permissions'])),
            'User berhasil diperbarui.'
        );
    }

    /**
     * Remove the specified resource from storage (Deactivate).
     */
    public function destroy(Request $request, User $user_uid): JsonResponse
    {
        $actor = $request->user();

        // Cannot deactivate your own account.
        if ($actor->uid === $user_uid->uid) {
            abort(403, 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }

        $this->assertCanManage($actor, $user_uid);
        $this->assertNotLastActiveAdmin($user_uid);

        // For POS audits, we deactivate rather than hard delete users
        $user_uid->update(['status' => 'inactive']);

        ActivityLog::log('deactivate_user', "User '{$user_uid->name}' was deactivated.", $user_uid);

        return $this->responseSuccess(new UserResource($user_uid), 'User berhasil dinonaktifkan.');
    }
}
