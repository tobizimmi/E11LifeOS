<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Today\WeekReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The week in review for the app: what got done, what keeps being put off and the plan for the new week.
 */
class WeekReviewController extends ApiController
{
    public function show(): JsonResponse
    {
        $review = $this->review();

        return $this->ok([
            'done' => $review->done(),
            'done_before' => count($review->done(1)),
            'postponed' => $review->postponed(),
            'habits' => $review->habits(),
            'days' => $review->days(),
            'plan' => $review->plan(),
            'reminds' => WeekReview::reminds($this->user()),
        ]);
    }

    /**
     * Accepts the plan (day null: the task stays as it is); `today/undo` takes the answer back.
     */
    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['tasks' => ['present', 'array', 'max:50'], 'tasks.*.id' => ['required', 'integer'], 'tasks.*.date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today']]);
        $days = [];

        foreach ($data['tasks'] as $row) {
            $days[(int) $row['id']] = $row['date'] ?? null;
        }

        return $this->ok(['undo' => $this->review()->accept($days)]);
    }

    public function reminder(Request $request): JsonResponse
    {
        WeekReview::saveReminds($this->user(), (bool) $request->validate(['on' => ['required', 'boolean']])['on']);

        return $this->ok();
    }

    private function review(): WeekReview
    {
        return new WeekReview($this->user(), $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.')));
    }
}
