<?php

namespace App\Support\Kiosk;

use App\Models\Household;
use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\Addons;
use App\Support\Modules\ModuleAccess;
use App\Support\Security\Vault;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Whether the family screen is on, told by the smart home: the front door is unlocked, or a light is on and somebody is
 * at home. The household sets up groups: all devices of a group have to fit, and one group that fits is enough.
 *
 * Whenever it cannot be known (no connection, devices silent, the area closed on this device) the screen stays on.
 *
 * @phpstan-type Rule array{id: int, on: bool}
 */
class Presence
{
    /** Minutes the screen stays on after no group fits any more. */
    public const HOLDS = [1, 2, 5, 10, 30];

    public const MAX_GROUPS = 10;

    public const MAX_RULES = 10;

    /** Older news of the smart home say nothing about now. */
    private const SILENT_MINUTES = 30;

    private const DOMAINS = ['lock', 'binary_sensor', 'light', 'switch', 'input_boolean', 'person', 'device_tracker', 'media_player', 'cover', 'fan'];

    /**
     * The devices that can be used, by kind.
     *
     * @return Collection<string, Collection<int, SmartHomeEntity>>
     */
    public static function devices(User $user, int $householdId): Collection
    {
        if (! self::isAllowed($user)) {
            return collect();
        }

        $kinds = ['lock' => __('Locks'), 'binary_sensor' => __('Sensors'), 'light' => __('Lights'), 'person' => __('People'), 'device_tracker' => __('People'), 'media_player' => __('Media players'), 'cover' => __('Blinds and gates')];
        $order = array_flip(self::DOMAINS);

        return SmartHomeEntity::where('household_id', $householdId)->orderBy('name')->get()->toBase()
            ->filter(fn (SmartHomeEntity $entity): bool => isset($order[$entity->domain()]))
            ->sortBy(fn (SmartHomeEntity $entity): int => $order[$entity->domain()])
            ->groupBy(fn (SmartHomeEntity $entity): string => $kinds[$entity->domain()] ?? __('Switches'));
    }

    /**
     * What the two states of a device are called.
     *
     * @return array{on: string, off: string}
     */
    public static function states(?SmartHomeEntity $entity): array
    {
        return match ($entity?->domain()) {
            'lock' => ['on' => __('Unlocked'), 'off' => __('Locked')],
            'cover' => ['on' => __('Open'), 'off' => __('Closed')],
            'person', 'device_tracker' => ['on' => __('At home'), 'off' => __('Away')],
            default => ['on' => __('On'), 'off' => __('Off')],
        };
    }

    public static function isSteered(Household $household): bool
    {
        return FamilyScreen::settings($household)['wake_groups'] !== [];
    }

    public static function isSomebodyThere(User $user, Household $household): bool
    {
        $settings = FamilyScreen::settings($household);

        if ($settings['wake_groups'] === [] || ! self::isAllowed($user)) {
            return true;
        }

        $known = SmartHomeEntity::with('connection')->where('household_id', $household->id)->whereIn('id', array_column(array_merge(...$settings['wake_groups']), 'id'))->get()
            ->filter(fn (SmartHomeEntity $entity): bool => ! in_array($entity->state, [null, '', 'unavailable', 'unknown'], true)
                && $entity->connection->last_contact_at?->gt(now()->subMinutes(self::SILENT_MINUTES)) === true)
            ->keyBy('id');
        $answers = array_map(fn (array $group): ?bool => self::fits($group, $known, now()->subMinutes($settings['hold'])), $settings['wake_groups']);

        return in_array(true, $answers, true) || ! in_array(false, $answers, true);
    }

    /**
     * Whether all devices of a group fit now, or did together after $since; null: cannot be known.
     *
     * @param  list<Rule>  $group
     * @param  Collection<int, SmartHomeEntity>  $known
     */
    private static function fits(array $group, Collection $known, Carbon $since): ?bool
    {
        $began = null;
        $ended = null;
        $isUnknown = false;

        foreach ($group as $rule) {
            $entity = $known->get($rule['id']);

            if (! $entity) {
                $isUnknown = true;

                continue;
            }

            $changed = $entity->state_changed_at;

            if ($entity->isOn() === $rule['on']) {
                $began = $changed && (! $began || $changed->gt($began)) ? $changed : $began;
            } elseif (! $changed?->gt($since)) {
                // One that has not fitted for long is enough to say no.
                return false;
            } else {
                $ended = ! $ended || $changed->lt($ended) ? $changed : $ended;
            }
        }

        if ($isUnknown) {
            return null;
        }

        // The last one came only after another had gone: they never fitted together.
        return ! $ended || ! $began || $began->lte($ended);
    }

    private static function isAllowed(User $user): bool
    {
        return $user->canUseAddon(Addons::SMART_HOME) && ModuleAccess::allowsUrl($user, route('smart-home.index')) && ! Vault::hidesArea($user, Vault::SMART_HOME);
    }
}
