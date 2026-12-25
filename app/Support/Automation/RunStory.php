<?php

namespace App\Support\Automation;

use App\Models\AutomationRun;
use App\Models\SmartHomeEntity;
use Illuminate\Support\Str;

/**
 * "Why did this happen?" in everyday words: what set an automation off, whether its conditions held
 * and what it did. The run log keeps technical names (light.flur = on); here they become the names
 * and states the household knows.
 *
 * @phpstan-type Line array{ok: bool, text: string}
 */
class RunStory
{
    private const DOMAINS = 'light|switch|input_boolean|fan|automation|scene|script|button|input_button|climate|cover|lock|valve|sensor|binary_sensor|person|device_tracker|media_player|camera|alarm_control_panel|vacuum|input_number|input_select|sun|weather|number|select|tts';

    /** @param array<string, string> $names entity id => name */
    public function __construct(private readonly array $names) {}

    public static function forHousehold(int $householdId): self
    {
        return new self(SmartHomeEntity::where('household_id', $householdId)->pluck('name', 'entity_id')->all());
    }

    /**
     * @return array{verdict: string, tone: string, trigger: string, checks: list<Line>, results: list<Line>}
     */
    public function tell(AutomationRun $run): array
    {
        $checks = [];
        $results = [];

        foreach ($run->log ?? [] as $entry) {
            $check = $entry['check'] ?? $this->checkFromText($entry['message']);

            if ($check === null) {
                $results[] = ['ok' => $entry['ok'], 'text' => $this->plain($entry['message'])];
            } else {
                $checks[] = ['ok' => $check, 'text' => $this->plain((string) preg_replace('/^[^:]+: /u', '', $entry['message']))];
            }
        }

        $blocked = collect($checks)->firstWhere('ok', false);

        return [
            'verdict' => match (true) {
                $run->status === 'skipped' && $blocked !== null => __('Did not run, because this was not the case: :condition', ['condition' => $blocked['text']]),
                $run->status === 'skipped' => __('Did not run, because it had just run shortly before'),
                $run->status === 'failed' => __('Was set off, but nothing worked'),
                $run->status === 'partial' => __('Ran, but not everything worked'),
                default => __('Ran as planned'),
            },
            'tone' => ['skipped' => 'quiet', 'failed' => 'bad', 'partial' => 'bad'][$run->status] ?? 'good',
            'trigger' => $this->plain((string) preg_replace('/ · '.preg_quote(__('begins'), '/').'$/u', '', $run->reason)),
            'checks' => $checks,
            'results' => $run->status === 'skipped' ? [] : $results,
        ];
    }

    /**
     * "binary_sensor.tuer = on" → "Haustür ist an", "light.turn_on → light.flur" → "Flurlicht: einschalten".
     */
    public function plain(string $text): string
    {
        $entity = '(?:'.self::DOMAINS.')\.[a-z0-9_]+';

        $text = (string) preg_replace_callback('/\b(?:homeassistant|'.self::DOMAINS.')\.([a-z_]+) → ('.$entity.')/u', fn (array $match): string => $this->name($match[2]).': '.self::service($match[1]), $text);
        $text = (string) preg_replace_callback('/\b('.$entity.') (=|≠|>|<) (\S+)/u', fn (array $match): string => $this->name($match[1]).' '.match ($match[2]) {
            '=' => __('is'),
            '≠' => __('is not'),
            '>' => __('is above'),
            default => __('is below'),
        }.' '.self::state($match[3]), $text);
        $text = (string) preg_replace_callback('/\b'.$entity.'\b/u', fn (array $match): string => $this->name($match[0]), $text);

        return (string) preg_replace_callback('/“([a-z_]+)”/u', fn (array $match): string => '„'.self::state($match[1]).'“', $text);
    }

    private function name(string $entityId): string
    {
        return $this->names[$entityId] ?? Str::headline(Str::after($entityId, '.'));
    }

    private static function state(string $state): string
    {
        return mb_strtolower((new SmartHomeEntity(['state' => $state]))->displayState());
    }

    private static function service(string $service): string
    {
        return match (true) {
            in_array($service, ['turn_on', 'press'], true) => __('switch on'),
            $service === 'turn_off' => __('switch off'),
            $service === 'toggle' => __('switch over'),
            $service === 'lock' => __('lock'),
            $service === 'unlock' => __('unlock'),
            str_starts_with($service, 'open_') => __('open it'),
            str_starts_with($service, 'close_') => __('close it'),
            $service === 'set_temperature' => __('set the temperature'),
            default => str_replace('_', ' ', $service),
        };
    }

    /**
     * Runs logged before 1.238 say only in their text that a line is about a condition.
     */
    private function checkFromText(string $message): ?bool
    {
        return match (true) {
            str_starts_with($message, __('Condition met: :condition', ['condition' => ''])) => true,
            str_starts_with($message, __('Condition not met: :condition', ['condition' => ''])) => false,
            default => null,
        };
    }
}
