<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ActivityLog::query()->with('user');

        // Search
        if ($request->filled('search')) {
            $search = $request->string('search');
            $likeOperator = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($q) use ($search, $likeOperator) {
                $q->where('description', $likeOperator, "%{$search}%")
                  ->orWhere('action', $likeOperator, "%{$search}%")
                  ->orWhereHas('user', function ($userQuery) use ($search, $likeOperator) {
                      $userQuery->where('name', $likeOperator, "%{$search}%");
                  });
            });
        }

        // Filtering
        if ($request->filled('user_uid')) {
            $query->where('user_uid', $request->input('user_uid'));
        }

        if ($request->filled('action')) {
            $query->where('action', $request->string('action'));
        }

        if ($request->filled('module')) {
            $raw = $request->input('module');
            $modules = is_array($raw) ? $raw : array_map('trim', explode(',', (string)$raw));
            $modules = array_filter($modules, fn($m) => $m !== '');
            if (!empty($modules)) {
                $query->where(function ($q) use ($modules) {
                    foreach ($modules as $m) {
                        $q->orWhere('module', 'like', '%,' . $m . ',%');
                    }
                });
            }
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date('date_from')->toDateString());
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date('date_to')->toDateString());
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['created_at', 'action', 'user_uid'];

        if (in_array($sortBy, $allowedSort)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $logs = $query->paginate($request->integer('per_page', 25));

        return $this->responsePaginated($logs);
    }
}
