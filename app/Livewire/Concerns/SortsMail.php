<?php

namespace App\Livewire\Concerns;

use App\Enums\MailCategory;
use App\Enums\MailMark;
use App\Models\Item;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailMove;
use App\Models\MailRule;
use App\Support\AiException;
use App\Support\Mail\MailAdvisor;
use App\Support\Mail\MailForwarder;
use App\Support\Mail\MailHabits;
use App\Support\Mail\MailMarks;
use App\Support\Mail\MailNewsletters;
use App\Support\Mail\MailSnooze;
use App\Support\Mail\MailSorter;
use App\Support\Mail\MailSync;
use App\Support\Mail\MailThreads;
use App\Support\Mail\MailTidy;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * The self-sorting inbox of the mail page: groups, archive periods, own rules, newsletters and
 * snoozing. Relies on the page for the accounts, the chosen mailbox and the open mail.
 */
trait SortsMail
{
    /** The group or mark of the inbox on screen. */
    public string $group = 'personal';

    /**
     * After sorting a mail by hand: offer to do the same for the sender from now on.
     *
     * @var array{id: int, sender: string, category: string, times: ?int}|null
     */
    public ?array $askAlways = null;

    /**
     * The mark set last, for "Undo".
     *
     * @var array{id: int, due: bool, items: list<array{id: int, mark: ?string, task: ?int}>}|null
     */
    #[Locked]
    public ?array $markUndo = null;

    /** Going through the group mail by mail. */
    public bool $walking = false;

    public int $walkTotal = 0;

    public int $walked = 0;

    /** The move done last, for "Undo". */
    public ?int $lastMoveId = null;

    public bool $sorting = false;

    /** Mails archived per request; the page asks for the next part by itself. */
    private const TIDY_STEP = 100;

    /** tidy, rules, lists or moves */
    public string $sortingTab = 'tidy';

    /** @var array{field: string, value: string, category: string, account: string, actions: list<string>, forward: string} */
    public array $rule = ['field' => 'sender', 'value' => '', 'category' => 'newsletter', 'account' => '', 'actions' => [], 'forward' => ''];

    // ── Groups ───────────────────────────────────────────────────────
    /**
     * Whether the list is the inbox split into groups.
     */
    #[Computed]
    public function isGrouped(): bool
    {
        return $this->currentUser()->mail_groups !== false && trim($this->search) === '' && ($this->isUnified || $this->folder === 'INBOX') && $this->folder !== MailThreads::SNOOZED;
    }

    private function shownMark(): ?MailMark
    {
        return trim($this->search) === '' && $this->folder === 'INBOX' ? MailMark::tryFrom($this->group) : null;
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function marks(): array
    {
        return MailThreads::marks($this->shownAccountIds());
    }

    private function shownCategory(): ?MailCategory
    {
        return $this->isGrouped && ! $this->shownMark() ? (MailCategory::tryFrom($this->group) ?? MailCategory::Personal) : null;
    }

    /**
     * @return array<string, array{total: int, unread: int}>
     */
    #[Computed]
    public function groups(): array
    {
        return MailThreads::groups($this->shownAccountIds());
    }

    #[Computed]
    public function snoozedCount(): int
    {
        return MailThreads::snoozedCount(array_values($this->accounts->modelKeys()));
    }

    public function showGroup(string $group): void
    {
        $this->group = MailCategory::tryFrom($group)->value ?? MailMark::tryFrom($group)->value ?? 'personal';
        $this->walking = false;
        $this->openId = null;
        $this->shown = self::PAGE;
        $this->forgetLists();
    }

    public function showSnoozed(): void
    {
        $this->showBox($this->selectedAccountId, MailThreads::SNOOZED);
    }

    public function toggleGroups(): void
    {
        $this->currentUser()->update(['mail_groups' => $this->currentUser()->mail_groups === false]);
        $this->forgetLists();
    }

    /**
     * Sorts a mail by hand and offers to remember it for the sender.
     */
    public function moveToGroup(int $id, string $category): void
    {
        $message = $this->ownedMessage($id);
        $target = MailCategory::tryFrom($category);

        if (! $message || ! $target) {
            return;
        }

        MailSorter::byHand($message, $target);
        $this->askAlways = filled($message->from_address) ? ['id' => $message->id, 'sender' => $message->fromLabel(), 'category' => $target->value, 'times' => null] : null;
        $this->markUndo = null;
        $this->forgetLists();
    }

    /**
     * Has the AI look at this one mail, only ever on the member's tap.
     */
    public function askAi(int $id): void
    {
        $message = $this->ownedMessage($id);

        if (! $message || ! MailAdvisor::canAsk($message)) {
            return;
        }

        try {
            app(MailAdvisor::class)->advise($message);
        } catch (AiException $exception) {
            $this->dispatch('toast', message: $exception->getMessage());
        }
    }

    /**
     * Puts the mail where the AI suggested; the member decides, nothing happens by itself.
     */
    public function followAdvice(int $id): void
    {
        $message = $this->ownedMessage($id);
        $target = $message ? MailAdvisor::known($message)['target'] ?? null : null;

        if ($message && $target && MailMark::tryFrom($target)) {
            if ($message->mark?->value !== $target) {
                $this->mark($id, $target);
            }
        } elseif ($message && $target) {
            $this->moveToGroup($id, $target);
        }
    }

    public function dismissAdvice(int $id): void
    {
        if ($message = $this->ownedMessage($id)) {
            MailAdvisor::forget($message);
        }
    }

    /**
     * "Always like this for this sender": a rule for new mails, applied to the ones in the inbox too.
     */
    public function alwaysLikeThis(): void
    {
        $message = $this->askAlways ? $this->ownedMessage($this->askAlways['id']) : null;
        $category = MailCategory::tryFrom($this->askAlways['category'] ?? '') ?? MailMark::tryFrom($this->askAlways['category'] ?? '');
        $this->askAlways = null;
        $this->markUndo = null;

        if (! $message || ! $category || blank($message->from_address)) {
            return;
        }

        MailSorter::always($this->currentUser(), $message, $category);
        $this->flash = __('Mails from :sender are now sorted into “:group”.', ['sender' => $message->fromLabel(), 'group' => $category->label()]);
        $this->forgetLists();
    }

    // ── Marks: to do, for later, unimportant ─────────────────────────
    /**
     * Sorts a mail with one tap and says what happened, with a way back.
     */
    public function mark(int $id, string $mark): void
    {
        $message = $this->ownedMessage($id);
        $target = MailMark::tryFrom($mark);

        if (! $message || ! $target || $message->folder !== 'INBOX') {
            return;
        }

        $next = $this->nextAfter($id);
        $before = $message->mark;
        // A second tap on the same mark removes it, but not while going through the mails.
        $target = $before === $target && ! $this->walking ? null : $target;
        $items = MailMarks::setConversation($message, $target, $this->currentUser(), (int) $this->householdId);
        $task = $items[0]['task'];

        $times = $target && $target !== $before ? MailHabits::note($this->currentUser(), $message, $target) : null;

        if ($before && $before !== $target) {
            MailHabits::forget($this->currentUser(), $message, $before);
        }

        $this->lastMoveId = null;
        $this->markUndo = $target ? ['id' => $id, 'due' => $task !== null, 'items' => $items] : null;
        $this->askAlways = $target && ($times || $target === MailMark::Unimportant) && filled($message->from_address) ? ['id' => $id, 'sender' => $message->fromLabel(), 'category' => $target->value, 'times' => $times] : null;
        $this->flash = match (true) {
            $target === null => __('Mark removed.'),
            $task !== null => __('Saved as a to-do. Until when?'),
            default => $target->done(),
        };

        if ($this->openId === $id && $target) {
            $this->goOn($next);
        }

        $this->forgetLists();
    }

    public function markTodo(int $id): void
    {
        $this->mark($id, MailMark::Todo->value);
    }

    public function markLater(int $id): void
    {
        $this->mark($id, MailMark::Later->value);
    }

    public function markUnimportant(int $id): void
    {
        $this->mark($id, MailMark::Unimportant->value);
    }

    public function undoMark(): void
    {
        $undo = $this->markUndo;
        $items = $undo['items'] ?? [];
        $this->markUndo = null;
        $this->askAlways = null;

        foreach ($items as $item) {
            $message = $this->ownedMessage($item['id']);

            if (! $message) {
                continue;
            }

            if ($undo['id'] === $message->id && $message->mark && $message->mark->value !== $item['mark']) {
                MailHabits::forget($this->currentUser(), $message, $message->mark);
            }

            MailMarks::undo($message, MailMark::tryFrom((string) $item['mark']), $item['task'], $this->currentUser(), (int) $this->householdId);
        }

        if ($items !== []) {
            $this->flash = __('Taken back.');
            $this->forgetLists();
        }
    }

    /**
     * Gives the task of a to-do mail its day: today, tomorrow or next week.
     */
    public function setTodoDue(int $id, string $when): void
    {
        $message = $this->ownedMessage($id);
        $date = $message && $message->mark === MailMark::Todo ? MailMarks::due($message, $when, $this->currentUser(), (int) $this->householdId) : null;

        if (! $date) {
            return;
        }

        $this->flash = __('The task is due on :date.', ['date' => Carbon::parse($date)->isoFormat('dd, D. MMM')]);

        if ($this->markUndo && $this->markUndo['id'] === $id) {
            $this->markUndo['due'] = false;
        } else {
            $this->markUndo = null;
        }

        $this->forgetLists();
    }

    /**
     * The to-do is done: completes its task and archives the mail.
     */
    public function finishTodo(int $id): void
    {
        $message = $this->ownedMessage($id);

        if (! $message || $message->mark !== MailMark::Todo) {
            return;
        }

        if ($message->task && ! $message->task->done) {
            Item::query()->forHousehold((int) $this->householdId)->visibleTo($this->currentUser())->find($message->task_id)?->update(['done' => true]);
        }

        $this->archive($id);
    }

    /**
     * Archives everything marked as unimportant right away.
     */
    public function archiveUnimportant(): void
    {
        $moved = 0;

        foreach ($this->accounts->whereIn('id', $this->shownAccountIds()) as $account) {
            $messages = MailMessage::query()->where('mail_account_id', $account->id)->where('folder', 'INBOX')->where('mark', MailMark::Unimportant->value)->where('is_flagged', false)->withoutBody()->limit(200)->get();
            $moved += $messages->isEmpty() ? 0 : $this->onAccount($account, fn (): int => app(MailTidy::class)->archive($account, $messages));
        }

        $this->reportMoved($moved);
    }

    // ── Going through the mails one by one ───────────────────────────
    /**
     * Opens the first mail of the group; after every decision the next one follows by itself.
     */
    public function startWalking(): void
    {
        $first = $this->messages['rows']->first();

        if ($first) {
            $this->walking = true;
            $this->walked = 0;
            $this->walkTotal = $this->messages['rows']->count();
            $this->open($first['message']->id);
        }
    }

    public function stopWalking(): void
    {
        $this->walking = false;
        $this->close();
    }

    public function skip(int $id): void
    {
        $this->goOn($this->nextAfter($id));
    }

    private function nextAfter(int $id): ?int
    {
        if (! $this->walking) {
            return null;
        }

        $ids = $this->messages['rows']->map(fn (array $row): int => $row['message']->id)->values();
        $position = $ids->search($id);

        return $position === false ? null : $ids->get($position + 1);
    }

    /**
     * After a decision: the next mail, or back to the list.
     */
    private function goOn(?int $next): void
    {
        $this->openId = null;

        if (! $this->walking) {
            return;
        }

        $this->walked++;

        if ($next) {
            // The message about the last mail (with "Undo") stays on screen.
            $always = $this->askAlways;
            $this->open($next);
            $this->askAlways = $always;
        } else {
            $this->walking = false;
            $this->flash = trim($this->flash.' '.__('That was the last one.'));
        }
    }

    // ── Snooze ───────────────────────────────────────────────────────
    public function snooze(int $id, string $until): void
    {
        $message = $this->ownedMessage($id);
        $at = MailSnooze::parse($until);

        if (! $message || $message->folder !== 'INBOX') {
            return;
        }

        if (! $at) {
            $this->flash = __('Please choose a time in the future.');

            return;
        }

        $next = $this->nextAfter($id);
        MailSnooze::until($message, $at);
        $this->lastMoveId = null;
        $this->markUndo = null;
        $this->askAlways = null;
        $this->flash = __('Comes back :when.', ['when' => $at->isoFormat('dd, D. MMM, LT')]);

        if ($this->openId === $id) {
            $this->goOn($next);
        }

        $this->forgetLists();
    }

    public function snoozeTomorrow(int $id): void
    {
        $this->snooze($id, 'tomorrow');
    }

    public function unsnooze(int $id): void
    {
        if ($message = $this->ownedMessage($id)) {
            MailSnooze::until($message, null);
            $this->forgetLists();
        }
    }

    // ── Tidying up ───────────────────────────────────────────────────
    public function openSorting(string $tab = 'tidy'): void
    {
        $this->sorting = true;
        $this->sortingTab = in_array($tab, ['tidy', 'rules', 'lists', 'moves'], true) ? $tab : 'tidy';
        $this->resetErrorBag();
    }

    public function closeSorting(): void
    {
        $this->sorting = false;
        $this->forgetLists();
    }

    /**
     * How many mails are ready for the archive, per account.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function dueCounts(): array
    {
        return $this->accounts->reject(fn (MailAccount $account): bool => $account->tidy_mode === MailTidy::OFF)
            ->mapWithKeys(fn (MailAccount $account): array => [$account->id => MailTidy::due($account)->count()])->all();
    }

    /**
     * The first mails that would be archived, to look at before.
     *
     * @return Collection<int, MailMessage>
     */
    public function duePreview(MailAccount $account): Collection
    {
        return MailTidy::due($account)->oldest('date')->limit(8)->get(MailThreads::COLUMNS)->toBase();
    }

    /**
     * Archives what is due in steps: each request handles a part and the page asks for the next one,
     * so hundreds of mails neither run into a time limit nor block the app for everybody.
     */
    public function tidyNow(?int $accountId = null, int $done = 0): void
    {
        $accounts = ($accountId ? $this->accounts->where('id', $accountId) : $this->accounts->whereIn('id', $this->shownAccountIds()))->where('tidy_mode', '!=', MailTidy::OFF);
        $left = fn (): int => $accounts->sum(fn (MailAccount $account): int => MailTidy::due($account)->count());
        $before = $left();
        $moved = 0;
        $this->flash = '';

        foreach ($accounts as $account) {
            if ($moved < self::TIDY_STEP) {
                $moved += $this->onAccount($account, fn (): int => app(MailTidy::class)->tidy($account, self::TIDY_STEP - $moved));
            }
        }

        $done = max(0, $done) + $moved;
        $after = $left();
        $failed = $this->flash;
        $this->reportMoved($done);

        if ($failed !== '') {
            $this->flash = $failed;
        } elseif ($after > 0 && $after < $before) {
            $this->flash = __(':done archived, :left to go …', ['done' => $done, 'left' => $after]);
            $this->js('$wire.tidyNow('.($accountId ?? 'null').', '.$done.')');
        }
    }

    public function setTidyMode(int $accountId, string $mode): void
    {
        if (($account = $this->accounts->firstWhere('id', $accountId)) && in_array($mode, MailTidy::MODES, true)) {
            $account->update(['tidy_mode' => $mode]);
            $this->forgetLists();
        }
    }

    /**
     * "From now on automatically" for the mailboxes on screen.
     */
    public function tidyAutomatically(): void
    {
        MailAccount::query()->whereKey($this->shownAccountIds())->where('tidy_mode', MailTidy::SUGGEST)->update(['tidy_mode' => MailTidy::AUTO]);
        unset($this->accounts, $this->selectedAccount);
        $this->tidyNow();
    }

    public function setTidyDays(int $accountId, string $category, string $days): void
    {
        $account = $this->accounts->firstWhere('id', $accountId);
        $group = MailCategory::tryFrom($category);

        if ($account && ($category === MailMark::Unimportant->value || ($group && in_array($group, MailCategory::tidied(), true))) && ($days === '' || (ctype_digit($days) && (int) $days >= 1 && (int) $days <= 365))) {
            $account->update(['tidy_days' => [$category => $days === '' ? null : (int) $days] + ($account->tidy_days ?? [])]);
            $this->forgetLists();
        }
    }

    public function toggleNotifyGroup(int $accountId, string $category): void
    {
        $account = $this->accounts->firstWhere('id', $accountId);

        if ($account && MailCategory::tryFrom($category)) {
            $groups = $account->notifyGroups();
            $account->update(['notify_groups' => array_values(in_array($category, $groups, true) ? array_diff($groups, [$category]) : [...$groups, $category])]);
        }
    }

    /**
     * Loads older mails of the inbox the app does not know yet, so they can be tidied up as well.
     */
    public function loadOlder(int $accountId): void
    {
        $account = $this->accounts->firstWhere('id', $accountId);

        if (! $account) {
            return;
        }

        try {
            $result = app(MailSync::class)->backfill($account);
            $this->flash = $result['left'] > 0
                ? __(':count older mails loaded, :left more are on the server.', ['count' => $result['stored'], 'left' => number_format($result['left'], 0, ',', '.')])
                : __(':count older mails loaded. That was all.', ['count' => $result['stored']]);
        } catch (Throwable $exception) {
            $this->flash = __('Sync failed: :error', ['error' => $exception->getMessage()]);
        }

        $this->forgetLists();
    }

    // ── Moves and undo ───────────────────────────────────────────────
    /**
     * @return Collection<int, MailMove>
     */
    #[Computed]
    public function moves(): Collection
    {
        return MailMove::query()->forUser($this->currentUser(), (int) $this->householdId)->with('account')->latest('id')->limit(100)->get()->toBase();
    }

    public function undoMove(int $id): void
    {
        $move = MailMove::query()->forUser($this->currentUser(), (int) $this->householdId)->find($id);

        if ($move) {
            $this->undoMoves(collect([$move]));
        }
    }

    /**
     * Takes back everything the app archived by itself in the last week.
     */
    public function undoWeek(): void
    {
        $this->undoMoves(MailMove::query()->forUser($this->currentUser(), (int) $this->householdId)->where('automatic', true)
            ->whereNull('undone_at')->where('created_at', '>=', now()->subWeek())->latest('id')->limit(200)->get()->toBase());
    }

    /**
     * @param  Collection<int, MailMove>  $moves
     */
    private function undoMoves(Collection $moves): void
    {
        $back = 0;

        foreach ($this->accounts->whereIn('id', $moves->pluck('mail_account_id')) as $account) {
            $back += $this->onAccount($account, fn (): int => app(MailTidy::class)->undo($account, $moves));
        }

        $this->lastMoveId = null;
        $this->flash = $back > 0 ? trans_choice(':count mail is back in the inbox.|:count mails are back in the inbox.', $back) : ($this->flash ?: __('The mail was not found any more.'));
        $this->forgetLists();
    }

    // ── Rules ────────────────────────────────────────────────────────
    /**
     * @return Collection<int, MailRule>
     */
    #[Computed]
    public function rules(): Collection
    {
        return MailRule::query()->where('user_id', $this->currentUser()->id)->latest('id')->get()->toBase();
    }

    public function addRule(): void
    {
        $data = $this->validate([
            'rule.field' => ['required', Rule::in(MailRule::FIELDS)],
            'rule.value' => ['required', 'string', 'min:2', 'max:200'],
            'rule.category' => ['nullable', Rule::enum(MailCategory::class)],
            'rule.account' => ['nullable', Rule::in(array_map('strval', $this->accounts->modelKeys()))],
            'rule.actions' => ['array'],
            'rule.actions.*' => [Rule::in(MailRule::ACTIONS)],
            'rule.forward' => ['nullable', 'email', 'max:200'],
        ], attributes: ['rule.value' => __('Search text'), 'rule.forward' => __('Forward to')])['rule'];
        $forwards = in_array('forward', $data['actions'], true);

        if ($forwards && ! MailForwarder::allows($this->currentUser()->id, (string) $data['forward'])) {
            $this->addError('rule.forward', __('Please enter an address that is not one of your own mailboxes.'));

            return;
        }

        if (blank($data['category']) && $data['actions'] === []) {
            $this->addError('rule.category', __('Choose a group or an action.'));

            return;
        }

        MailRule::create([
            'user_id' => $this->currentUser()->id, 'mail_account_id' => $data['account'] ?: null, 'field' => $data['field'], 'value' => trim($data['value']),
            'category' => $data['category'] ?: null, 'actions' => array_values($data['actions']), 'forward_to' => $forwards ? mb_strtolower(trim((string) $data['forward'])) : null,
        ]);
        $this->reset('rule');
        $this->resortInbox();
    }

    public function removeRule(int $id): void
    {
        MailRule::query()->where('user_id', $this->currentUser()->id)->whereKey($id)->delete();
        $this->resortInbox();
    }

    private function resortInbox(): void
    {
        app(MailSorter::class)->resort(array_values($this->accounts->modelKeys()));
        $this->forgetLists();
    }

    // ── Newsletters ──────────────────────────────────────────────────
    /**
     * Everything one can unsubscribe from, the busiest senders first.
     *
     * @return Collection<int, array{hash: string, sender: string, count: int, unread: int, inbox: int, url: ?string, last: ?string}>
     */
    #[Computed]
    public function newsletters(): Collection
    {
        return MailNewsletters::senders(array_values($this->accounts->modelKeys()));
    }

    /**
     * Archives everything of a sender that is still in the inbox.
     */
    public function archiveSender(string $hash): void
    {
        $moved = 0;

        foreach ($this->accounts as $account) {
            $messages = MailNewsletters::inInbox($account->id, $hash);
            $moved += $messages->isEmpty() ? 0 : $this->onAccount($account, fn (): int => app(MailTidy::class)->archive($account, $messages));
        }

        $this->reportMoved($moved);
    }

    // ── Helpers ──────────────────────────────────────────────────────
    /**
     * @param  Closure(): int  $action
     */
    private function onAccount(MailAccount $account, Closure $action): int
    {
        try {
            return $action();
        } catch (Throwable $exception) {
            report($exception);
            $this->flash = __('The action could not be completed on the server: :error', ['error' => Str::limit($exception->getMessage(), 200)]);

            return 0;
        }
    }

    private function reportMoved(int $moved): void
    {
        $this->lastMoveId = null;
        $this->markUndo = null;
        $this->askAlways = null;

        if ($moved > 0) {
            $this->flash = trans_choice(':count mail archived.|:count mails archived.', $moved);
        }

        $this->forgetLists();
    }

    private function forgetLists(): void
    {
        unset($this->messages, $this->folderTree, $this->groups, $this->marks, $this->snoozedCount, $this->dueCounts, $this->isGrouped, $this->moves, $this->rules, $this->newsletters, $this->openMessage);
    }
}
