<?php

namespace App\Livewire\Concerns;

use App\Support\Links;
use App\Support\Mentions;
use App\Support\Pages\LinkCards;
use Illuminate\Support\Facades\Auth;

/**
 * Search for link targets (pages, tasks, entries, recipes) used by the editor's [[ suggestions
 * and relation properties, and household members for the "@" mention autocomplete.
 * Needs InteractsWithHousehold.
 */
trait ProvidesLinkTargets
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function linkTargets(string $query, string $only = ''): array
    {
        return Links::search(mb_substr($query, 0, 100), Auth::user(), (int) $this->householdId, only: mb_substr($only, 0, 40));
    }

    /**
     * A web address as a card for the editor.
     */
    public function linkCard(string $url): ?string
    {
        return LinkCards::markdown($url, Auth::user(), (int) $this->householdId);
    }

    /**
     * Everything "@" offers in the editor: members, all that can be linked, mails and a day to be reminded.
     *
     * @return list<array<string, mixed>>
     */
    public function atTargets(string $query): array
    {
        return Mentions::everything(mb_substr(trim($query), 0, 60), Auth::user(), (int) $this->householdId, method_exists($this, 'remindFromPage'));
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function mentionTargets(string $query): array
    {
        return Mentions::search(mb_substr($query, 0, 100), (int) $this->householdId);
    }
}
