<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::with('roles');

        if ($request->filled('q')) {
            $term = '%'.mb_strtolower(addcslashes((string) $request->input('q'), '%_')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->whereRaw('LOWER(full_name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$term]);
            });
        }

        if ($request->filled('role')) {
            $role = (string) $request->input('role');
            $query->whereHas('roles', fn ($sub) => $sub->where('name', $role));
        }

        if ($request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '') {
            $isActive = filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));

        $paginator = $query->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn (User $u) => UserController::formatUser($u))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::with('roles')->find($id);
        if (! $user) {
            return response()->json(['detail' => 'User not found'], 404);
        }

        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        if ($actor->id === $user->id && ! $data['is_active']) {
            return response()->json(['detail' => 'You cannot lock your own account.'], 400);
        }

        $user->update(['is_active' => $data['is_active']]);
        $user->load('roles');

        return response()->json(UserController::formatUser($user));
    }

    public function updateRoles(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::with('roles')->find($id);
        if (! $user) {
            return response()->json(['detail' => 'User not found'], 404);
        }

        $data = $request->validate([
            'roles' => 'required|array|min:1',
            'roles.*' => 'string|exists:roles,name',
        ]);

        $roleIds = Role::whereIn('name', $data['roles'])->pluck('id')->all();
        $syncPayload = [];
        foreach ($roleIds as $roleId) {
            $syncPayload[$roleId] = [
                'assigned_at' => now(),
                'assigned_by' => $actor->id,
            ];
        }

        $user->roles()->sync($syncPayload);
        $user->load('roles');

        Notification::create([
            'user_id' => $user->id,
            'type' => 'roles_updated',
            'title' => 'Your roles were updated',
            'body' => 'An administrator updated your roles to: '.implode(', ', $data['roles']).'.',
            'data' => ['roles' => $data['roles'], 'deep_link' => '/profile'],
            'is_read' => false,
        ]);

        return response()->json(UserController::formatUser($user));
    }
}
