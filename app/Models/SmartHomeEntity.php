<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property-read SmartHomeConnection $connection
 * @property array<string, mixed>|null $ha_attributes
 * @property Carbon|null $state_changed_at
 * @property Carbon|null $switched_at when a member last switched it from the tool
 * @property int|null $switched_by
 * @property-read User|null $switchedBy
 *
 * A Home Assistant entity the household picked for the Smart Home page and automations, with its
 * last known state (from polling or the webhook).
 */
#[Fillable(['household_id', 'smart_home_connection_id', 'entity_id', 'name', 'area', 'unit', 'state', 'ha_attributes', 'state_changed_at', 'position', 'meter_id', 'favorite'])]
class SmartHomeEntity extends Model
{
    /** Domains that can be switched on and off with a tap. */
    public const SWITCHABLE = ['light', 'switch', 'input_boolean', 'fan', 'automation'];

    /** Domains that are started with a tap. */
    public const RUNNABLE = ['scene', 'script', 'button', 'input_button'];

    protected function casts(): array
    {
        return [
            'ha_attributes' => 'array',
            'state_changed_at' => 'datetime',
            'switched_at' => 'datetime',
            'favorite' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SmartHomeConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(SmartHomeConnection::class, 'smart_home_connection_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function switchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'switched_by');
    }

    public function domain(): string
    {
        return (string) strtok($this->entity_id, '.');
    }

    public function isSwitchable(): bool
    {
        return in_array($this->domain(), self::SWITCHABLE, true);
    }

    public function isRunnable(): bool
    {
        return in_array($this->domain(), self::RUNNABLE, true);
    }

    /**
     * Range and value of the slider for lights, heating and covers with a known position.
     *
     * @return array{min: int, max: int, step: float|int, value: float|int, unit: string}|null
     */
    public function slider(): ?array
    {
        return match ($this->domain()) {
            'light' => ['min' => 1, 'max' => 100, 'step' => 1, 'value' => round(((int) ($this->ha_attributes['brightness'] ?? 0)) / 2.55), 'unit' => ' %'],
            'climate' => ['min' => 5, 'max' => 30, 'step' => 0.5, 'value' => (float) ($this->ha_attributes['temperature'] ?? 20), 'unit' => ' °C'],
            'cover' => isset($this->ha_attributes['current_position']) ? ['min' => 0, 'max' => 100, 'step' => 5, 'value' => (int) $this->ha_attributes['current_position'], 'unit' => ' %'] : null,
            default => null,
        };
    }

    /**
     * Scenes and scripts of the household, for the scene bar.
     *
     * @return Collection<int, self>
     */
    public static function scenes(int $householdId): Collection
    {
        return self::where('household_id', $householdId)->where(fn ($query) => $query->where('entity_id', 'like', 'scene.%')->orWhere('entity_id', 'like', 'script.%'))->orderBy('name')->get();
    }

    public function isOn(): bool
    {
        return in_array($this->state, ['on', 'open', 'home', 'playing', 'heat', 'cool', 'heat_cool', 'auto', 'unlocked'], true);
    }

    public function icon(): string
    {
        return match ($this->domain()) {
            'light' => '💡',
            'switch', 'input_boolean' => '🔘',
            'scene' => '🎬',
            'script', 'button', 'input_button' => '▶️',
            'climate' => '🌡️',
            'cover' => '🪟',
            'lock' => '🔒',
            'binary_sensor' => '🟢',
            'person', 'device_tracker' => '🧑',
            'fan' => '🌀',
            'media_player' => '🔊',
            default => '📟',
        };
    }

    /**
     * State as shown on the tile ("21.5 °C", "An", "Offen").
     */
    public function displayState(): string
    {
        if ($this->state === null || $this->state === '') {
            return '–';
        }

        if (is_numeric($this->state)) {
            return number_format((float) $this->state, str_contains($this->state, '.') ? 1 : 0, ',', '.').($this->unit ? ' '.$this->unit : '');
        }

        return match ($this->state) {
            'on' => __('On'),
            'off' => __('Off'),
            'open' => __('Open'),
            'closed' => __('Closed'),
            'home' => __('At home'),
            'not_home' => __('Away'),
            'unavailable' => __('Unavailable'),
            'locked' => __('Locked'),
            'unlocked' => __('Unlocked'),
            'heat' => __('Heating mode'),
            'cool' => __('Cooling mode'),
            'auto', 'heat_cool' => __('Automatic'),
            'idle' => __('Idle'),
            default => $this->state.($this->unit ? ' '.$this->unit : ''),
        };
    }
}
