<?php

namespace App\Support;

use App\Models\BankConnection;
use App\Models\BankLink;
use App\Models\CalendarConnection;
use App\Models\CalendarSubscription;
use App\Models\MailAccount;
use App\Models\User;

/**
 * "Set up in three questions": the answers decide which areas are in the menu, what is in the bar of
 * the phone and which first steps make sense. Everything else stays reachable under "All areas".
 */
class StartSetup
{
    /** Goals one can start with; more would fill the menu again. */
    public const MAX_GOALS = 2;

    /**
     * @return array{who: array<string, array{0: string, 1: string}>, goals: array<string, array{0: string, 1: string, 2: string}>, services: array<string, array{0: string, 1: string}>}
     */
    public static function questions(): array
    {
        return [
            'who' => ['alone' => ['🙋', __('Just me')], 'couple' => ['👫', __('The two of us')], 'family' => ['👨‍👩‍👧', __('My family')]],
            'goals' => [
                'everyday' => ['🛒', __('Everyday life'), __('Shopping, meals, tasks')],
                'money' => ['💶', __('Money'), __('Spending, contracts, assets')],
                'house' => ['🏡', __('House & car'), __('Maintenance, warranties, vehicles')],
                'work' => ['💼', __('Work'), __('Working time, leave, career')],
                'me' => ['🌱', __('Time for me'), __('Routines, journal, focus')],
            ],
            'services' => ['mail' => ['✉️', __('Mail account')], 'calendar' => ['📅', __('Another calendar')], 'bank' => ['🏦', __('Online banking')], 'paperless' => ['📄', 'Paperless'], 'smart_home' => ['💡', __('Smart home')]],
        ];
    }

    /**
     * Keeps only known answers.
     *
     * @param  array<string, mixed>  $answers
     * @return array{who: string, goals: list<string>, services: list<string>}
     */
    public static function clean(array $answers): array
    {
        $questions = self::questions();
        $pick = fn (string $name): array => array_values(array_intersect(array_keys($questions[$name]), array_filter((array) ($answers[$name] ?? []), is_string(...))));

        return [
            'who' => isset($questions['who'][$answers['who'] ?? '']) ? (string) $answers['who'] : 'alone',
            'goals' => array_slice($pick('goals'), 0, self::MAX_GOALS) ?: ['everyday'],
            'services' => $pick('services'),
        ];
    }

    /**
     * The areas that stay in the menu, as far as the member may use them.
     *
     * @param  array{who: string, goals: list<string>, services: list<string>}  $answers
     * @return list<string>
     */
    public static function areas(User $user, array $answers): array
    {
        $areas = ['dashboard', 'tasks', 'calendar', 'shopping', ...($answers['who'] === 'alone' ? [] : ['household'])];

        foreach ($answers['goals'] as $goal) {
            array_push($areas, ...match ($goal) {
                'everyday' => ['meal_plan', 'recipes'],
                'money' => ['finance_overview', 'finance', 'contracts'],
                'house' => ['house', 'vehicles'],
                'work' => ['work', 'career'],
                'me' => ['routine', 'journal'],
                default => [],
            });
        }

        foreach ($answers['services'] as $service) {
            $areas[] = match ($service) {
                'mail' => 'mail',
                'bank' => 'finance',
                'paperless' => 'documents',
                'smart_home' => 'smart_home',
                default => 'calendar',
            };
        }

        return array_values(array_intersect(array_keys(Navigation::modules($user)), $areas));
    }

    /**
     * @param  array{who: string, goals: list<string>, services: list<string>}  $answers
     */
    public static function apply(User $user, array $answers): void
    {
        $areas = self::areas($user, $answers);
        Navigation::save($user, ['hidden' => array_values(array_diff(array_keys(Navigation::modules($user)), $areas))]);
        $second = match (true) {
            in_array('everyday', $answers['goals'], true) => 'shopping',
            in_array('money', $answers['goals'], true) => 'finance_overview',
            in_array('mail', $answers['services'], true) => 'mail',
            default => 'calendar',
        };
        Navigation::setTab($user, 0, 'tasks');

        if (in_array($second, $areas, true)) {
            Navigation::setTab($user, 1, $second);
        }

        $user->forceFill(['onboarding_dismissed_at' => null, 'nav_preferences' => ['start' => $answers] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * What makes sense first with these answers.
     *
     * @return list<array{key: string, label: string, hint: string, done: bool, url: string}>
     */
    public static function steps(User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['start'] ?? null;

        if (! is_array($stored)) {
            return [];
        }

        $answers = self::clean($stored);
        $modules = Navigation::modules($user);
        $steps = [];
        $wants = fn (string $service, string $area): bool => in_array($service, $answers['services'], true) && isset($modules[$area]);

        if ($wants('mail', 'mail')) {
            $steps[] = ['key' => 'mail', 'label' => __('Connect your mailbox'), 'hint' => __('Newsletters, receipts and personal mail then sort themselves.'), 'done' => MailAccount::where('user_id', $user->id)->exists(), 'url' => route('mail.index')];
        }

        if ($wants('calendar', 'calendar')) {
            $steps[] = ['key' => 'calendar', 'label' => __('Bring in your calendar'), 'hint' => __('With its ICS address or through Google.'), 'done' => CalendarSubscription::where('user_id', $user->id)->exists() || CalendarConnection::where('user_id', $user->id)->exists(), 'url' => route('calendar.index')];
        }

        if ($wants('bank', 'finance') && isset($modules['portfolio'])) {
            $steps[] = ['key' => 'bank', 'label' => __('Connect your bank'), 'hint' => __('Bookings then arrive by themselves. Only you can see them.'), 'done' => BankConnection::where('user_id', $user->id)->exists() || BankLink::where('user_id', $user->id)->exists(), 'url' => route('portfolio.banking')];
        }

        if (in_array('paperless', $answers['services'], true)) {
            $steps[] = ['key' => 'paperless', 'label' => __('Connect Paperless'), 'hint' => __('Your documents become searchable and can be attached everywhere.'), 'done' => $user->hasPaperless(), 'url' => route('profile').'#tab-connections'];
        }

        return $steps;
    }
}
