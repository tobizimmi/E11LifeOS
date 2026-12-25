<?php

namespace App\Support\SmartHome;

use App\Models\HouseholdMember;
use App\Models\SmartHomeConnection;
use App\Models\SmartHomeEntity;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Devices that need a hand: a picked device that has stopped answering, or a battery that is nearly
 * empty (all batteries Home Assistant knows, picked or not). Checked every hour and kept on the
 * connection; the household owner hears about each one once.
 *
 * @phpstan-type Finding array{entity_id: string, name: string, kind: string, level: ?int, since: int, told: bool}
 */
class DeviceHealth
{
    public const SILENT = 'silent';

    public const BATTERY = 'battery';

    private const LOW = 15;

    /** A battery counts as changed only well above the limit, so it does not come and go. */
    private const RECOVERED = 25;

    /** Hours a finding has to last: phones, cars and home batteries are charged again within a day. */
    private const PATIENCE = [self::SILENT => 2, self::BATTERY => 24];

    public function __construct(private WebPush $webPush) {}

    public function check(): void
    {
        SmartHomeConnection::where('type', SmartHomeConnection::HOME_ASSISTANT)->get()->each(function (SmartHomeConnection $connection) {
            try {
                $states = $connection->homeAssistant()->states();
            } catch (Throwable) {
                return; // The whole installation is silent: ConnectionWatch reports that.
            }

            $this->update($connection, $states);
        });
    }

    /**
     * What needs a hand in the household right now, the longest first.
     *
     * @return Collection<int, Finding>
     */
    public static function findings(int $householdId): Collection
    {
        return SmartHomeConnection::where('household_id', $householdId)->where('type', SmartHomeConnection::HOME_ASSISTANT)->get()
            ->flatMap(fn (SmartHomeConnection $connection): array => array_filter(
                $connection->device_health['found'] ?? [],
                fn (array $finding): bool => self::ripe($finding) && ! in_array($finding['entity_id'], $connection->device_health['muted'] ?? [], true),
            ))->sortBy('since')->values();
    }

    public static function text(array $finding): string
    {
        return match (true) {
            $finding['kind'] === self::SILENT => __('has not answered since :time', ['time' => Carbon::createFromTimestamp($finding['since'], config('app.timezone'))->translatedFormat('D, j. M, H:i')]),
            $finding['level'] !== null => __('battery at :percent %', ['percent' => $finding['level']]),
            default => __('battery is nearly empty'),
        };
    }

    /**
     * No more reports about a device, e.g. one that is only plugged in at Christmas.
     */
    public static function mute(int $householdId, string $entityId): void
    {
        foreach (SmartHomeConnection::where('household_id', $householdId)->get() as $connection) {
            if (collect($connection->device_health['found'] ?? [])->contains('entity_id', $entityId)) {
                $connection->update(['device_health' => ['muted' => array_values(array_unique([...($connection->device_health['muted'] ?? []), $entityId]))] + $connection->device_health]);
            }
        }
    }

    public static function unmute(int $householdId): void
    {
        SmartHomeConnection::where('household_id', $householdId)->get()->each(fn (SmartHomeConnection $connection) => $connection->device_health
            ? $connection->update(['device_health' => ['muted' => []] + $connection->device_health]) : null);
    }

    public static function mutedCount(int $householdId): int
    {
        return (int) SmartHomeConnection::where('household_id', $householdId)->get()->sum(fn (SmartHomeConnection $connection): int => count($connection->device_health['muted'] ?? []));
    }

    /**
     * @param  list<array{entity_id: string, state: string, name: string, unit: ?string, attributes: array<string, mixed>}>  $states
     */
    private function update(SmartHomeConnection $connection, array $states): void
    {
        $known = collect($connection->device_health['found'] ?? [])->keyBy(fn (array $finding): string => $finding['kind'].':'.$finding['entity_id']);
        $muted = $connection->device_health['muted'] ?? [];
        $picked = $connection->entities()->pluck('name', 'entity_id');
        $found = [];

        foreach ($states as $state) {
            $id = $state['entity_id'];
            $name = $picked[$id] ?? $state['name'];

            if (isset($picked[$id]) && in_array($state['state'], ['unavailable', 'unknown'], true) && ! $this->startsOnTap($id)) {
                $found[] = $this->finding($known->get(self::SILENT.':'.$id), $id, $name, self::SILENT, null);
            } elseif (($level = $this->lowBattery($state, $known->has(self::BATTERY.':'.$id))) !== false) {
                $found[] = $this->finding($known->get(self::BATTERY.':'.$id), $id, $name, self::BATTERY, $level);
            }
        }

        // A picked device Home Assistant no longer lists at all is just as silent.
        foreach ($states === [] ? [] : $picked->except(array_column($states, 'entity_id')) as $id => $name) {
            $found[] = $this->finding($known->get(self::SILENT.':'.$id), $id, $name, self::SILENT, null);
        }

        $news = array_filter($found, fn (array $finding): bool => self::ripe($finding) && ! $finding['told'] && ! in_array($finding['entity_id'], $muted, true));

        if ($news !== []) {
            $this->tell($connection, array_values($news));
            $found = array_map(fn (array $finding): array => ['told' => $finding['told'] || self::ripe($finding)] + $finding, $found);
        }

        $connection->update(['device_health' => ['found' => $found, 'muted' => $muted]]);
    }

    /**
     * @param  ?Finding  $before
     * @return Finding
     */
    private function finding(?array $before, string $entityId, string $name, string $kind, ?int $level): array
    {
        return ['entity_id' => $entityId, 'name' => $name, 'kind' => $kind, 'level' => $level, 'since' => $before['since'] ?? now()->getTimestamp(), 'told' => $before['told'] ?? false];
    }

    private static function ripe(array $finding): bool
    {
        return $finding['since'] <= now()->subHours(self::PATIENCE[$finding['kind']] ?? 0)->getTimestamp();
    }

    /**
     * Buttons and scenes are "unknown" until they are used for the first time.
     */
    private function startsOnTap(string $entityId): bool
    {
        return in_array(strtok($entityId, '.'), SmartHomeEntity::RUNNABLE, true);
    }

    /**
     * The charge of a nearly empty battery, null when only "low" is known, false when all is well.
     *
     * @param  array{entity_id: string, state: string, attributes: array<string, mixed>}  $state
     */
    private function lowBattery(array $state, bool $wasLow): int|false|null
    {
        $battery = ($state['attributes']['device_class'] ?? '') === 'battery';

        if (str_starts_with($state['entity_id'], 'binary_sensor.')) {
            return $battery && $state['state'] === 'on' ? null : false;
        }

        $level = $battery ? $state['state'] : ($state['attributes']['battery_level'] ?? null);

        return is_numeric($level) && $level <= ($wasLow ? self::RECOVERED : self::LOW) ? (int) $level : false;
    }

    /**
     * @param  non-empty-list<Finding>  $news
     */
    private function tell(SmartHomeConnection $connection, array $news): void
    {
        $title = count($news) === 1 ? $news[0]['name'].': '.self::text($news[0]) : trans_choice(':count device needs a hand|:count devices need a hand', count($news));
        $body = count($news) === 1 ? __('Have a look when you pass by.') : collect($news)->take(5)->map(fn (array $finding): string => $finding['name'])->implode(', ');

        User::whereIn('id', HouseholdMember::where('household_id', $connection->household_id)->where('role', 'owner')->select('user_id'))->get()
            ->each(fn (User $owner) => $this->webPush->send($owner, $title, $body, route('smart-home.index')));
    }
}
