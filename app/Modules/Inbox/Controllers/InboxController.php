<?php

namespace App\Modules\Inbox\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Models\InboxNotification;
use Illuminate\Http\Request;

class InboxController extends Controller
{
    public function index(Request $request)
    {
        $base = InboxNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $request->user()->tenant_id);

        $items = (clone $base)->latest('created_at')->limit(50)->get();

        // Lossless alert feed: every unread notice, not just the latest page, so
        // an admin never misses a burst of alerts. The client de-duplicates by id
        // to avoid re-alerting on notices it has already surfaced.
        $alerts = (clone $base)
            ->whereNull('read_at')
            ->latest('created_at')
            ->get();

        return response()->json([
            'data'         => $items,
            'alerts'       => $alerts,
            'unread_count' => $alerts->count(),
        ]);
    }

    public function markRead(Request $request, string $id)
    {
        $item = InboxNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $item->forceFill(['read_at' => now()])->save();

        return response()->json(['message' => 'Marked as read.']);
    }

    public function markAllRead(Request $request)
    {
        InboxNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'All marked as read.']);
    }

    public function destroy(Request $request, string $id)
    {
        $item = InboxNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);

        $item->delete();

        return response()->json(['message' => 'Notification removed.']);
    }
}
