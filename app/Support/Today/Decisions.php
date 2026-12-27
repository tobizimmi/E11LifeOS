<?php

namespace App\Support\Today;

use App\Enums\MailCategory;
use App\Models\Household;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\KidChoreCompletion;
use App\Models\MailMessage;
use App\Models\MailWait;
use App\Models\ShoppingList;
use App\Models\User;
use App\Support\Addons;
use App\Support\Banking\BankStatus;
use App\Support\Finance\MonthClosing;
use App\Support\Life\PocketMoney;
use App\Support\Life\WeekSync;
use App\Support\Navigation;
use App\Support\Security\Vault;
use App\Support\Shopping\ShoppingTrip;
use App\Support\SmartHome\DeviceHealth;
use App\Support\TaskContext;
use Illuminate\Support\Facades\Cache;

/**
 * "This needs you today": only what wants a decision, each with a ready-made action. Everything
 * else stays in its area. Entries can be put off until tomorrow.
 *
 * @phpstan-type Decision array{key: string, icon: string, title: string, hint: ?string, url: string, task_id: ?int, list_id?: int, actions: list<array{do: string, label: string, url?: string}>}
 */
class Decisions
{
    private const TASKS = 5;

    /**
     * @return array{entries: list<Decision>, more: int, load: array{planned: int, free: int, tasks: int, appointments: int}, overdue: int}
     */
    public static function for(User $user, int $householdId, string $lens = TaskContext::PERSONAL): array
    {
        $modules = Navigation::modules($user);
        $tasks = new OpenTasks($user, $householdId, $lens);
        $today = $tasks->on(today()->toDateString());
        $overdue = $tasks->overdue();
        $load = DayLoad::days($tasks, 1)[today()->toDateString()];
        $entries = [];
        $later = ['do' => 'later', 'label' => __('Not today')];

        if ($overdue->isNotEmpty() || $load['planned'] > $load['free'] && $load['tasks'] > 1) {
            $entries[] = [
                'key' => 'replan', 'icon' => 'arrow-path', 'url' => route('tasks.index'), 'task_id' => null,
                'title' => $overdue->isNotEmpty() ? trans_choice('Give :count thing a new day|Give :count things a new day', $overdue->count()) : __('Today is too full'),
                'hint' => $overdue->isNotEmpty() ? self::titles($overdue->pluck('title')->all()) : __(':planned planned, about :free available', ['planned' => DayLoad::label($load['planned']), 'free' => DayLoad::label($load['free'])]),
                'actions' => [['do' => 'replan', 'label' => __('See suggestion')], $later],
            ];
        }

        if (isset($modules['kids'])) {
            foreach (KidChoreCompletion::whereHas('kid', fn ($kid) => $kid->where('household_id', $householdId))->where('status', KidChoreCompletion::PENDING)->with(['chore', 'kid'])->orderBy('done_on')->limit(3)->get() as $done) {
                $entries[] = ['key' => 'chore:'.$done->id, 'icon' => 'star', 'title' => $done->kid->name.': '.$done->chore?->title, 'hint' => __('Done – please confirm'), 'url' => route('kids.index'), 'task_id' => null, 'actions' => [['do' => 'approve', 'label' => __('Confirm')], $later]];
            }
        }

        $given = $tasks->all->filter(fn (Item $task): bool => TaskHandover::giver($task) !== null);
        $names = User::whereKey($given->map(TaskHandover::giver(...))->unique())->pluck('name', 'id');

        foreach ($given->take(3) as $task) {
            $entries[] = [
                'key' => 'given:'.$task->id, 'icon' => 'user-circle', 'title' => $task->title, 'url' => route('tasks.index', ['task' => $task->id]), 'task_id' => $task->id,
                'hint' => __('From :name for you', ['name' => $names[TaskHandover::giver($task)] ?? __('Former member')]),
                'actions' => [['do' => 'accept', 'label' => __('Accept')], ['do' => 'back', 'label' => __('Hand back')]],
            ];
        }

        $toBuy = ShoppingTrip::counts($today->pluck('shopping_list_id'));

        foreach ($today->reject(fn (Item $task): bool => $given->contains($task))->take(self::TASKS) as $task) {
            if ($task->shopping_list_id !== null) {
                $entries[] = self::trip($task, $toBuy[$task->shopping_list_id] ?? 0);

                continue;
            }

            $often = $task->postponed() >= Replan::ASK_AT;
            $entries[] = [
                'key' => 'task:'.$task->id, 'icon' => 'check-circle', 'title' => $task->title, 'url' => route('tasks.index', ['task' => $task->id]), 'task_id' => $task->id,
                'hint' => implode(' · ', array_filter([$task->start_time ?? $task->due_time, $task->estimateLabel(), $often ? trans_choice('postponed :count time|postponed :count times', $task->postponed()) : null])) ?: null,
                'actions' => [['do' => 'done', 'label' => __('Done')], $often ? ['do' => 'rethink', 'label' => __('What now?')] : ['do' => 'tomorrow', 'label' => __('Tomorrow')]],
            ];
        }

        if (($errands = Errands::for($tasks, today()->toDateString())) !== []) {
            $entries[] = [
                'key' => 'errands', 'icon' => 'shopping-cart', 'url' => route('tasks.day'), 'task_id' => null,
                'title' => trans_choice('Do :count errand on the way?|Do :count errands on the way?', count($errands)), 'hint' => self::titles(array_column($errands, 'title')),
                'actions' => [['do' => 'along', 'label' => __('Take along')], $later],
            ];
        }

        if (isset($modules['shopping']) && $shopping = ShoppingTrip::suggestion($user, $householdId)) {
            $entries[] = self::shopping($shopping['list'], $shopping['count']);
        }

        if (isset($modules['finance']) && $user->canUseAddon(Addons::FINANCE)) {
            foreach (array_slice(array_filter(BankStatus::for($user), fn (array $row): bool => in_array($row['state'], [BankStatus::ACTION, BankStatus::SOON], true)), 0, 2) as $bank) {
                $entries[] = ['key' => $bank['key'], 'icon' => 'banknotes', 'title' => $bank['name'], 'hint' => $bank['text'], 'url' => route('portfolio.banking'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => (string) $bank['action'], 'url' => route('portfolio.banking')], $later]];
            }

            $closing = new MonthClosing($user, $householdId);

            if ($month = $closing->due()) {
                $unclear = $closing->unclear($month)->count();
                $url = route('finance.closing', ['month' => $month->format('Y-m')]);
                $entries[] = ['key' => 'closing', 'icon' => 'banknotes', 'title' => __('Close :month', ['month' => $month->translatedFormat('F')]), 'hint' => $unclear > 0 ? trans_choice(':count booking to sort|:count bookings to sort', $unclear) : __('Everything is sorted, just a look at the result'), 'url' => $url, 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Begin now'), 'url' => $url], $later]];
            }
        }

        if (isset($modules['smart_home']) && $user->canUseAddon(Addons::SMART_HOME) && HouseholdMember::where('household_id', $householdId)->where('user_id', $user->id)->where('role', 'owner')->exists()) {
            $devices = DeviceHealth::findings($householdId);

            if ($devices->isNotEmpty()) {
                $entries[] = ['key' => 'devices', 'icon' => 'bolt', 'title' => $devices->count() === 1 ? $devices[0]['name'] : trans_choice(':count device needs a hand|:count devices need a hand', $devices->count()), 'hint' => $devices->count() === 1 ? DeviceHealth::text($devices[0]) : self::titles($devices->pluck('name')->all()), 'url' => route('smart-home.index'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Have a look'), 'url' => route('smart-home.index')], $later]];
            }
        }

        if (isset($modules['mail'])) {
            foreach (MailWait::query()->forUser($user, $householdId)->where('remind_at', '<=', now())->orderBy('remind_at')->limit(3)->get() as $wait) {
                $entries[] = ['key' => 'wait:'.$wait->id, 'icon' => 'clock', 'title' => $wait->subject ?: __('Mail without subject'), 'hint' => __('No answer from :name yet', ['name' => $wait->toLabel()]), 'url' => route('mail.index', ['waits' => 1]), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Follow up'), 'url' => route('mail.index', ['follow' => $wait->id])], ['do' => 'done', 'label' => __('Done')]]];
            }

            $unread = MailMessage::query()->forUser($user, $householdId)->where('folder', 'INBOX')->where('is_read', false)->inCategory(MailCategory::Personal)->awake()->count();

            if ($unread > 0) {
                $entries[] = ['key' => 'mail', 'icon' => 'envelope', 'title' => trans_choice(':count new personal mail|:count new personal mails', $unread), 'hint' => null, 'url' => route('mail.index'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Go through'), 'url' => route('mail.index', ['walk' => 1])], $later]];
            }
        }

        $inbox = Item::query()->forHousehold($householdId)->ofType(Item::TYPE_INBOX)->visibleTo($user)->latest()->limit(20)->pluck('title');

        if ($inbox->isNotEmpty() && isset($modules['inbox'])) {
            $entries[] = ['key' => 'inbox', 'icon' => 'inbox', 'title' => trans_choice(':count thought to sort|:count thoughts to sort', $inbox->count()), 'hint' => self::titles($inbox->all()), 'url' => route('inbox.index'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Sort them'), 'url' => route('inbox.index')], $later]];
        }

        if (WeekReview::due($user)) {
            $entries[] = ['key' => 'weekreview', 'icon' => 'calendar-days', 'title' => __('Your week in review'), 'hint' => __('What got done, and a plan for the new week'), 'url' => route('tasks.week'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Begin now'), 'url' => route('tasks.week')], $later]];
        }

        $household = Household::find($householdId);

        if ($household && WeekSync::due($user, $household)) {
            $entries[] = ['key' => 'weeksync', 'icon' => 'user-group', 'title' => __('Weekly talk'), 'hint' => __('Ten minutes together: dates, meals, tasks'), 'url' => route('household.week'), 'task_id' => null, 'actions' => [['do' => 'open', 'label' => __('Begin now'), 'url' => route('household.week')], $later]];
        }

        $put = Cache::get(self::cacheKey($user), []);

        return [
            'entries' => array_values(array_filter($entries, fn (array $entry): bool => ! in_array($entry['key'], $put, true) && ! Vault::hides($user, $entry['url']))),
            'more' => max(0, $today->count() - self::TASKS),
            'load' => $load,
            'overdue' => $overdue->count(),
        ];
    }

    /**
     * Going shopping today: leads to the list and knows how much is on it.
     *
     * @return Decision
     */
    private static function trip(Item $task, int $items): array
    {
        $url = route('shopping-list.index', ['list' => $task->shopping_list_id]);

        return [
            'key' => 'task:'.$task->id, 'icon' => 'shopping-cart', 'title' => $task->title, 'url' => $url, 'task_id' => $task->id, 'list_id' => (int) $task->shopping_list_id,
            'hint' => implode(' · ', array_filter([trans_choice(':count item on the list|:count items on the list', $items), $task->start_time ?? $task->due_time, $task->estimateLabel()])),
            'actions' => [['do' => 'open', 'label' => __('To the list'), 'url' => $url], ['do' => 'tomorrow', 'label' => __('Tomorrow')]],
        ];
    }

    /**
     * A full list nobody has planned yet.
     *
     * @return Decision
     */
    private static function shopping(ShoppingList $list, int $items): array
    {
        $actions = [];

        foreach (ShoppingTrip::days() as $do => $day) {
            $actions[] = ['do' => $do, 'label' => $day['label']];
        }

        return [
            'key' => 'shopping:'.$list->id, 'icon' => 'shopping-cart', 'title' => __('Plan the shopping?'), 'url' => route('shopping-list.index', ['list' => $list->id]), 'task_id' => null, 'list_id' => $list->id,
            'hint' => trans_choice(':count item on the list|:count items on the list', $items).': '.self::titles($list->entries()->where('checked', false)->latest()->limit(3)->pluck('label')->all()),
            'actions' => [...$actions, ['do' => 'later', 'label' => __('Not today')]],
        ];
    }

    /**
     * Carries out an action; returns what to tell the member and, for tasks, how to take it back.
     *
     * @return array{message: string, undo: ?array{id: int, due: ?string, time: ?string, postponed: int}, undos?: list<array{id: int, due: ?string, time: ?string, postponed: int}>}|null
     */
    public static function decide(User $user, int $householdId, string $key, string $action, string $lens = TaskContext::PERSONAL): ?array
    {
        [$kind, $id] = explode(':', $key.':') + ['', ''];

        if ($action === 'later') {
            Cache::put(self::cacheKey($user), array_values(array_unique([...Cache::get(self::cacheKey($user), []), $key])), now()->endOfDay());

            return ['message' => __('Back tomorrow.'), 'undo' => null];
        }

        if ($kind === 'task' && in_array($action, ['done', 'tomorrow'], true)) {
            $task = Item::query()->forHousehold($householdId)->ofType(Item::TYPE_TODO)->visibleTo($user)->find((int) $id);

            if (! $task) {
                return null;
            }

            if ($action === 'tomorrow') {
                return ['message' => __('Moved to tomorrow'), 'undo' => Replan::move($task, today()->addDay()->toDateString())];
            }

            $task->update(['done' => true]);

            return ['message' => __('Done: :title', ['title' => mb_strimwidth($task->title, 0, 40, '…')]), 'undo' => null];
        }

        if ($kind === 'errands' && $action === 'along') {
            $moves = Errands::takeAlong(new OpenTasks($user, $householdId, $lens), today()->toDateString());

            return $moves === [] ? null : ['message' => trans_choice(':count errand comes along.|:count errands come along.', count($moves)), 'undo' => null, 'undos' => $moves];
        }

        if ($kind === 'shopping' && isset(ShoppingTrip::days()[$action])) {
            $list = isset(Navigation::modules($user)['shopping']) ? ShoppingList::where('household_id', $householdId)->find((int) $id) : null;

            if (! $list) {
                return null;
            }

            $day = ShoppingTrip::days()[$action];
            ShoppingTrip::plan($user, $list, $day['date']);

            return ['message' => __('Shopping is planned: :day', ['day' => $day['label']]), 'undo' => null];
        }

        if ($kind === 'given' && in_array($action, ['accept', 'back'], true)) {
            $message = TaskHandover::answer($user, (int) $id, $action);

            return $message === null ? null : ['message' => $message, 'undo' => null];
        }

        if ($kind === 'chore' && $action === 'approve') {
            $done = KidChoreCompletion::whereHas('kid', fn ($kid) => $kid->where('household_id', $householdId))->where('status', KidChoreCompletion::PENDING)->find((int) $id);

            if (! $done || ! isset(Navigation::modules($user)['kids'])) {
                return null;
            }

            PocketMoney::approve($done, $user);

            return ['message' => __('Confirmed.'), 'undo' => null];
        }

        if ($kind === 'wait' && $action === 'done') {
            return MailWait::query()->forUser($user, $householdId)->whereKey((int) $id)->delete() ? ['message' => __('Done.'), 'undo' => null] : null;
        }

        return null;
    }

    /**
     * "Not today" was the answer today.
     */
    public static function isPutOff(User $user, string $key): bool
    {
        return in_array($key, Cache::get(self::cacheKey($user), []), true);
    }

    /**
     * @param  array<mixed>  $titles
     */
    private static function titles(array $titles): string
    {
        return mb_strimwidth(implode(', ', array_map(strval(...), array_slice($titles, 0, 3))), 0, 90, '…');
    }

    private static function cacheKey(User $user): string
    {
        return 'decisions:later:'.$user->id;
    }
}
