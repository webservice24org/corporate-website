<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Notifications\NotificationVisibility;
use App\Services\Notifications\NotificationFeed;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationVisibility $visibility,private readonly NotificationFeed $feed) {}

    /** @return MorphMany<DatabaseNotification, User> */
    private function visibleNotifications(User $user): MorphMany
    {
        return $this->visibility->visible($user);
    }

    public function feed(Request $request): JsonResponse
    {
        return response()->json($this->feed->summary($request->user()))->header('Cache-Control','private, no-store');
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $notifications = $this->visibleNotifications($user)
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $notifications->through(fn($notification)=>NotificationFeed::format($notification));

        return Inertia::render('ERP/Notifications/Index', [
            'notifications' => $notifications,
            'panel' => $request->query('panel') === 'cms' && ($user->hasRole('super-admin') || $user->can('dashboard.view')) ? 'cms' : 'erp',
            'unreadCount' => $this->visibleNotifications($user)->whereNull('read_at')->count(),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'unread_count' => $this->visibleNotifications($user)
                ->whereNull('read_at')
                ->count(),
        ]);
    }

    public function markRead(Request $request, string $notification): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $item = $this->visibleNotifications($user)
            ->whereKey($notification)
            ->firstOrFail();

        if ($item->read_at === null) {
            $item->markAsRead();
        }

        return back();
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Bulk update only currently visible, unread notifications.
        $this->visibleNotifications($user)
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'All visible notifications marked as read.');
    }
}
