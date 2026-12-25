<?php

namespace App\Support\SmartHome;

use App\Models\SmartHomeEntity;
use Illuminate\Support\Collection;

/**
 * The home in one sentence: lights that are on, what is open or unlocked, who is there.
 */
class HomeSummary
{
    /**
     * @param  Collection<int, SmartHomeEntity>  $entities
     * @return array{headline: string, sentence: ?string, tone: ?string, lights: Collection<int, SmartHomeEntity>}
     */
    public static function of(Collection $entities): array
    {
        $lights = $entities->filter(fn (SmartHomeEntity $entity): bool => $entity->domain() === 'light' && $entity->isOn())->values();
        $open = $entities->filter(fn (SmartHomeEntity $entity): bool => $entity->state === 'unlocked' || self::isOpen($entity));
        $watched = $entities->contains(fn (SmartHomeEntity $entity): bool => $entity->domain() === 'lock' || self::isDoor($entity));

        return [
            'headline' => $lights->isEmpty() ? __('All lights are off') : trans_choice(':count light is on|:count lights are on', $lights->count()),
            'sentence' => $open->isNotEmpty() ? __('Open: :names', ['names' => $open->take(4)->map(fn (SmartHomeEntity $entity): string => $entity->name)->implode(', ')]) : ($watched ? __('Everything is closed') : null),
            'tone' => $open->isNotEmpty() ? 'bad' : ($watched ? 'good' : null),
            'lights' => $lights,
        ];
    }

    private static function isDoor(SmartHomeEntity $entity): bool
    {
        return $entity->domain() === 'binary_sensor' && in_array($entity->ha_attributes['device_class'] ?? '', ['door', 'window', 'garage_door', 'opening'], true);
    }

    private static function isOpen(SmartHomeEntity $entity): bool
    {
        return self::isDoor($entity) && $entity->state === 'on';
    }
}
