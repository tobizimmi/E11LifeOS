<?php

namespace App\Support\Kiosk;

use App\Models\Household;
use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\Addons;
use App\Support\Modules\ModuleAccess;
use App\Support\Security\Vault;
use Illuminate\Support\Collection;

/**
 * Whether somebody is there to look at the family screen, told by the smart home: a motion or sound sensor, the front
 * door that is unlocked, a person at home. Nobody there: the screen goes dark.
 *
 * Whenever it cannot be known (no connection, all sensors silent, the area closed on this device) the screen stays on.
 */
class Presence
{
    /** Minutes the screen stays on after the last sign of somebody. */
    public const HOLDS = [1, 2, 5, 10, 30];

    /** Older news of the smart home say nothing about now. */
    private const SILENT_MINUTES = 30;

    private const DOMAINS = ['lock', 'person', 'device_tracker', 'input_boolean', 'media_player'];

    private const SENSORS = ['motion', 'occupancy', 'presence', 'moving', 'sound', 'vibration', 'lock', 'door', 'garage_door', 'opening', 'window'];

    /**
     * The devices that can say so, the likely ones first.
     *
     * @return Collection<int, SmartHomeEntity>
     */
    public static function sensors(User $user, int $householdId): Collection
    {
        if (! self::isAllowed($user)) {
            return collect();
        }

        $rank = fn (SmartHomeEntity $entity): int => $entity->domain() === 'binary_sensor'
            ? (int) array_search($entity->ha_attributes['device_class'] ?? '', self::SENSORS, true)
            : ($entity->domain() === 'lock' ? 6 : 20);

        return SmartHomeEntity::where('household_id', $householdId)->orderBy('name')->get()->toBase()
            ->filter(fn (SmartHomeEntity $entity): bool => in_array($entity->domain(), self::DOMAINS, true)
                || ($entity->domain() === 'binary_sensor' && in_array($entity->ha_attributes['device_class'] ?? '', self::SENSORS, true)))
            ->sortBy($rank)->values();
    }

    public static function isSteered(Household $household): bool
    {
        return FamilyScreen::settings($household)['wake'] !== [];
    }

    public static function isSomebodyThere(User $user, Household $household): bool
    {
        $settings = FamilyScreen::settings($household);

        if ($settings['wake'] === [] || ! self::isAllowed($user)) {
            return true;
        }

        $known = SmartHomeEntity::with('connection')->where('household_id', $household->id)->whereIn('id', $settings['wake'])->get()
            ->filter(fn (SmartHomeEntity $entity): bool => ! in_array($entity->state, [null, '', 'unavailable', 'unknown'], true)
                && $entity->connection->last_contact_at?->gt(now()->subMinutes(self::SILENT_MINUTES)) === true);

        return $known->isEmpty() || $known->contains(fn (SmartHomeEntity $entity): bool => $entity->isOn()
            || $entity->state_changed_at?->gt(now()->subMinutes($settings['hold'])) === true);
    }

    private static function isAllowed(User $user): bool
    {
        return $user->canUseAddon(Addons::SMART_HOME) && ModuleAccess::allowsUrl($user, route('smart-home.index')) && ! Vault::hidesArea($user, Vault::SMART_HOME);
    }
}
