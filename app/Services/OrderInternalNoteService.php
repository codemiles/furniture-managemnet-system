<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderInternalNote;
use App\Models\OrderInternalNoteReaction;
use App\Models\OrderInternalNoteRecipient;
use App\Models\User;
use App\Support\ErpDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class OrderInternalNoteService
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly ActivityLogger $activityLogger,
    ) {}

    /**
     * All active staff who are permitted to view this order.
     *
     * @return Collection<int, User>
     */
    public function eligibleStaffForOrder(Order $order): Collection
    {
        return User::query()
            ->where('status', UserStatus::Active->value)
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'status'])
            ->filter(fn (User $u): bool => Gate::forUser($u)->allows('view', $order))
            ->values();
    }

    /**
     * Default recipients when replying to a message: original sender + other recipients (excluding replier).
     *
     * @return array<int, int>
     */
    public function defaultReplyRecipients(OrderInternalNote $parent, User $replier): array
    {
        $parent->loadMissing(['order', 'recipients']);
        if (! $parent->order) {
            return [];
        }

        $eligibleIds = $this->eligibleStaffForOrder($parent->order)->pluck('id')->all();

        $ids = array_merge(
            [(int) $parent->author_id],
            $parent->recipients->pluck('user_id')->map(fn ($id): int => (int) $id)->all()
        );

        return array_values(array_unique(array_filter(
            $ids,
            fn (int $id): bool => $id !== (int) $replier->id && in_array($id, $eligibleIds, true)
        )));
    }

    /**
     * Create a new internal message on an order and notify ONLY chosen eligible recipients (never sender).
     *
     * @param  array<int, int|string>  $selectedRecipientIds
     */
    public function createMessage(
        Order $order,
        User $sender,
        ?string $body,
        ?string $voicePath = null,
        ?string $voiceMime = null,
        ?int $voiceDuration = null,
        string $recipientScope = 'everyone',
        array $selectedRecipientIds = [],
        ?int $parentNoteId = null,
    ): OrderInternalNote {
        if (! Gate::forUser($sender)->allows('view', $order)) {
            throw new AuthorizationException('You are not authorized to post internal notes on this order.');
        }

        $cleanBody = filled($body) ? trim((string) $body) : null;
        $cleanVoice = filled($voicePath) ? ltrim(str_replace('\\', '/', trim((string) $voicePath)), '/') : null;

        if ($cleanBody === null && $cleanVoice === null) {
            throw new InvalidArgumentException('Type a message or record a voice note first.');
        }

        if ($cleanBody !== null && mb_strlen($cleanBody) > 2000) {
            throw new InvalidArgumentException('Message must be 2000 characters or fewer.');
        }

        $validParentId = null;
        $parentNote = null;
        if ($parentNoteId !== null) {
            $parentNote = OrderInternalNote::query()
                ->where('order_id', $order->id)
                ->whereKey($parentNoteId)
                ->first();
            if ($parentNote) {
                $validParentId = $parentNote->id;
            }
        }

        $scope = $recipientScope === 'selected' ? 'selected' : 'everyone';
        $eligible = $this->eligibleStaffForOrder($order);
        $eligibleById = $eligible->keyBy('id');

        if ($scope === 'everyone') {
            $recipients = $eligible->filter(fn (User $u): bool => $u->id !== $sender->id)->values();
        } else {
            $wantedIds = array_values(array_unique(array_map('intval', $selectedRecipientIds)));
            $recipients = collect($wantedIds)
                ->filter(fn (int $id): bool => $id !== (int) $sender->id && $eligibleById->has($id))
                ->map(fn (int $id): User => $eligibleById->get($id))
                ->values();
        }

        $note = OrderInternalNote::query()->create([
            'order_id' => $order->id,
            'parent_note_id' => $validParentId,
            'author_id' => $sender->id,
            'author_role' => $sender->role->value,
            'recipient_scope' => $scope,
            'body' => $cleanBody,
            'voice_path' => $cleanVoice,
            'voice_mime' => $cleanVoice ? ($voiceMime ?: 'audio/webm') : null,
            'voice_duration_seconds' => $cleanVoice ? max(1, min(120, (int) ($voiceDuration ?: 1))) : null,
        ]);

        foreach ($recipients as $recipient) {
            OrderInternalNoteRecipient::query()->create([
                'note_id' => $note->id,
                'user_id' => $recipient->id,
            ]);

            $preview = $cleanBody !== null
                ? mb_strimwidth($cleanBody, 0, 120, '...')
                : 'Voice note attached';

            if ($parentNote !== null) {
                $notifTitle = (int) $parentNote->author_id === (int) $recipient->id
                    ? "Replied to your note · {$order->invoice_no}"
                    : "Internal note reply · {$order->invoice_no}";
            } else {
                $notifTitle = "Important internal note · {$order->invoice_no}";
            }

            $this->notificationService->notifyUser(
                $recipient,
                $notifTitle,
                "{$sender->name}: {$preview}",
                'internal_note',
                $order->id,
                mirrorToSuperAdmin: false
            );
        }

        $this->activityLogger->log(
            'INTERNAL_NOTE_ADDED',
            "Added staff internal message on order [{$order->invoice_no}] ({$scope}, {$recipients->count()} recipients).",
            $sender,
            'order',
            $order->id
        );

        return $note->fresh(['author', 'parent.author', 'recipients.user']);
    }

    public function markOrderNotesSeenForUser(Order $order, User $user): void
    {
        $now = now();

        OrderInternalNoteRecipient::query()
            ->where('user_id', $user->id)
            ->whereHas('note', fn ($q) => $q->where('order_id', $order->id)->whereNull('hidden_at'))
            ->whereNull('seen_at')
            ->update(['seen_at' => $now]);

        OrderInternalNoteRecipient::query()
            ->where('user_id', $user->id)
            ->whereHas('note', fn ($q) => $q->where('order_id', $order->id)->whereNull('hidden_at'))
            ->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => $now]);
    }

    public function acknowledgeNoteForUser(OrderInternalNote $note, User $user): void
    {
        $note->loadMissing('order');
        if (! $note->order || ! Gate::forUser($user)->allows('view', $note->order)) {
            throw new AuthorizationException('You are not authorized to view this order.');
        }

        $now = now();
        $row = OrderInternalNoteRecipient::query()
            ->where('note_id', $note->id)
            ->where('user_id', $user->id)
            ->first();

        if ($row) {
            $row->forceFill([
                'seen_at' => $row->seen_at ?? $now,
                'acknowledged_at' => $row->acknowledged_at ?? $now,
            ])->save();
        }

        $this->notificationService->markEntitiesReadForUser($user, ['internal_note'], $note->order_id);
    }

    /**
     * Toggle or switch a Like/Dislike reaction on an internal note and notify the note's author.
     *
     * @return 'like'|'dislike'|null The resulting reaction state (null if removed)
     */
    public function toggleReaction(Order $order, OrderInternalNote $note, User $actor, string $reaction): ?string
    {
        if (! Gate::forUser($actor)->allows('view', $order)) {
            throw new AuthorizationException('You are not authorized to react to internal notes on this order.');
        }

        if (! in_array($reaction, [OrderInternalNoteReaction::LIKE, OrderInternalNoteReaction::DISLIKE], true)) {
            return null;
        }

        $existing = OrderInternalNoteReaction::query()
            ->where('note_id', $note->id)
            ->where('user_id', $actor->id)
            ->first();

        $appliedReaction = null;

        if ($existing && $existing->reaction === $reaction) {
            $existing->delete();
            $appliedReaction = null;
        } elseif ($existing) {
            $existing->update(['reaction' => $reaction]);
            $appliedReaction = $reaction;
        } else {
            OrderInternalNoteReaction::query()->create([
                'note_id' => $note->id,
                'user_id' => $actor->id,
                'reaction' => $reaction,
            ]);
            $appliedReaction = $reaction;
        }

        OrderInternalNoteRecipient::query()
            ->where('note_id', $note->id)
            ->where('user_id', $actor->id)
            ->whereNull('seen_at')
            ->update(['seen_at' => now()]);

        if ($appliedReaction !== null) {
            $note->loadMissing('author');
            $author = $note->author;

            if (
                $author
                && (int) $author->id !== (int) $actor->id
                && $author->isActive()
                && Gate::forUser($author)->allows('view', $order)
            ) {
                $preview = filled($note->body)
                    ? mb_strimwidth((string) $note->body, 0, 100, '...')
                    : 'Voice note';

                $isLike = $appliedReaction === OrderInternalNoteReaction::LIKE;
                $title = $isLike
                    ? "👍 Liked your note · {$order->invoice_no}"
                    : "👎 Disliked your note · {$order->invoice_no}";
                $verb = $isLike ? 'liked' : 'disliked';

                $this->notificationService->notifyUser(
                    $author,
                    $title,
                    "{$actor->name} {$verb} your note: {$preview}",
                    'internal_note',
                    $order->id,
                    mirrorToSuperAdmin: false
                );
            }

            $this->activityLogger->log(
                'INTERNAL_NOTE_REACTION',
                "{$actor->name} reacted ({$appliedReaction}) to internal note #{$note->id} on order [{$order->invoice_no}].",
                $actor,
                'order',
                $order->id
            );
        }

        return $appliedReaction;
    }

    /**
     * Waiting unacknowledged internal notes for the popup queue (oldest first, one at a time in UI).
     * Never returns notes authored by the user, hidden notes, or notes on orders the user cannot view.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingPopupNotesForUser(User $user): array
    {
        $rows = OrderInternalNoteRecipient::query()
            ->with(['note.order', 'note.author'])
            ->where('user_id', $user->id)
            ->whereNull('acknowledged_at')
            ->whereHas('note', function ($q) use ($user): void {
                $q->whereNull('hidden_at')
                    ->where('author_id', '!=', $user->id)
                    ->whereHas('order', fn ($oq) => $oq->whereNull('deleted_at'));
            })
            ->orderBy('id')
            ->limit(15)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $note = $row->note;
            if (! $note || ! $note->order) {
                continue;
            }
            if (! Gate::forUser($user)->allows('view', $note->order)) {
                continue;
            }

            $out[] = [
                'note_id' => $note->id,
                'order_id' => $note->order_id,
                'invoice_no' => $note->order->invoice_no,
                'sender_name' => $note->author?->name ?: 'Staff',
                'sender_role' => $note->roleLabel(),
                'body' => $note->body,
                'voice_url' => filled($note->voice_path) ? route('erp.order-internal-notes.voice', $note) : null,
                'voice_duration' => $note->voice_duration_seconds,
                'time_dhaka' => ErpDate::formatDhaka($note->created_at, 'd M, g:i A'),
                'order_url' => OrderResource::getUrl('view', ['record' => $note->order_id]),
                'reply_url' => OrderResource::getUrl('view', ['record' => $note->order_id]).'?replyNote='.$note->id.'#internal-notes',
                'ack_url' => route('erp.order-internal-notes.ack', $note),
            ];
        }

        return $out;
    }
}
