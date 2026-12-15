<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private function formatNotification(Notification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body,
            'data' => $n->data,
            'is_read' => (bool) $n->is_read,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Notification::where('user_id', $user->id);

        if ($request->has('is_read') && $request->input('is_read') !== '' && $request->input('is_read') !== null) {
            $isRead = filter_var($request->input('is_read'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isRead !== null) {
                $query->where('is_read', $isRead);
            }
        }

        $page = max(1, (int) $request->input('page', 1));
        $pageSize = min(100, max(1, (int) $request->input('page_size', 20)));
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        return response()->json([
            'items' => $paginator->getCollection()->map(fn ($n) => $this->formatNotification($n))->values(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();
        $unread = Notification::where('user_id', $user->id)->where('is_read', false)->count();

        return response()->json(['unread' => $unread]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $updated = Notification::where('user_id', $user->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);

        return response()->json(['updated' => $updated]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $notification = Notification::where('user_id', $user->id)->find($id);
        if (! $notification) {
            return response()->json(['detail' => 'Notification not found'], 404);
        }

        $notification->update([
            'is_read' => true,
            'read_at' => $notification->read_at ?? now(),
        ]);

        return response()->json($this->formatNotification($notification));
    }
}
