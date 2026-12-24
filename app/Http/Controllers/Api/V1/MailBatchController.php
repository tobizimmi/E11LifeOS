<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MailMark;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Support\Mail\MailHabits;
use App\Support\Mail\MailMarks;
use App\Support\Mail\MailNewsletters;
use App\Support\Mail\MailSync;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Several mails at once for the app, always with what "Undo" needs, plus newsletters and older mails.
 * One mailbox that fails does not stop the others; its message is in `errors`.
 */
class MailBatchController extends ApiController
{
    private const LIMIT = 100;

    private const TRASH = 'Trash';

    /** @var list<string> */
    private array $errors = [];

    /**
     * Marks, archives, deletes or reads the mails; a list row stands for its whole conversation.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:'.self::LIMIT],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['mark', 'archive', 'trash', 'read'])],
            'mark' => ['nullable', 'required_if:action,mark', Rule::enum(MailMark::class)],
        ]);
        $picked = $this->messages()->whereKey($data['ids'])->latest('date')->get()->toBase();

        if ($data['action'] === 'mark') {
            return $this->mark($picked->where('folder', 'INBOX'), MailMark::from($data['mark']));
        }

        $messages = MailThreads::conversations($picked);

        if ($data['action'] === 'read') {
            $unread = $messages->where('is_read', false);

            return $this->ok(['count' => $this->perAccount($unread->pluck('mail_account_id'), fn (MailAccount $account): int => app(MailTidy::class)->markRead($account, $unread)), 'errors' => $this->errors]);
        }

        return $this->moved($messages, $data['action'] === 'trash' ? self::TRASH : null);
    }

    /**
     * Takes marks back. `items` is what `store` or marking a single mail answered under `undo`.
     */
    public function undoMarks(Request $request): JsonResponse
    {
        $items = $request->validate([
            'items' => ['required', 'array', 'max:500'],
            'items.*.id' => ['required', 'integer'],
            'items.*.mark' => ['nullable', Rule::enum(MailMark::class)],
            'items.*.task' => ['nullable', 'integer'],
        ])['items'];
        $messages = $this->messages()->whereKey(array_column($items, 'id'))->get()->keyBy('id');

        foreach ($items as $item) {
            $message = $messages->get($item['id']);

            if (! $message) {
                continue;
            }

            $before = MailMark::tryFrom((string) ($item['mark'] ?? ''));

            if (count($items) === 1 && $message->mark && $message->mark !== $before) {
                MailHabits::forget($this->user(), $message, $message->mark);
            }

            MailMarks::undo($message, $before, $item['task'] ?? null, $this->user(), $this->householdId());
        }

        return $this->ok(['restored' => $messages->count()]);
    }

    /**
     * Brings moved mails back: the given moves, or everything the app archived by itself in a week.
     */
    public function undoMoves(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required_without:week', 'array', 'max:500'], 'ids.*' => ['integer'], 'week' => ['sometimes', 'boolean']]);
        $moves = MailMove::query()->forUser($this->user(), $this->householdId())->whereNull('undone_at')
            ->when($data['week'] ?? false, fn (Builder $week) => $week->where('automatic', true)->where('created_at', '>=', now()->subWeek())->latest('id')->limit(200), fn (Builder $some) => $some->whereKey($data['ids'] ?? []))
            ->get()->toBase();
        $restored = $this->perAccount($moves->pluck('mail_account_id'), fn (MailAccount $account): int => app(MailTidy::class)->undo($account, $moves));

        return $this->ok(['restored' => $restored, 'errors' => $this->errors]);
    }

    /**
     * Archives everything marked as unimportant right away.
     */
    public function archiveUnimportant(Request $request): JsonResponse
    {
        $account = $request->validate(['account_id' => ['nullable', 'integer']])['account_id'] ?? null;
        $messages = $this->messages()->where('folder', 'INBOX')->where('mark', MailMark::Unimportant->value)->where('is_flagged', false)
            ->when($account, fn (Builder $one) => $one->where('mail_account_id', $account))->limit(200)->get()->toBase();

        return $this->moved($messages, null);
    }

    /**
     * The to-do is done: completes its task and archives the mail.
     */
    public function finish(int $message): JsonResponse
    {
        $model = $this->messages()->where('mark', MailMark::Todo->value)->findOrFail($message);

        if ($model->task && ! $model->task->done) {
            Item::query()->forHousehold($this->householdId())->visibleTo($this->user())->find($model->task_id)?->update(['done' => true]);
        }

        return $this->moved(collect([$model]), null);
    }

    public function newsletters(): JsonResponse
    {
        return $this->ok(MailNewsletters::senders(array_values($this->accounts()->pluck('id')->all()))->all());
    }

    public function archiveSender(Request $request): JsonResponse
    {
        $hash = $request->validate(['hash' => ['required', 'string', 'max:128']])['hash'];
        $messages = $this->accounts()->pluck('id')->flatMap(fn (int $id): Collection => MailNewsletters::inInbox($id, $hash)->toBase());

        return $this->moved($messages, null);
    }

    /**
     * Older mails of the inbox the app does not know yet, so they can be tidied up as well.
     */
    public function loadOlder(int $account): JsonResponse
    {
        $model = $this->accounts()->findOrFail($account);

        try {
            return $this->ok(app(MailSync::class)->backfill($model));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'error' => __('Sync failed: :error', ['error' => mb_substr($exception->getMessage(), 0, 200)])], 502);
        }
    }

    /**
     * Whether the inbox is shown in groups, on the web as well.
     */
    public function setGrouped(Request $request): JsonResponse
    {
        $grouped = (bool) $request->validate(['grouped' => ['required', 'boolean']])['grouped'];
        $this->user()->update(['mail_groups' => $grouped]);

        return $this->ok(['grouped' => $grouped]);
    }

    /**
     * @param  Collection<int, MailMessage>  $picked
     */
    private function mark(Collection $picked, MailMark $target): JsonResponse
    {
        $undo = [];

        // Each to-do is one task, so only the newest mail of a conversation becomes one.
        foreach ($target === MailMark::Todo ? $picked : MailThreads::conversations($picked) as $message) {
            if ($message->mark !== $target) {
                $before = $message->mark?->value;
                $undo[] = ['id' => $message->id, 'mark' => $before, 'task' => MailMarks::set($message, $target, $this->user(), $this->householdId())];
            }
        }

        return $this->ok(['count' => $picked->count(), 'undo' => $undo, 'errors' => []]);
    }

    /**
     * @param  Collection<int, MailMessage>  $messages
     */
    private function moved(Collection $messages, ?string $folder): JsonResponse
    {
        $accountIds = $messages->pluck('mail_account_id')->unique()->values();
        $last = (int) MailMove::query()->max('id');
        $count = $this->perAccount($accountIds, fn (MailAccount $account): int => app(MailTidy::class)->move($account, $messages, $folder));
        $moves = MailMove::query()->whereIn('mail_account_id', $accountIds)->where('id', '>', $last)->where('automatic', false)->whereNotNull('message_id')->pluck('id')->all();

        return $this->ok(['count' => $count, 'move_ids' => $moves, 'errors' => $this->errors]);
    }

    /**
     * @param  Collection<int, int>  $accountIds
     * @param  Closure(MailAccount): int  $action
     */
    private function perAccount(Collection $accountIds, Closure $action): int
    {
        $count = 0;

        foreach ($this->accounts()->whereKey($accountIds->unique()->all())->get() as $account) {
            try {
                $count += $action($account);
            } catch (Throwable $exception) {
                report($exception);
                $this->errors[] = $account->label.': '.mb_substr($exception->getMessage(), 0, 200);
            }
        }

        return $count;
    }

    /**
     * @return Builder<MailAccount>
     */
    private function accounts(): Builder
    {
        return MailAccount::query()->forUser($this->user(), $this->householdId());
    }

    /**
     * @return Builder<MailMessage>
     */
    private function messages(): Builder
    {
        return MailMessage::query()->forUser($this->user(), $this->householdId());
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404))->id;
    }
}
