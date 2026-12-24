<?php

namespace App\Livewire\Concerns;

use App\Enums\MailMark;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Support\Mail\MailMarks;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

/**
 * Several mails of the list at once. Which ones are picked lives in the browser; only the action
 * reaches the server. Needs {@see SortsMail}.
 */
trait PicksMails
{
    /** Rows that can be handled at once. */
    public const PICK_LIMIT = 100;

    /**
     * The moves of the last action on several mails, for "Undo".
     *
     * @var array{flash: string, ids: list<int>}|null
     */
    #[Locked]
    public ?array $lastMoves = null;

    /**
     * @param  array<mixed>  $ids
     */
    public function markMany(array $ids, string $mark): void
    {
        $target = MailMark::tryFrom($mark);
        $picked = $this->picked($ids)->where('folder', 'INBOX');

        if (! $target || $picked->isEmpty()) {
            return;
        }

        $items = [];

        // Each to-do is one task, so only the newest mail of a conversation becomes one.
        foreach ($target === MailMark::Todo ? $picked : MailThreads::conversations($picked) as $message) {
            if ($message->mark !== $target) {
                $before = $message->mark?->value;
                $items[] = ['id' => $message->id, 'mark' => $before, 'task' => MailMarks::set($message, $target, $this->currentUser(), (int) $this->householdId)];
            }
        }

        $this->lastMoveId = null;
        $this->askAlways = null;
        $this->markUndo = $items === [] ? null : ['id' => 0, 'due' => false, 'items' => $items];
        $this->flash = trans_choice(':count mail sorted into “:list”.|:count mails sorted into “:list”.', $picked->count(), ['list' => $target->label()]);
        $this->forgetLists();
    }

    /**
     * @param  array<mixed>  $ids
     */
    public function archiveMany(array $ids): void
    {
        $this->moveMany($ids, null);
    }

    /**
     * @param  array<mixed>  $ids
     */
    public function trashMany(array $ids): void
    {
        $this->moveMany($ids, self::TRASH_FOLDER);
    }

    /**
     * @param  array<mixed>  $ids
     */
    public function readMany(array $ids): void
    {
        $messages = MailThreads::conversations($this->picked($ids))->where('is_read', false);

        foreach ($this->accounts->whereIn('id', $messages->pluck('mail_account_id')) as $account) {
            $this->onAccount($account, fn (): int => app(MailTidy::class)->markRead($account, $messages));
        }

        $this->forgetLists();
    }

    public function undoMany(): void
    {
        $ids = $this->lastMoves['ids'] ?? [];
        $this->lastMoves = null;
        $this->undoMoves(MailMove::query()->forUser($this->currentUser(), (int) $this->householdId)->whereKey($ids)->get()->toBase());
    }

    /**
     * @param  array<mixed>  $ids
     */
    private function moveMany(array $ids, ?string $folder): void
    {
        $messages = MailThreads::conversations($this->picked($ids));
        $accountIds = $messages->pluck('mail_account_id')->unique()->values()->all();
        $last = (int) MailMove::query()->max('id');
        $moved = 0;
        $this->flash = '';

        foreach ($this->accounts->whereIn('id', $accountIds) as $account) {
            $moved += $this->onAccount($account, fn (): int => app(MailTidy::class)->move($account, $messages, $folder));
        }

        $this->lastMoveId = null;
        $this->markUndo = null;
        $this->askAlways = null;

        // An error of one mailbox stays on screen; the others were moved nevertheless.
        if ($moved > 0 && $this->flash === '') {
            $this->flash = $folder === null
                ? trans_choice(':count mail archived.|:count mails archived.', $moved)
                : trans_choice(':count mail moved to the trash.|:count mails moved to the trash.', $moved);
        }

        $moves = MailMove::query()->whereIn('mail_account_id', $accountIds)->where('id', '>', $last)->where('automatic', false)->whereNotNull('message_id')->pluck('id')->all();
        $this->lastMoves = $moves === [] ? null : ['flash' => $this->flash, 'ids' => array_values($moves)];
        $this->forgetLists();
    }

    /**
     * The picked mails that belong to the member.
     *
     * @param  array<mixed>  $ids
     * @return Collection<int, MailMessage>
     */
    private function picked(array $ids): Collection
    {
        $ids = array_slice(array_values(array_filter($ids, is_int(...))), 0, self::PICK_LIMIT);

        return MailMessage::query()->whereIn('mail_account_id', $this->accounts->map(fn (MailAccount $account): int => $account->id))->whereKey($ids)->latest('date')->get()->toBase();
    }
}
