<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\Item;
use App\Models\Trip;
use App\Models\TripParticipant;
use App\Support\Life\GroupTrip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API for group trips: participants with their personal links and replies, the texts for
 * WhatsApp and the password-protected trip folder.
 */
class TripGroupController extends ApiController
{
    public function show(int $trip): JsonResponse
    {
        return $this->group($this->find($trip));
    }

    public function storeParticipants(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['names' => ['required_without:travelers', 'nullable', 'string', 'max:3000'], 'travelers' => ['sometimes', 'boolean']]);
        GroupTrip::addParticipants($model, ($data['travelers'] ?? false) ? (string) $model->travelers : (string) ($data['names'] ?? ''));

        return $this->group($model);
    }

    public function updateParticipant(Request $request, int $participant): JsonResponse
    {
        $model = $this->participant($participant);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'personal_info' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(TripParticipant::STATUSES)],
        ]);
        $model->update([
            'name' => $data['name'],
            'phone' => $this->text($data, 'phone'),
            'email' => $this->text($data, 'email'),
            'personal_info' => $this->text($data, 'personal_info'),
            'status' => $data['status'],
        ]);

        return $this->group($model->trip);
    }

    public function destroyParticipant(int $participant): JsonResponse
    {
        $model = $this->participant($participant);
        $model->delete();

        return $this->group($model->trip);
    }

    /**
     * A new personal link; the old one stops working.
     */
    public function renewParticipant(int $participant): JsonResponse
    {
        $model = $this->participant($participant);
        $model->update(['share_token' => Str::random(40)]);

        return $this->group($model->trip);
    }

    /**
     * Saves what was sent: the information for participants and what the folder shows.
     */
    public function updateFolder(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate([
            'meeting_point' => ['nullable', 'string', 'max:255'],
            'organizer_contact' => ['nullable', 'string', 'max:150'],
            'group_info' => ['nullable', 'string', 'max:5000'],
            'share_references' => ['sometimes', 'boolean'],
            'plan' => ['sometimes', 'boolean'],
            'ideas' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'boolean'],
        ]);
        $texts = array_intersect_key($data, array_flip(['meeting_point', 'organizer_contact', 'group_info']));
        $model->update(array_map(fn (?string $value) => trim((string) $value) ?: null, $texts) + (isset($data['share_references']) ? ['share_references' => (bool) $data['share_references']] : []));

        if ($shows = array_intersect_key($data, array_flip(['plan', 'ideas', 'notes']))) {
            GroupTrip::updateFolderOptions($model, array_map(boolval(...), $shows));
        }

        return $this->group($model);
    }

    public function searchPages(Request $request, int $trip): JsonResponse
    {
        $this->find($trip);
        $query = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));

        return $this->ok(GroupTrip::selectablePages($this->user(), $this->household()->id)
            ->when($query !== '', fn ($pages) => $pages->whereRaw('LOWER(items.title) LIKE ?', ['%'.mb_strtolower($query).'%']))
            ->orderBy('title')->limit(20)->get(['id', 'title', 'icon'])->map($this->pageData(...))->all());
    }

    public function storePage(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['page' => ['required', 'integer']]);
        GroupTrip::addPage($model, GroupTrip::selectablePages($this->user(), $this->household()->id)->findOrFail($data['page']));

        return $this->group($model);
    }

    public function destroyPage(int $trip, int $page): JsonResponse
    {
        $model = $this->find($trip);
        GroupTrip::removePage($model, $page);

        return $this->group($model);
    }

    public function storeLink(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['title' => ['nullable', 'string', 'max:150'], 'url' => ['required', 'url:http,https', 'max:1000']]);
        GroupTrip::addLink($model, $data['title'] ?? null, $data['url']);

        return $this->group($model);
    }

    public function destroyLink(int $trip, int $index): JsonResponse
    {
        $model = $this->find($trip);
        GroupTrip::removeLink($model, $index);

        return $this->group($model);
    }

    /**
     * Turns the folder on with a password, or changes the password of the folder that is on.
     */
    public function share(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['password' => ['required', 'string', 'min:6', 'max:100']]);
        $model->update(['share_password' => $data['password']] + ($model->share_token ? [] : ['share_token' => Str::random(40)]));

        return $this->group($model);
    }

    public function expiry(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $data = $request->validate(['days' => ['present', 'nullable', 'integer', 'in:7,30,90']]);
        abort_unless((bool) $model->share_token, 422);
        $model->forceFill(['share_expires_at' => $this->linkExpiry($data['days'])])->save();

        return $this->group($model);
    }

    public function unshare(int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $model->update(['share_token' => null, 'share_expires_at' => null, 'share_password' => null]);

        return $this->group($model);
    }

    private function group(Trip $trip): JsonResponse
    {
        $trip = $trip->fresh(['participants', 'bookings']) ?? abort(404);
        $folderLink = $trip->share_token ? route('trips.folder', $trip->share_token) : null;
        $options = GroupTrip::folderOptions($trip);
        $summary = GroupTrip::summary($trip, $folderLink);
        $costs = GroupTrip::costs($trip);

        return $this->ok([
            'statuses' => collect(TripParticipant::statuses())->map(fn (array $status, string $key) => ['key' => $key] + $status)->values()->all(),
            'participants' => $trip->participants->map(fn (TripParticipant $participant) => $this->participantData($trip, $participant, $costs))->all(),
            'travelers' => $trip->participants->isEmpty() ? ($trip->travelers ?: null) : null,
            'summary' => $summary,
            'summary_whatsapp' => GroupTrip::whatsappUrl($summary),
            'folder' => [
                'meeting_point' => $trip->meeting_point,
                'organizer_contact' => $trip->organizer_contact,
                'group_info' => $trip->group_info,
                'share_references' => (bool) $trip->share_references,
                'plan' => $options['plan'],
                'ideas' => $options['ideas'],
                'notes' => $options['notes'],
                'pages' => GroupTrip::folderPages($trip)->map($this->pageData(...))->all(),
                'links' => $options['links'],
                'files' => GroupTrip::files($trip)->count(),
                'url' => $folderLink,
                'expires_at' => $this->moment($trip->share_expires_at),
            ],
        ]);
    }

    /**
     * @param  array<string, array{paid: float, owed: float, balance: float}>  $costs
     * @return array<string, mixed>
     */
    private function participantData(Trip $trip, TripParticipant $participant, array $costs): array
    {
        $link = $participant->share_token ? route('trips.participant', $participant->share_token) : null;
        $message = $link ? GroupTrip::personalMessage($trip, $participant, $link) : null;

        return [
            'id' => $participant->id,
            'name' => $participant->name,
            'phone' => $participant->phone,
            'email' => $participant->email,
            'personal_info' => $participant->personal_info,
            'status' => $participant->status,
            'reply' => $participant->reply,
            'replied_at' => $this->moment($participant->replied_at),
            'balance' => $costs[mb_strtolower(trim($participant->name))]['balance'] ?? null,
            'url' => $link,
            'message' => $message,
            'whatsapp' => $message ? GroupTrip::whatsappUrl($message, $participant->whatsappNumber()) : null,
        ];
    }

    /**
     * @return array{id: int, title: string, icon: string}
     */
    private function pageData(Item $page): array
    {
        return ['id' => $page->id, 'title' => (string) $page->title, 'icon' => $page->icon ?: Item::DEFAULT_PAGE_ICON];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function text(array $data, string $key): ?string
    {
        return trim((string) ($data[$key] ?? '')) ?: null;
    }

    private function participant(int $id): TripParticipant
    {
        $participant = TripParticipant::findOrFail($id);
        $this->find($participant->trip_id);

        return $participant;
    }

    private function find(int $id): Trip
    {
        return Trip::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404);
    }
}
