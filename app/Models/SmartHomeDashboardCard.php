<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One card of a Smart Home dashboard: a device (shown as tile, button, value, gauge, slider,
 * history or row), a heading or the energy flow of evcc – in one of four sizes.
 *
 * @property array{min?: float|null, max?: float|null, hours?: int|null, when_entity?: string|null, when_state?: string|null}|null $options
 * @property-read SmartHomeEntity|null $entity
 */
#[Fillable(['smart_home_dashboard_id', 'smart_home_entity_id', 'kind', 'display', 'size', 'title', 'options', 'position'])]
class SmartHomeDashboardCard extends Model
{
    public const KINDS = ['entity', 'heading', 'energy', 'weather', 'agenda', 'scenes'];

    public const SIZES = ['small', 'medium', 'large', 'full'];

    public const HISTORY_HOURS = [6, 24, 48, 168];

    protected function casts(): array
    {
        return [
            'options' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SmartHomeEntity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(SmartHomeEntity::class, 'smart_home_entity_id');
    }

    /**
     * Labels of all displays.
     *
     * @return array<string, string>
     */
    public static function displayLabels(): array
    {
        return [
            'tile' => __('Tile'),
            'button' => __('Large button'),
            'value' => __('Large value'),
            'gauge' => __('Gauge'),
            'slider' => __('Slider'),
            'history' => __('History chart'),
            'row' => __('Compact row'),
            'camera' => __('Camera picture'),
        ];
    }

    /**
     * Labels of the sizes.
     *
     * @return array<string, string>
     */
    public static function sizeLabels(): array
    {
        return [
            'small' => __('Small'),
            'medium' => __('Wide'),
            'large' => __('Large'),
            'full' => __('Full width'),
        ];
    }

    /**
     * Displays that make sense for a device: buttons only for what can be switched, gauges and
     * charts only for numbers, sliders only for lights, heating and covers.
     *
     * @return list<string>
     */
    public static function displaysFor(SmartHomeEntity $entity): array
    {
        if ($entity->domain() === 'camera') {
            return ['camera', 'tile'];
        }

        $numeric = is_numeric($entity->state);
        $pressable = $entity->isSwitchable() || $entity->isRunnable() || in_array($entity->domain(), ['lock', 'cover', 'valve', 'alarm_control_panel'], true);

        return array_values(array_filter([
            'tile',
            $pressable ? 'button' : null,
            'value',
            $numeric ? 'gauge' : null,
            in_array($entity->domain(), ['light', 'climate', 'cover'], true) ? 'slider' : null,
            $numeric ? 'history' : null,
            'row',
        ]));
    }

    /**
     * What a newly added device shows by default.
     */
    public static function defaultDisplay(SmartHomeEntity $entity): string
    {
        return match (true) {
            $entity->domain() === 'camera' => 'camera',
            in_array($entity->domain(), ['sensor', 'input_number', 'number'], true) && is_numeric($entity->state) => 'value',
            default => 'tile',
        };
    }

    /**
     * Cards with a condition ("only when the car is plugged in") show only while the device has
     * that state; without a condition always.
     *
     * @param  callable(string): ?string  $stateOf
     */
    public function isVisible(callable $stateOf): bool
    {
        $entityId = (string) ($this->options['when_entity'] ?? '');

        return $entityId === '' || mb_strtolower((string) $stateOf($entityId)) === mb_strtolower((string) ($this->options['when_state'] ?? 'on'));
    }

    /**
     * Recorded values of a numeric device (every five minutes), thinned out to about 150 points.
     *
     * @return list<array{label: string, value: float}>
     */
    public function history(int $householdId): array
    {
        $hours = (int) ($this->options['hours'] ?? 24);
        $readings = SmartHomeReading::where('household_id', $householdId)
            ->where('metric', 'ha:'.$this->entity?->entity_id)
            ->where('recorded_at', '>=', now()->subHours($hours))
            ->orderBy('recorded_at')->get(['value', 'recorded_at']);
        $step = max(1, (int) ceil($readings->count() / 150));

        return $readings->values()->filter(fn (SmartHomeReading $reading, int $index): bool => $index % $step === 0)
            ->map(fn (SmartHomeReading $reading): array => ['label' => $reading->recorded_at->translatedFormat($hours > 24 ? 'D H:i' : 'H:i'), 'value' => (float) $reading->value])
            ->values()->all();
    }

    /**
     * Grid classes of the size (2 columns on phones, 4 from tablets on).
     */
    public function sizeClasses(): string
    {
        return match ($this->size) {
            'medium' => 'col-span-2',
            'large' => 'col-span-2 row-span-2 sm:min-h-64',
            'full' => 'col-span-full',
            default => 'col-span-1',
        };
    }
}
