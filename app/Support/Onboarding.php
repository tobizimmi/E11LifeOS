<?php

namespace App\Support;

use App\Models\Item;
use App\Models\User;

/**
 * "First steps" for new members: what is already set up and where to go next.
 */
class Onboarding
{
    /**
     * @return list<array{key: string, label: string, hint: string, done: bool, url: string}>
     */
    public static function steps(User $user): array
    {
        $household = $user->currentHousehold();

        return [
            ['key' => 'menu', 'label' => __('Set up in three questions'), 'hint' => __('Then your menu only shows what you need.'), 'done' => array_intersect_key($user->nav_preferences ?? [], ['start' => 1, 'hidden' => 1, 'pinned' => 1]) !== [], 'url' => route('guide.start')],
            ...StartSetup::steps($user),
            ['key' => 'two_factor', 'label' => __('Protect your account with two-factor authentication'), 'hint' => __('Recommended – finances and documents are in here.'), 'done' => $user->hasSecondFactor(), 'url' => route('profile').'#tab-security'],
            ['key' => 'household', 'label' => __('Invite your household'), 'hint' => __('Tasks, shopping list and collections are shared automatically.'), 'done' => $household && $household->members()->count() > 1, 'url' => route('household.show')],
            ['key' => 'task', 'label' => __('Create your first task'), 'hint' => __('e.g. "Take out the rubbish every Tuesday" – dates and repetitions are recognised.'), 'done' => $household && Item::where('household_id', $household->id)->where('type', Item::TYPE_TODO)->where('created_by', $user->id)->exists(), 'url' => route('tasks.index')],
            ['key' => 'push', 'label' => __('Switch on notifications'), 'hint' => __('Reminders and the morning briefing on your phone.'), 'done' => $user->pushSubscriptions()->exists(), 'url' => route('profile').'#tab-notifications'],
            ['key' => 'briefing', 'label' => __('Choose your summaries'), 'hint' => __('Morning briefing and weekly summary by e-mail or push.'), 'done' => $user->morning_briefing !== 'off' || $user->weekly_digest !== 'off', 'url' => route('profile').'#tab-notifications'],
        ];
    }

    /**
     * What helps most right after the three questions: something for today first, settings after that.
     *
     * @return list<array{key: string, label: string, hint: string, done: bool, url: string}>
     */
    public static function next(User $user, string $who): array
    {
        return array_values(collect(self::steps($user))->where('done', false)->where('key', '!=', 'menu')
            ->sortBy(fn (array $step): int => in_array($step['key'], ['two_factor', 'push', 'briefing'], true) ? 1 : 0)
            ->reject(fn (array $step): bool => $step['key'] === 'household' && $who === 'alone')->take(3)->all());
    }

    public static function isVisible(User $user): bool
    {
        return $user->onboarding_dismissed_at === null && collect(self::steps($user))->contains('done', false);
    }
}
