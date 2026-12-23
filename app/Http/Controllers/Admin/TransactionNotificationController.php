<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FranchiseTransaction;
use App\Notifications\TransactionActivity;
use App\Services\RecordReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;

class TransactionNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $notifications = $request->user()->notifications()->where('type', TransactionActivity::TYPE);
        $unread = (clone $notifications)->whereNull('read_at')->count();
        $items = $notifications->orderByDesc('id')->simplePaginate(15, page: (int) ($filters['page'] ?? 1))
            ->through(fn (DatabaseNotification $notification): array => [
                'id' => $notification->id,
                'title' => $notification->data['title'],
                'transaction_label' => $notification->data['transaction_label'],
                'actor' => $notification->data['actor'],
                'read' => $notification->read_at !== null,
                'created_at' => $notification->created_at->toISOString(),
            ]);

        return response()->json([
            'unread' => $unread,
            'items' => $items->items(),
            'has_more' => $items->hasMorePages(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function markAllAsRead(Request $request): Response
    {
        $request->user()->unreadNotifications()->where('type', TransactionActivity::TYPE)->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function open(Request $request, string $notification, RecordReference $references): RedirectResponse
    {
        $alerts = $request->user()->notifications()->where('type', TransactionActivity::TYPE)->whereKey($notification);
        $alert = (clone $alerts)->firstOrFail();
        $alerts->whereNull('read_at')->update(['read_at' => now()]);

        $transactionId = $alert->data['transaction_id'];
        $transaction = FranchiseTransaction::query()->find($transactionId);
        $page = $transaction?->releasesSticker() ? 'transactions.stickers' : 'transactions.index';

        return to_route($page, [
            'open_transaction' => $references->encrypt('franchise_transactions', $transactionId),
        ], 303);
    }
}
