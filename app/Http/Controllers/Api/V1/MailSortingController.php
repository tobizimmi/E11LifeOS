<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Models\MailRule;
use App\Models\MailWait;
use App\Support\Mail\MailForwarder;
use App\Support\Mail\MailHabits;
use App\Support\Mail\MailMarks;
use App\Support\Mail\MailSnooze;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use App\Support\Mail\MailWaits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The self-sorting inbox for the app: groups, snoozing, archive periods, own rules and undoing moves.
 */
class MailSortingController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok([
            'groups' => array_map(fn (MailCategory $category): array => ['key' => $category->value, 'label' => $category->label(), 'default_days' => $category->defaultDays()], MailCategory::cases()),
            'marks' => array_map(fn (MailMark $mark): array => ['key' => $mark->value, 'label' => $mark->label(), 'icon' => $mark->icon()], MailMark::cases()),
            'modes' => MailTidy::MODES,
            'grouped' => $this->user()->mail_groups !== false,
            'fields' => array_map(fn (string $field): array => ['key' => $field, 'label' => MailRule::fieldLabel($field)], MailRule::FIELDS),
            'actions' => array_map(fn (string $action): array => ['key' => $action, 'label' => MailRule::actionLabel($action)], MailRule::ACTIONS),
            'snooze' => collect(MailSnooze::options())->map(fn (array $option, string $key): array => ['key' => $key, 'label' => $option['label'], 'at' => $option['at']->toIso8601String()])->values()->all(),
            'accounts' => $this->accounts()->orderBy('label')->get()->map(fn (MailAccount $account): array => $this->accountData($account))->all(),
            'rules' => MailRule::query()->where('user_id', $this->user()->id)->latest('id')->get()->map(fn (MailRule $rule): array => $this->ruleData($rule))->all(),
        ]);
    }

    public function group(Request $request, int $message): JsonResponse
    {
        $data = $request->validate(['group' => ['required', Rule::enum(MailCategory::class)], 'always' => ['sometimes', 'boolean']]);
        $model = $this->message($message);
        $category = MailCategory::from($data['group']);
        MailSorter::byHand($model, $category);

        if (($data['always'] ?? false) && filled($model->from_address)) {
            MailSorter::always($this->user(), $model, $category);
        }

        return $this->ok(['group' => $category->value]);
    }

    /**
     * To do, for later or unimportant; empty removes the mark. `due` (today, tomorrow, week) gives the task of a to-do its
     * day, `always` remembers the choice for the sender. `suggest_always` says that the member keeps deciding like this.
     */
    public function mark(Request $request, int $message): JsonResponse
    {
        $data = $request->validate(['mark' => ['nullable', Rule::enum(MailMark::class)], 'due' => ['nullable', Rule::in(array_keys(MailMarks::dueOptions()))], 'always' => ['sometimes', 'boolean']]);
        $model = $this->message($message);
        $mark = MailMark::tryFrom((string) ($data['mark'] ?? ''));
        $before = $model->mark;
        $undo = MailMarks::setConversation($model, $mark, $this->user(), $this->householdId());
        $times = $mark && $mark !== $before ? MailHabits::note($this->user(), $model, $mark) : null;

        if ($before && $before !== $mark) {
            MailHabits::forget($this->user(), $model, $before);
        }

        if ($mark === MailMark::Todo && isset($data['due'])) {
            MailMarks::due($model, $data['due'], $this->user(), $this->householdId());
        }

        if (($data['always'] ?? false) && $mark && filled($model->from_address)) {
            MailSorter::always($this->user(), $model, $mark);
        }

        return $this->ok(['mark' => $mark?->value, 'task_id' => $model->task_id, 'suggest_always' => $times !== null, 'undo' => $undo]);
    }

    /**
     * Several mails at once, each with the conversation it stands for. `action` is a mark (todo, later,
     * unimportant), `unmark`, `read`, `archive` or `trash`; `undo` takes marks back
     * (`mail/marks/undo`), `moves` brings mails back (`mail/moves/undo`), `errors` names mailboxes that failed.
     */
    public function bulk(Request $request): JsonResponse
    {
        $marks = array_column(MailMark::cases(), 'value');
        $data = $request->validate(['ids' => ['required', 'array', 'between:1,100'], 'ids.*' => ['integer'], 'action' => ['required', Rule::in([...$marks, 'unmark', 'read', 'archive', 'trash'])]]);
        $messages = MailMessage::query()->forUser($this->user(), $this->householdId())->whereKey($data['ids'])->withoutBody()->latest('date')->get()->toBase();
        $action = $data['action'];

        if ($action === 'unmark' || in_array($action, $marks, true)) {
            $messages = $messages->where('folder', 'INBOX');
            $target = MailMark::tryFrom($action);
            $undo = $messages->filter(fn (MailMessage $message): bool => $message->mark !== $target)
                ->flatMap(fn (MailMessage $message): array => MailMarks::setConversation($message, $target, $this->user(), $this->householdId()))->values()->all();

            return $this->ok(['done' => $messages->count(), 'failed_accounts' => [], 'moves' => [], 'undo' => $undo, 'errors' => []]);
        }

        $messages = MailThreads::conversations($messages);
        $accounts = $this->accounts()->whereKey($messages->pluck('mail_account_id')->unique())->get();
        $last = (int) MailMove::query()->max('id');
        $done = 0;
        $failed = [];
        $errors = [];

        foreach ($accounts as $account) {
            try {
                $done += $action === 'read' ? app(MailTidy::class)->markRead($account, $messages->where('is_read', false)) : app(MailTidy::class)->move($account, $messages, $action === 'trash' ? 'Trash' : null);
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = $account->id;
                $errors[] = $account->label.': '.mb_substr($exception->getMessage(), 0, 200);
            }
        }

        $moves = $action === 'read' ? [] : MailMove::query()->whereIn('mail_account_id', $accounts->modelKeys())->where('id', '>', $last)->where('automatic', false)->whereNotNull('message_id')->pluck('id')->all();

        return $this->ok(['done' => $done, 'failed_accounts' => $failed, 'moves' => $moves, 'undo' => [], 'errors' => $errors]);
    }

    /**
     * `until` is one of the offered keys or a date; empty shows the mail in the inbox again.
     */
    public function snooze(Request $request, int $message): JsonResponse
    {
        $until = (string) ($request->validate(['until' => ['nullable', 'string', 'max:40']])['until'] ?? '');
        $model = $this->message($message);
        $at = $until === '' ? null : (MailSnooze::parse($until) ?? throw ValidationException::withMessages(['until' => __('Please choose a time in the future.')]));
        MailSnooze::until($model, $at);

        return $this->ok(['snoozed_until' => $at?->toIso8601String()]);
    }

    public function update(Request $request, int $account): JsonResponse
    {
        $tidied = array_map(fn (MailCategory $category): string => $category->value, MailCategory::tidied());
        $tidied[] = MailMark::Unimportant->value;
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(MailTidy::MODES)],
            'days' => ['sometimes', 'array:'.implode(',', $tidied)],
            'days.*' => ['nullable', 'integer', 'between:1,365'],
            'notify' => ['sometimes', 'array'],
            'notify.*' => [Rule::enum(MailCategory::class)],
        ]);
        $model = $this->accounts()->findOrFail($account);
        $model->update(array_filter([
            'tidy_mode' => $data['mode'] ?? null,
            'tidy_days' => isset($data['days']) ? $data['days'] + ($model->tidy_days ?? []) : null,
            'notify_groups' => $data['notify'] ?? null,
        ], fn ($value): bool => $value !== null));

        return $this->ok($this->accountData($model));
    }

    public function tidy(int $account): JsonResponse
    {
        $model = $this->accounts()->findOrFail($account);

        return $this->onServer(fn (): array => ['archived' => app(MailTidy::class)->tidy($model)]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'field' => ['required', Rule::in(MailRule::FIELDS)],
            'value' => ['required', 'string', 'min:2', 'max:200'],
            'group' => ['nullable', 'required_without:actions', Rule::enum(MailCategory::class)],
            'account_id' => ['nullable', 'integer'],
            'actions' => ['nullable', 'array'],
            'actions.*' => [Rule::in(MailRule::ACTIONS)],
            'forward_to' => ['nullable', 'email', 'max:200'],
        ]);
        $forwards = in_array('forward', $data['actions'] ?? [], true);

        if ($forwards && ! MailForwarder::allows($this->user()->id, (string) ($data['forward_to'] ?? ''))) {
            throw ValidationException::withMessages(['forward_to' => __('Please enter an address that is not one of your own mailboxes.')]);
        }

        $account = isset($data['account_id']) ? $this->accounts()->findOrFail($data['account_id']) : null;
        $rule = MailRule::create(['user_id' => $this->user()->id, 'mail_account_id' => $account?->id, 'field' => $data['field'], 'value' => trim($data['value']), 'category' => $data['group'] ?? null, 'actions' => $data['actions'] ?? [], 'forward_to' => $forwards ? mb_strtolower(trim((string) $data['forward_to'])) : null]);
        $this->resort();

        return $this->ok($this->ruleData($rule), 201);
    }

    public function destroyRule(int $rule): JsonResponse
    {
        MailRule::query()->where('user_id', $this->user()->id)->findOrFail($rule)->delete();
        $this->resort();

        return $this->ok();
    }

    public function moves(): JsonResponse
    {
        return $this->ok(MailMove::query()->forUser($this->user(), $this->householdId())->latest('id')->limit(100)->get()->map(fn (MailMove $move): array => [
            'id' => $move->id, 'account_id' => $move->mail_account_id, 'sender' => $move->sender, 'subject' => $move->subject, 'group' => $move->category?->value,
            'to' => $move->to_folder, 'automatic' => $move->automatic, 'at' => $move->created_at?->toIso8601String(), 'undone' => $move->undone_at !== null, 'undoable' => $move->undone_at === null && $move->message_id !== null,
        ])->all());
    }

    public function undo(int $move): JsonResponse
    {
        $model = MailMove::query()->forUser($this->user(), $this->householdId())->with('account')->findOrFail($move);

        return $this->onServer(fn (): array => ['restored' => app(MailTidy::class)->undo($model->account, collect([$model]))]);
    }

    /**
     * Sent mails that still need an answer.
     */
    public function waits(): JsonResponse
    {
        return $this->ok(MailWait::query()->forUser($this->user(), $this->householdId())->orderBy('remind_at')->limit(200)->get()->map($this->waitData(...))->all());
    }

    /**
     * Waits for the answer to a sent mail; `days` is 3, 7 or 14.
     */
    public function storeWait(Request $request, int $message): JsonResponse
    {
        $days = (int) $request->validate(['days' => ['required', Rule::in(MailWaits::DAYS)]])['days'];
        $model = $this->message($message);
        $wait = $model->folder === 'Sent' ? MailWaits::expect($model->account, (string) $model->message_id, (string) $model->to_addresses, $model->subject, $days, $model->date) : null;

        return $this->ok($this->waitData($wait ?? throw ValidationException::withMessages(['message' => __('This only works for sent mails.')])), 201);
    }

    public function destroyWait(int $wait): JsonResponse
    {
        MailWait::query()->forUser($this->user(), $this->householdId())->findOrFail($wait)->delete();

        return $this->ok();
    }

    /**
     * @return array<string, mixed>
     */
    private function waitData(MailWait $wait): array
    {
        $sent = MailMessage::query()->where('mail_account_id', $wait->mail_account_id)->where('message_id', $wait->message_id)->value('id');

        return ['id' => $wait->id, 'message_id' => $sent, 'account_id' => $wait->mail_account_id, 'to' => $wait->recipients, 'subject' => $wait->subject, 'sent_at' => $wait->sent_at->toIso8601String(), 'remind_at' => $wait->remind_at->toIso8601String(), 'overdue' => $wait->isOverdue()];
    }

    /**
     * @param  \Closure(): array<string, int>  $action
     */
    private function onServer(\Closure $action): JsonResponse
    {
        try {
            return $this->ok($action());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'error' => __('The action could not be completed on the server: :error', ['error' => mb_substr($exception->getMessage(), 0, 200)])], 502);
        }
    }

    private function resort(): void
    {
        app(MailSorter::class)->resort(array_values($this->accounts()->pluck('id')->all()));
    }

    /**
     * @return Builder<MailAccount>
     */
    private function accounts()
    {
        return MailAccount::query()->forUser($this->user(), $this->householdId());
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404))->id;
    }

    private function message(int $id): MailMessage
    {
        return MailMessage::query()->forUser($this->user(), $this->householdId())->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountData(MailAccount $account): array
    {
        return [
            'id' => $account->id, 'label' => $account->label, 'mode' => $account->tidy_mode, 'notify' => $account->notifyGroups(), 'due' => $account->tidy_mode === MailTidy::OFF ? 0 : MailTidy::due($account)->count(),
            'preview' => $account->tidy_mode === MailTidy::OFF ? [] : MailTidy::due($account)->oldest('date')->limit(8)->get(MailThreads::COLUMNS)->map(fn (MailMessage $message): array => ['id' => $message->id, 'from' => $message->fromLabel(), 'subject' => $message->subject ?: null, 'date' => $message->date?->toIso8601String()])->all(),
            'days' => collect(MailCategory::tidied())->mapWithKeys(fn (MailCategory $category): array => [$category->value => $account->tidyDays($category)])->all() + [MailMark::Unimportant->value => $account->unimportantDays()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleData(MailRule $rule): array
    {
        return ['id' => $rule->id, 'field' => $rule->field, 'value' => $rule->value, 'group' => $rule->category?->value, 'account_id' => $rule->mail_account_id, 'actions' => $rule->actions ?? [], 'forward_to' => $rule->forward_to, 'hits' => $rule->hits];
    }
}
