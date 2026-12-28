<?php

namespace App\Support\SmartHome;

use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\Addons;
use App\Support\Security\Vault;
use Illuminate\Support\Collection;

/**
 * Lights, switches and scenes as a button in a page. Locks, doors and the alarm stay on the Smart Home
 * page, where they ask before.
 */
class DeviceButtons
{
    /**
     * @return Collection<int, SmartHomeEntity>
     */
    public static function choices(User $user, int $householdId): Collection
    {
        if (! self::isAllowed($user, $householdId)) {
            return new Collection;
        }

        return SmartHomeEntity::where('household_id', $householdId)->orderBy('name')->get()->toBase()
            ->filter(fn (SmartHomeEntity $entity): bool => ($entity->isSwitchable() || $entity->isRunnable()) && ! EntityControl::isCritical($entity))->values();
    }

    public static function find(User $user, int $householdId, int $id): ?SmartHomeEntity
    {
        return self::choices($user, $householdId)->firstWhere('id', $id);
    }

    public static function isAllowed(User $user, int $householdId): bool
    {
        return $user->canUseAddon(Addons::SMART_HOME) && EntityControl::mayControl($user, $householdId);
    }

    /**
     * Whether this device was approved for the smart home (protected areas).
     */
    public static function isOpen(User $user): bool
    {
        return Vault::allows($user, Vault::SMART_HOME);
    }
}
