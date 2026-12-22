<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Support\CurrentHousehold;
use App\Support\Lingo;
use App\Support\NotificationGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NotificationController extends Controller
{
    /** GET /api/notifications */
    public function index(Request $request, CurrentHousehold $current): JsonResponse
    {
        NotificationGenerator::run($current->household, $request->user());

        $items = AppNotification::query()->latest()->limit(60)->get();
        $language = $request->user()->language ?? 'en';

        return response()->json([
            'unread' => AppNotification::query()->whereNull('read_at')->count(),
            'notifications' => $items->map(fn (AppNotification $n) => [
                'id' => $n->id,
                'type' => $n->type,
                'level' => $n->level,
                'title' => Lingo::t($n->title, $n->params ?? [], $language),
                'body' => Lingo::t($n->body, $n->params ?? [], $language),
                'action' => $n->action,
                'read' => $n->read_at !== null,
                'created_at' => $n->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** POST /api/notifications/read-all */
    public function readAll(): JsonResponse
    {
        AppNotification::query()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    /** POST /api/notifications/{id}/read */
    public function read(string $id): JsonResponse
    {
        abort_unless(Str::isUuid($id), 404);
        AppNotification::query()->findOrFail($id)->update(['read_at' => now()]);

        return response()->json(['unread' => AppNotification::query()->whereNull('read_at')->count()]);
    }
}
