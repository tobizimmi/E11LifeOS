<?php

namespace App\Support\SmartHome;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\SmartHomeEntity;
use App\Support\Automation\RunStory;
use Illuminate\Support\Carbon;

/**
 * "Why is this light on?": who or what brought a device into its present state, and which
 * automations wanted to touch it in the last week but did not.
 */
class DeviceStory
{
    /** Minutes between a switch and the state change Home Assistant reports for it. */
    private const NEAR = 3;

    /**
     * @return array{since: ?Carbon, cause: string, automation: ?string, story: ?array<string, mixed>, blocked: list<array{at: Carbon, name: string, verdict: string}>, automations: int}
     */
    public static function for(SmartHomeEntity $entity): array
    {
        $automations = Automation::where('household_id', $entity->household_id)->get()
            ->filter(fn (Automation $automation): bool => collect($automation->actions)->contains(fn (array $action): bool => self::touches($action, $entity->entity_id)))
            ->keyBy('id');
        $runs = AutomationRun::whereIn('automation_id', $automations->keys())->where('created_at', '>=', now()->subWeek())->latest()->limit(60)->get();
        $since = $entity->state_changed_at;
        $teller = RunStory::forHousehold($entity->household_id);
        $near = fn (?Carbon $at): bool => $at !== null && $since !== null && abs($at->diffInMinutes($since)) <= self::NEAR;
        $run = $runs->first(fn (AutomationRun $run): bool => in_array($run->status, ['done', 'partial'], true) && $near($run->created_at));
        $byMember = $near($entity->switched_at);
        $switchable = $entity->isSwitchable() || $entity->isRunnable() || EntityControl::isCritical($entity) || $entity->domain() === 'climate';

        return [
            'since' => $since,
            'automation' => $run && ! $byMember ? $automations[$run->automation_id]->name : null,
            'cause' => match (true) {
                $byMember => __('Switched in the app by :name', ['name' => $entity->switchedBy->name ?? __('Former member')]),
                $run !== null => __('Switched by the automation “:name”', ['name' => $automations[$run->automation_id]->name]),
                $switchable => __('Not switched by this app: by hand, in Home Assistant or by another system'),
                default => __('Reported by the device itself'),
            },
            'story' => $run && ! $byMember ? $teller->tell($run) : null,
            'blocked' => array_values($runs->whereNotIn('status', ['done'])->unique('automation_id')->take(3)
                ->map(fn (AutomationRun $run): array => ['at' => $run->created_at, 'name' => $automations[$run->automation_id]->name, 'verdict' => $teller->tell($run)['verdict']])->all()),
            'automations' => $automations->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private static function touches(array $action, string $entityId): bool
    {
        return in_array($entityId, [$action['entity_id'] ?? null, ...(array) ($action['entities'] ?? [])], true);
    }
}
