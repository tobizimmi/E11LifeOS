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
 * Taking back marks and moves, finishing to-dos, newsletters and older mails for the app.
 * One mailbox that fails does not stop the others; its message is in `errors`.
 */
class MailBatchController extends ApiController
{
    /** @var list<string> */
    private array $errors = [];

    /**
     * Takes marks back. `items` is what `mail/messages/bulk` or marking a single mail answered under `undo`.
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

        // A decision about one conversation counted as a habit of the sender, several at once did not.
        $single = $messages->unique(fn (MailMessage $message): string => $message->thread_key ?: (string) $message->id)->count() === 1;

        foreach ($items as $index => $item) {
            $message = $messages->get($item['id']);

            if (! $message) {
                continue;
            }

            $before = MailMark::tryFrom((string) ($item['mark'] ?? ''));

            if ($single && $index === 0 && $message->mark && $message->mark !== $before) {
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

        return $this->moved($messages);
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

        return $this->moved(MailThreads::conversations(collect([$model])));
    }

    public function newsletters(): JsonResponse
    {
        return $this->ok(MailNewsletters::senders(array_values($this->accounts()->pluck('id')->all()))->all());
    }

    public function archiveSender(Request $request): JsonResponse
    {
        $hash = $request->validate(['hash' => ['required', 'string', 'max:128']])['hash'];
        $messages = $this->accounts()->pluck('id')->flatMap(fn (int $id): Collection => MailNewsletters::inInbox($id, $hash)->toBase());

        return $this->moved($messages);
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
     * @param  Collection<int, MailMessage>  $messages
     */
    private function moved(Collection $messages): JsonResponse
    {
        $accountIds = $messages->pluck('mail_account_id')->unique()->values();
        $last = (int) MailMove::query()->max('id');
        $count = $this->perAccount($accountIds, fn (MailAccount $account): int => app(MailTidy::class)->move($account, $messages, null));
        $moves = MailMove::query()->whereIn('mail_account_id', $accountIds)->where('id', '>', $last)->where('automatic', false)->whereNotNull('message_id')->pluck('id')->all();

        return $this->ok(['done' => $count, 'moves' => $moves, 'errors' => $this->errors]);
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
        return MailMessage::query()->forUser($this->user(), $this->householdId())->withoutBody();
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404))->id;
    }
}
