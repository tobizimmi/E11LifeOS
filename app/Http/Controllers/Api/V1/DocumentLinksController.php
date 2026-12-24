<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ExternalLink;
use App\Models\PaperlessInstance;
use App\Models\Transaction;
use App\Support\ExternalLinks;
use App\Support\Finance\TransactionDocuments;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Documents and mails attached to entries, pages, trips and so on. Paperless documents stay in
 * paperless – only the id is stored; the link is visible to exactly those who see the entry.
 */
class DocumentLinksController extends ApiController
{
    public function __construct(private PaperlessDocuments $documents) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(ExternalLinks::TYPES)], 'id' => ['required', 'integer']]);
        $householdId = $this->householdId();
        abort_if(ExternalLinks::resolve($this->user(), $householdId, $data['type'], (int) $data['id']) === null, 404);

        $links = ExternalLink::where('household_id', $householdId)->where('linkable_type', $data['type'])->where('linkable_id', (int) $data['id'])->orderBy('id')->get();
        // Paperless may have finished an upload in the meantime.
        $links->filter(fn (ExternalLink $link): bool => $link->isPending())->each(fn (ExternalLink $link) => rescue(fn () => $this->documents->settle($link), report: false));

        return $this->ok($links->map(fn (ExternalLink $link) => $this->linkData($link))->all());
    }

    /**
     * A photo or file: to paperless when it is connected, otherwise kept in the app.
     */
    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(ExternalLinks::TYPES)],
            'id' => ['required', 'integer'],
            'file' => ['required', 'file', 'max:30720', 'mimes:pdf,eml,msg,jpg,jpeg,png,webp,txt,doc,docx,odt'],
            'title' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $this->user();
        $householdId = $this->householdId();
        abort_if(ExternalLinks::resolve($user, $householdId, $data['type'], (int) $data['id']) === null, 404);
        $file = $request->file('file') ?? abort(422);
        $title = trim((string) ($data['title'] ?? ''));
        $instance = PaperlessDocuments::connected($user);

        if ($instance !== null) {
            return $this->ok($this->linkData($this->documents->attach($instance, $user, $householdId, $data['type'], (int) $data['id'], $file, $title ?: null)), 201);
        }

        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $name = $title !== '' ? $title.'.'.$extension : $file->getClientOriginalName();

        return $this->ok($this->linkData(ExternalLink::create([
            'household_id' => $householdId, 'created_by' => $user->id, 'linkable_type' => $data['type'], 'linkable_id' => (int) $data['id'], 'kind' => ExternalLink::FILE,
            'title' => mb_substr($name, 0, 255),
            'path' => $file->storeAs('external/'.$householdId, Str::uuid().'.'.$extension, ExternalLink::DISK),
            'mime_type' => $file->getMimeType(),
        ])), 201);
    }

    /**
     * A file kept in the app (also one still waiting for paperless).
     */
    public function file(int $link): StreamedResponse
    {
        $model = ExternalLink::where('household_id', $this->householdId())->findOrFail($link);
        abort_unless($model->path && ExternalLinks::canSee($this->user(), $model) && Storage::disk(ExternalLink::DISK)->exists($model->path), 404);

        return Storage::disk(ExternalLink::DISK)->download($model->path, basename($model->path), ['Content-Type' => $model->mime_type ?: 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Tags the invoice linked to a booking as paid in paperless and notes the booking there.
     */
    public function markPaid(int $link): JsonResponse
    {
        $user = $this->user();
        $householdId = $this->householdId();
        $model = ExternalLink::where('household_id', $householdId)->where('linkable_type', 'transaction')->where('kind', ExternalLink::PAPERLESS)->whereNotNull('paperless_document_id')->findOrFail($link);
        $transaction = ExternalLinks::resolve($user, $householdId, 'transaction', (int) $model->linkable_id);
        $instance = $model->paperlessInstance;
        abort_unless($transaction instanceof Transaction && $instance?->isAvailableTo($user), 404);

        try {
            TransactionDocuments::markPaid(PaperlessClient::for($instance, $user), (int) $model->paperless_document_id, $transaction);
        } catch (Throwable $exception) {
            report($exception);
            abort(502, __('paperless is not reachable.'));
        }

        return $this->ok();
    }

    /**
     * No invoice at hand: files a receipt of the booking itself in paperless.
     */
    public function bookingReceipt(int $transaction): JsonResponse
    {
        $user = $this->user();
        $householdId = $this->householdId();
        $model = Transaction::where('user_id', $user->id)->where('household_id', $householdId)->findOrFail($transaction);
        $instance = PaperlessDocuments::connected($user) ?? abort(422, __('paperless is not connected.'));

        try {
            $taskId = TransactionDocuments::sendReceipt(PaperlessClient::for($instance, $user), $model);
        } catch (Throwable $exception) {
            report($exception);
            abort(502, __('paperless is not reachable.'));
        }

        return $this->ok($this->linkData(ExternalLink::create([
            'household_id' => $householdId, 'created_by' => $user->id, 'linkable_type' => 'transaction', 'linkable_id' => $model->id, 'kind' => ExternalLink::PAPERLESS,
            'paperless_instance_id' => $instance->id, 'paperless_task_id' => mb_substr($taskId, 0, 64), 'title' => TransactionDocuments::title($model),
        ])), 201);
    }

    /**
     * How many documents still lie in the app instead of paperless.
     */
    public function local(): JsonResponse
    {
        return $this->ok(['connected' => PaperlessDocuments::connected($this->user()) !== null, 'count' => $this->documents->localCount($this->user())]);
    }

    public function moveLocal(): JsonResponse
    {
        return $this->ok(['moved' => $this->documents->moveAll($this->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(ExternalLinks::TYPES)],
            'id' => ['required', 'integer'],
            'kind' => ['required', Rule::in([ExternalLink::PAPERLESS, ExternalLink::MAIL])],
            'instance' => ['required_if:kind,paperless', 'nullable', 'integer'],
            'document' => ['required_if:kind,paperless', 'nullable', 'integer'],
            'url' => ['required_if:kind,mail', 'nullable', 'string', 'max:2000'],
            'title' => ['nullable', 'string', 'max:255'],
        ]);
        $householdId = $this->householdId();
        abort_if(ExternalLinks::resolve($this->user(), $householdId, $data['type'], (int) $data['id']) === null, 404);
        $base = ['household_id' => $householdId, 'created_by' => $this->user()->id, 'linkable_type' => $data['type'], 'linkable_id' => (int) $data['id']];

        if ($data['kind'] === ExternalLink::MAIL) {
            abort_unless(ExternalLinks::isMailUrl((string) $data['url']), 422, __('Paste the link to the e-mail (e.g. message://, https://mail.google.com/…, Outlook link).'));
            $link = ExternalLink::create($base + ['kind' => ExternalLink::MAIL, 'url' => trim((string) $data['url']), 'title' => trim((string) ($data['title'] ?? '')) ?: __('E-mail (:app)', ['app' => ExternalLinks::mailApp((string) $data['url'])])]);

            return $this->ok($this->linkData($link), 201);
        }

        $instance = PaperlessInstance::query()->availableTo($this->user())->find((int) $data['instance']) ?? abort(404);
        $documentId = (int) $data['document'];

        // The document must really exist on that instance – otherwise any id could be attached.
        try {
            $exists = PaperlessClient::for($instance, $this->user())->document($documentId)['id'] === $documentId;
        } catch (Throwable) {
            $exists = false;
        }

        abort_unless($exists, 404, __('The document was not found in paperless.'));

        $link = ExternalLink::where($base)->where('paperless_instance_id', $instance->id)->where('paperless_document_id', $documentId)->first()
            ?? ExternalLink::create($base + ['kind' => ExternalLink::PAPERLESS, 'paperless_instance_id' => $instance->id, 'paperless_document_id' => $documentId, 'title' => mb_substr(trim((string) ($data['title'] ?? '')) ?: '#'.$documentId, 0, 255)]);

        return $this->ok($this->linkData($link), 201);
    }

    public function destroy(int $link): JsonResponse
    {
        $model = ExternalLink::where('household_id', $this->householdId())->findOrFail($link);
        abort_unless(ExternalLinks::canSee($this->user(), $model), 404);
        $model->delete();

        return $this->ok();
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.')))->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function linkData(ExternalLink $link): array
    {
        return [
            'id' => $link->id,
            'kind' => $link->kind,
            'title' => $link->title,
            'url' => $link->kind === ExternalLink::MAIL ? $link->url : null,
            'instance' => $link->paperless_instance_id,
            'document' => $link->paperless_document_id,
            'pending' => $link->isPending() || ($link->kind === ExternalLink::FILE && $link->paperless_instance_id !== null),
            'file' => $link->path ? basename($link->path) : null,
        ];
    }
}
