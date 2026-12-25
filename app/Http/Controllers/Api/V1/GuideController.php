<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\GuidePdfController;
use App\Models\Household;
use App\Support\Guide;
use App\Support\Navigation;
use App\Support\Onboarding;
use App\Support\PracticeData;
use App\Support\StartSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The guide for the app: one card per area the member may use, the short version, the hints for new
 * members, the three questions at the start and the examples to practise with.
 */
class GuideController extends ApiController
{
    public function __invoke(): JsonResponse
    {
        $user = $this->user();
        $cards = Guide::cards($user);

        return $this->ok([
            // Lists of pairs, as an object with questions as keys would lose its order in the app.
            'cards' => array_map(fn (array $card): array => ['questions' => array_map(fn (string $question, string $answer): array => ['question' => $question, 'answer' => $answer], array_keys($card['faq']), array_values($card['faq']))] + $card, array_values($cards)),
            'groups' => array_map(fn (string $key, string $title): array => ['key' => $key, 'title' => $title], array_keys(Navigation::groups()), array_values(Navigation::groups())),
            'short' => Guide::short(),
            'hints' => array_values(array_filter(array_keys($cards), fn (string $key): bool => Guide::hintsFor($user, $key))),
            'practising' => PracticeData::exists($user),
        ]);
    }

    /**
     * Closes the hint of one area, or all hints for good (without a key).
     */
    public function seen(Request $request): JsonResponse
    {
        $key = $request->validate(['key' => ['nullable', 'string', 'max:40']])['key'] ?? null;
        $key === null ? Guide::hideHints($this->user()) : Guide::markSeen($this->user(), $key);

        return $this->ok();
    }

    public function pdf(Request $request): Response
    {
        return app(GuidePdfController::class)($request);
    }

    public function questions(): JsonResponse
    {
        $stored = ($this->user()->nav_preferences ?? [])['start'] ?? null;
        $questions = StartSetup::questions();
        $list = fn (array $options): array => array_map(fn (string $key, array $option): array => ['key' => $key, 'emoji' => $option[0], 'label' => $option[1], 'hint' => $option[2] ?? null], array_keys($options), array_values($options));

        return $this->ok([
            'who' => $list($questions['who']),
            'goals' => $list($questions['goals']),
            'services' => $list($questions['services']),
            'max_goals' => StartSetup::MAX_GOALS,
            'answers' => is_array($stored) ? StartSetup::clean($stored) : null,
        ]);
    }

    /**
     * What the menu would be with these answers; with `apply` it becomes the menu.
     */
    public function setUp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'who' => ['required', 'string', 'max:20'],
            'goals' => ['present', 'array', 'max:10'],
            'goals.*' => ['string', 'max:20'],
            'services' => ['present', 'array', 'max:10'],
            'services.*' => ['string', 'max:20'],
            'apply' => ['sometimes', 'boolean'],
        ]);
        $user = $this->user();
        $answers = StartSetup::clean($data);
        $modules = Navigation::modules($user);
        $areas = array_map(fn (string $key): array => ['key' => $key, 'label' => $modules[$key]['label']], StartSetup::areas($user, $answers));

        if (! ($data['apply'] ?? false)) {
            return $this->ok(['areas' => $areas, 'next' => []]);
        }

        StartSetup::apply($user, $answers);

        return $this->ok(['areas' => $areas, 'next' => Onboarding::next($user->refresh(), $answers['who'])]);
    }

    public function practise(): JsonResponse
    {
        PracticeData::create($this->user(), $this->household()->id);

        return $this->ok(['practising' => true], 201);
    }

    public function endPractice(): JsonResponse
    {
        PracticeData::remove($this->user());

        return $this->ok(['practising' => false]);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
