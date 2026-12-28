<?php

namespace App\Support;

use App\Models\ChecklistTemplate;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Templates for new pages: a small gallery built in, plus every page of the household tagged
 * "#vorlage" (or "#template"). Placeholders like "{{date}}" are filled in, see placeholders().
 */
class PageTemplates
{
    public const TAGS = ['vorlage', 'template'];

    /**
     * @return array<string, array{icon: string, title: string, description: string, body: string}>
     */
    public static function builtIn(): array
    {
        return [
            'overview' => ['icon' => '🧭', 'title' => __('Start page'), 'description' => __('Tasks, appointments and lists side by side'), 'body' => ":::columns\n:::column\n## ".__('Today')."\n\n:::embed {type=\"tasks\" scope=\"today\"} :::\n:::\n\n:::column\n## ".__('Next appointments')."\n\n:::embed {type=\"calendar\"} :::\n:::\n:::\n\n:::columns\n:::column\n## ".__('Coming up')."\n\n:::embed {type=\"tasks\" scope=\"upcoming\"} :::\n:::\n\n:::column\n## ".__('Subpages')."\n\n:::embed {type=\"subpages\"} :::\n:::\n:::\n"],
            'meeting' => ['icon' => '🗣️', 'title' => __('Meeting notes'), 'description' => __('Agenda, decisions and who does what'), 'body' => '**'.__('Date').":** {{date}}\n**".__('Participants').":** \n\n## ".__('Agenda')."\n- \n\n## ".__('Notes')."\n\n## ".__('Decisions')."\n- \n\n## ".__('To-dos')."\n- [ ] "],
            'week' => ['icon' => '🗓️', 'title' => __('Week planning'), 'description' => __('Goals, appointments and a short review'), 'body' => '## '.__('Goals this week')."\n- [ ] \n- [ ] \n\n## ".__('Appointments')."\n- \n\n## ".__('Review')."\n**".__('What went well?')."** \n**".__('What do I want to change?').'** '],
            'project' => ['icon' => '🚀', 'title' => __('Project'), 'description' => __('Goal, steps, budget and open questions'), 'body' => '## '.__('Goal')."\n\n## ".__('Steps')."\n- [ ] \n- [ ] \n\n## ".__('Budget')."\n| ".__('What').' | '.__('Cost')." |\n|---|---|\n|  |  |\n\n## ".__('Open questions')."\n- "],
            'decision' => ['icon' => '⚖️', 'title' => __('Decision'), 'description' => __('Options with pros and cons'), 'body' => '## '.__('Question')."\n\n## ".__('Option A')."\n**".__('Pros').":** \n**".__('Cons').":** \n\n## ".__('Option B')."\n**".__('Pros').":** \n**".__('Cons').":** \n\n## ".__('Decision')." ({{date}})\n"],
            'journal' => ['icon' => '📔', 'title' => __('Journal'), 'description' => __('Three questions for the day'), 'body' => "## {{date}}\n**".__('I am grateful for').":** \n**".__('Today was good because').":** \n**".__('Tomorrow I want to').':** '],
            'move' => ['icon' => '📦', 'title' => __('Moving house'), 'description' => __('Checklist from notice to address change'), 'body' => '## '.__('Before the move')."\n- [ ] ".__('Give notice on the old flat')."\n- [ ] ".__('Book a removal company or van')."\n- [ ] ".__('Request leave for the moving day')."\n\n## ".__('After the move')."\n- [ ] ".__('Register the new address (within 2 weeks)')."\n- [ ] ".__('Change address at bank, insurances and employer')."\n- [ ] ".__('Set up mail forwarding')."\n- [ ] ".__('Read the meters')],
        ];
    }

    /**
     * Pages of the household tagged as template that the user can see.
     *
     * @return Collection<int, Item>
     */
    public static function own(User $user, int $householdId): Collection
    {
        return Item::query()->forHousehold($householdId)->visibleTo($user)->where('type', Item::TYPE_NOTE)
            ->whereHas('tags', fn ($query) => $query->whereIn('name', self::TAGS))
            ->orderBy('title')->limit(100)->get();
    }

    /**
     * What is filled in when a page is made from a template, by the word between the braces.
     *
     * @return array<string, string>
     */
    public static function placeholders(?User $user = null): array
    {
        $german = [
            'datum' => now()->format('d.m.Y'), 'morgen' => now()->addDay()->format('d.m.Y'), 'wochentag' => now()->translatedFormat('l'), 'woche' => (string) now()->isoWeek,
            'monat' => now()->translatedFormat('F'), 'jahr' => now()->format('Y'), 'uhrzeit' => now()->format('H:i'), 'ich' => (string) $user?->name,
        ];

        return $german + ['date' => $german['datum'], 'tomorrow' => $german['morgen'], 'weekday' => $german['wochentag'], 'week' => $german['woche'], 'month' => $german['monat'], 'year' => $german['jahr'], 'time' => $german['uhrzeit'], 'me' => $german['ich']];
    }

    public static function fill(string $body, ?User $user = null): string
    {
        $values = self::placeholders($user);

        return (string) preg_replace_callback('/\{\{\s*(\p{L}+)\s*\}\}/u', fn (array $match): string => $values[mb_strtolower($match[1])] ?? $match[0], $body);
    }

    /**
     * Keeps a copy of a page as a template; the page itself stays an ordinary page.
     */
    public static function saveFrom(Item $page, User $user): Item
    {
        $template = $page->replicate(['public_token', 'public_expires_at']);
        $template->forceFill(['created_by' => $user->id, 'parent_id' => null, 'position' => 0])->save();
        $template->syncTagNames([...$page->tags->pluck('name')->reject(fn (mixed $name): bool => in_array($name, self::TAGS, true))->all(), self::TAGS[0]]);

        return $template;
    }

    /**
     * Title, icon, text and tags for a new page from a template ("meeting", "page:12", "checklist:3"); null when there is none.
     *
     * @return array{title: string, icon: string, body: string, tags: list<string>}|null
     */
    public static function start(string $key, User $user, int $householdId): ?array
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
        $tags = [];

        if ($kind === 'page') {
            $source = Item::query()->forHousehold($householdId)->visibleTo($user)->ofType(Item::TYPE_NOTE)->whereHas('tags', fn ($query) => $query->whereIn('name', self::TAGS))->find((int) $id);

            if ($source === null) {
                return null;
            }

            [$title, $icon, $body] = [(string) $source->title, (string) $source->icon, $source->body()];
            $tags = array_values(array_diff($source->tags->pluck('name')->map(fn (mixed $name): string => (string) $name)->all(), self::TAGS));
        } elseif ($kind === 'checklist') {
            $checklist = ChecklistTemplate::query()->visibleTo($user, $householdId)->find((int) $id);

            if ($checklist === null) {
                return null;
            }

            [$title, $icon, $body] = [$checklist->name, (string) $checklist->icon, $checklist->toMarkdown()];
        } elseif (isset(self::builtIn()[$key])) {
            ['title' => $title, 'icon' => $icon, 'body' => $body] = self::builtIn()[$key];
        } else {
            return null;
        }

        // A template that names its pages itself ("Woche {{woche}}") gets no date behind it.
        $title = str_contains($title, '{{') ? self::fill($title, $user) : $title.' '.now()->format('d.m.Y');

        return ['title' => mb_substr($title, 0, 255), 'icon' => $icon, 'body' => self::fill($body, $user), 'tags' => $tags];
    }
}
