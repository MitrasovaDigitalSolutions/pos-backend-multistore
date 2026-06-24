<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Member::query();

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode', 'ilike', "%{$search}%")
                    ->orWhere('nama', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhere('nomor_telepon', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['kode', 'nama', 'email', 'nomor_telepon', 'poin', 'status', 'created_at'];

        if (in_array($sortBy, $allowedSort, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        $members = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($members);
    }

    public function all(): JsonResponse
    {
        $members = Member::where('status', 'active')->orderBy('nama', 'asc')->get();

        return $this->responseSuccess($members, 'List all members fetched.');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode' => 'nullable|string|max:50|unique:members,kode',
            'nama' => 'required|string|max:255',
            'email' => 'nullable|email|max:255|unique:members,email',
            'nomor_telepon' => 'nullable|string|max:50|unique:members,nomor_telepon',
            'alamat' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'poin' => 'nullable|integer|min:0',
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $validated['kode'] = $validated['kode'] ?? $this->generateCode();
        $validated['poin'] = $validated['poin'] ?? 0;
        $validated['status'] = $validated['status'] ?? 'active';

        $member = Member::create($validated);

        ActivityLog::log(
            'create_member',
            "Member '{$member->nama}' was created.",
            $member,
            ['new' => $member->toArray()]
        );

        return $this->responseSuccess($member, 'Member berhasil ditambahkan.', 201);
    }

    public function show(string $id): JsonResponse
    {
        $member = Member::find($id);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($member, 'Detail member fetched.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $member = Member::find($id);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'kode' => ['nullable', 'string', 'max:50', Rule::unique('members', 'kode')->ignore($member->uid)],
            'nama' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('members', 'email')->ignore($member->uid)],
            'nomor_telepon' => ['nullable', 'string', 'max:50', Rule::unique('members', 'nomor_telepon')->ignore($member->uid)],
            'alamat' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'poin' => 'nullable|integer|min:0',
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $oldData = array_intersect_key($member->getOriginal(), $validated);

        $member->update($validated);

        $changes = $member->getChanges();

        if (! empty($changes)) {
            ActivityLog::log(
                'update_member',
                "Member '{$member->nama}' was updated.",
                $member,
                [
                    'old' => array_intersect_key($oldData, $changes),
                    'new' => $changes,
                ]
            );
        }

        return $this->responseSuccess($member, 'Member berhasil diperbarui.');
    }

    public function destroy(string $id): JsonResponse
    {
        $member = Member::find($id);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        $memberName = $member->nama;
        $oldData = $member->toArray();

        $member->delete();

        ActivityLog::log(
            'delete_member',
            "Member '{$memberName}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Member berhasil dihapus.');
    }

    public function changeStatus(Request $request, string $id): JsonResponse
    {
        $member = Member::find($id);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $oldStatus = $member->status;
        $member->update(['status' => $validated['status']]);

        ActivityLog::log(
            'change_member_status',
            "Member '{$member->nama}' status changed from {$oldStatus} to {$member->status}.",
            $member,
            ['old' => ['status' => $oldStatus], 'new' => ['status' => $member->status]]
        );

        return $this->responseSuccess($member, 'Status member berhasil diperbarui.');
    }

    public function updatePoints(Request $request, string $id): JsonResponse
    {
        $member = Member::find($id);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in(['add', 'subtract'])],
            'points' => 'required|integer|min:1',
            'note' => 'nullable|string|max:255',
        ]);

        $oldPoints = (int) $member->poin;
        $points = (int) $validated['points'];
        $newPoints = $validated['type'] === 'add'
            ? $oldPoints + $points
            : max(0, $oldPoints - $points);

        $member->update(['poin' => $newPoints]);

        ActivityLog::log(
            'update_member_points',
            "Member '{$member->nama}' points changed from {$oldPoints} to {$newPoints}.",
            $member,
            [
                'old' => ['poin' => $oldPoints],
                'new' => ['poin' => $newPoints],
                'type' => $validated['type'],
                'points' => $points,
                'note' => $validated['note'] ?? null,
            ]
        );

        return $this->responseSuccess($member, 'Poin member berhasil diperbarui.');
    }

    private function generateCode(): string
    {
        $lastMember = Member::where('kode', 'like', 'MBR%')->orderByDesc('id')->first();
        $lastNumber = $lastMember ? (int) substr($lastMember->kode, 3) : 0;

        do {
            $lastNumber++;
            $code = 'MBR' . str_pad((string) $lastNumber, 6, '0', STR_PAD_LEFT);
        } while (Member::where('kode', $code)->exists());

        return $code;
    }
}