<?php

namespace App\Support;

use App\Models\User;

/**
 * The settings of every area in one place (Profile & settings): what is set right there, and links to
 * the rest. An area appears as soon as it has a view level, a link or a form here.
 *
 * @phpstan-type Link array{icon: string, label: string, text: string, url: string, shared: bool}
 * @phpstan-type Module array{key: string, group: string, label: string, icon: string, level: ?string, links: list<Link>, form: ?string, words: string}
 */
class ModuleSettings
{
    /** Areas whose settings are a form of their own, shown in place. */
    private const FORMS = ['recipes' => 'recipes.category-list', 'meal_plan' => 'recipes.rules'];

    /**
     * @return list<Module> in menu order
     */
    public static function for(User $user): array
    {
        $links = self::links();
        $modules = [];

        foreach (Navigation::modules($user) as $key => $module) {
            $own = $links[$key] ?? [];
            $level = ViewLevel::applies($key) ? ViewLevel::of($user, $key) : null;

            if ($own !== [] || $level !== null || isset(self::FORMS[$key])) {
                $modules[] = [
                    'key' => $key, 'group' => $module['group'], 'label' => $module['label'], 'icon' => $module['icon'], 'level' => $level, 'links' => $own, 'form' => self::FORMS[$key] ?? null,
                    'words' => mb_strtolower($module['label'].' '.match ($key) {
                        'recipes' => __('Recipe categories').' ', 'meal_plan' => __('Fixed patterns').' ', default => '',
                    }.implode(' ', array_map(fn (array $link): string => $link['label'].' '.$link['text'], $own))),
                ];
            }
        }

        // The groups of the menu, each in one piece.
        $order = array_flip(array_keys(Navigation::groups()));
        usort($modules, fn (array $a, array $b): int => $order[$a['group']] <=> $order[$b['group']]);

        return $modules;
    }

    /**
     * Where the settings of an area are, for links from its pages.
     */
    public static function url(string $area): string
    {
        return route('profile').'#tab-'.$area;
    }

    /**
     * @return array<string, list<Link>>
     */
    private static function links(): array
    {
        $link = fn (string $icon, string $label, string $text, string $url, bool $shared = false): array => ['icon' => $icon, 'label' => $label, 'text' => $text, 'url' => $url, 'shared' => $shared];
        $profile = route('profile');
        $pdf = $link('document-text', __('PDF design'), __('Colour, font, paper size and what a recipe shows'), route('pdf.editor'), true);

        return [
            'tasks' => [
                $link('bell', __('Reminders'), __('When and how you are reminded'), $profile.'#tab-notifications'),
                $link('folder', __('Spaces'), __('Order tasks and pages by topic'), route('spaces.index'), true),
            ],
            'calendar' => [$link('link', __('Connect calendars'), __('Google Calendar and the address for other calendar apps'), $profile.'#tab-connections')],
            'mail' => [
                $link('archive-box', __('Archive & swipe gestures'), __('When mails go to the archive, what a swipe does'), route('mail.index', ['tidy' => 'tidy'])),
                $link('funnel', __('Own rules'), __('Sort senders and subjects by yourself'), route('mail.index', ['tidy' => 'rules'])),
                $link('envelope', __('Mail accounts'), __('Add an account, signature, notifications'), route('mail.index')),
            ],
            'shopping' => [$link('map-pin', __('Stores & walking route'), __('Order of the aisles in your store'), route('shopping-list.index', ['stores' => 1]), true)],
            'meal_plan' => [$link('sparkles', __('AI planner'), __('Diet, allergies, dislikes and kitchen'), route('recipes.planner'))],
            'recipes' => [
                $pdf,
                $link('book-open', __('Make a cookbook'), __('Chapters, order and title page'), route('recipes.cookbook.plan')),
                $link('link', __('Import'), __('From websites, photos and other apps'), route('recipes.import')),
            ],
            'notes' => [
                $link('folder', __('Spaces'), __('Order tasks and pages by topic'), route('spaces.index'), true),
                $link('sparkles', __('Tidy up'), __('Empty, double and unfiled pages'), route('notes.cleanup')),
            ],
            'finance' => [
                $link('banknotes', __('Accounts'), __('Names, balances and who sees them'), route('finance.index', ['tab' => 'accounts'])),
                $link('chart-bar', __('Budgets'), __('Limits per month and category'), route('finance.index', ['tab' => 'budgets'])),
            ],
            'portfolio' => [
                $link('adjustments-horizontal', __('Portfolio settings'), __('Default portfolio, taxes, benchmark and automatic jobs'), route('portfolio.settings')),
                $link('credit-card', __('Bank connections'), __('Fetch bookings and holdings automatically'), route('portfolio.banking')),
            ],
            'business' => [$link('briefcase', __('Company details'), __('Address, tax, invoice numbers and texts'), route('business.settings'))],
            'smart_home' => [$link('bolt', __('Connections'), __('Home Assistant and other systems'), route('smart-home.index'), true)],
            'trips' => [$link('clipboard-document-check', __('Packing templates'), __('Lists you use again and again'), route('trips.packing-templates'))],
            'documents' => [$link('link', __('Paperless'), __('Connect your document archive'), $profile.'#tab-connections')],
            'household' => [$link('user-group', __('Members'), __('Invite, roles and responsibilities'), route('household.show'), true)],
            'groups' => [$link('share', __('Groups & sharing'), __('Who sees what beyond the household'), route('groups.index'))],
            'pdf' => [$link('document-text', __('PDF design'), __('Colour, font and footer of all PDFs'), route('pdf.editor'), true)],
        ];
    }
}
