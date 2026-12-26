<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BankAccount;
use App\Models\BookkeepingEntry;
use App\Models\ExternalLink;
use App\Models\PaperlessInstance;
use App\Models\RealEstate;
use App\Support\AiException;
use App\Support\Business\BookkeepingCategories;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\FinanceReceiptAi;
use App\Support\Paperless\PaperlessClassifierAi;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessException;
use App\Support\Paperless\PaperlessFiling;
use App\Support\Paperless\PaperlessInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The paperless inbox for the app: documents that still carry an inbox tag are filed as a private
 * expense, a property invoice, a business receipt or a task; the document stays in paperless.
 */
class PaperlessInboxController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        $householdId = $this->householdId();
        $instances = PaperlessInstance::query()->availableTo($user)->orderBy('name')->get();
        $instance = $request->filled('instance') ? $this->instance($request) : PaperlessInstance::defaultFor($user);
        $targets = PaperlessInbox::targetsFor($user);
        $realEstates = in_array('real_estate', $targets, true) ? PaperlessFiling::realEstates($user, $householdId) : collect();
        $documents = [];
        $tagNames = [];
        $error = null;

        if ($instance) {
            try {
                $client = PaperlessClient::for($instance, $user);
                $documents = $client->inbox();
                $tagNames = $documents === [] ? [] : $client->tags();
            } catch (PaperlessException $exception) {
                $error = $exception->getMessage();
            }
        }

        $linked = ExternalLink::where('household_id', $householdId)->where('paperless_instance_id', $instance?->id)->whereIn('paperless_document_id', array_column($documents, 'id'))->pluck('paperless_document_id')->all();
        $labels = PaperlessFiling::targetLabels();

        return $this->ok([
            'instances' => $instances->map(fn (PaperlessInstance $one): array => ['id' => $one->id, 'name' => $one->name])->all(),
            'instance' => $instance?->id,
            'error' => $error,
            'documents' => array_map(function (array $document) use ($instance, $tagNames, $realEstates, $targets, $linked): array {
                $tags = array_values(array_intersect_key($tagNames, array_flip($document['tags'])));

                return [
                    'id' => $document['id'],
                    'title' => $document['title'],
                    'created' => $document['created'],
                    'excerpt' => mb_substr(trim((string) $document['content']), 0, 200),
                    'tags' => $tags,
                    'linked' => in_array($document['id'], $linked, true),
                    'suggestion' => PaperlessFiling::suggestion((int) $instance?->id, $document['id'], $document['title'], $tags, $realEstates, $targets),
                ];
            }, $documents),
            'ai' => ['sort' => PaperlessClassifierAi::isConfigured(), 'read' => FinanceReceiptAi::isConfigured()],
            'targets' => array_map(fn (string $target): array => ['key' => $target, 'label' => $labels[$target]], $targets),
            'real_estates' => $realEstates->map(fn (RealEstate $realEstate): array => ['id' => $realEstate->id, 'name' => $realEstate->name])->values()->all(),
            'accounts' => in_array('finance', $targets, true) ? BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->orderBy('name')->get()->map(fn (BankAccount $account): array => ['id' => $account->id, 'name' => $account->name])->all() : [],
            'categories' => in_array('finance', $targets, true) ? collect(FinanceCategories::all())->reject(fn (array $category): bool => in_array($category['group'], ['income', 'transfer'], true))->map(fn (array $category, string $key): array => ['key' => $key, 'label' => $category['label']])->values()->all() : [],
            'business_categories' => in_array('business', $targets, true) ? collect(BookkeepingCategories::forKind(BookkeepingEntry::EXPENSE))->map(fn (array $category, string $key): array => ['key' => $key, 'label' => $category['label']])->values()->all() : [],
        ]);
    }

    /**
     * Lets the AI sort all documents of the inbox at once; the list then carries its suggestions.
     */
    public function classify(Request $request, PaperlessClassifierAi $ai): JsonResponse
    {
        abort_unless(PaperlessClassifierAi::isConfigured(), 422, __('The AI is not set up.'));
        $user = $this->user();
        $instance = $this->instance($request);

        try {
            $client = PaperlessClient::for($instance, $user);
            $documents = $client->inbox();
            $tagNames = $documents === [] ? [] : $client->tags();
            $documents = array_map(fn (array $document): array => $document + ['tag_names' => array_values(array_intersect_key($tagNames, array_flip($document['tags'])))], $documents);
            $targets = PaperlessInbox::targetsFor($user);
            $realEstates = in_array('real_estate', $targets, true) ? PaperlessFiling::realEstates($user, $this->householdId()) : collect();
            $suggestions = $ai->classify($instance->id, $documents, $targets, $realEstates->mapWithKeys(fn (RealEstate $realEstate): array => [$realEstate->id => trim($realEstate->name.' '.$realEstate->street.' '.$realEstate->city)])->all());
        } catch (PaperlessException|AiException $exception) {
            abort(502, $exception->getMessage());
        }

        return $this->ok(['sorted' => count($suggestions)]);
    }

    /**
     * Lets the AI read date, payee, amount and category from the document.
     */
    public function read(Request $request, int $document): JsonResponse
    {
        abort_unless(FinanceReceiptAi::isConfigured(), 422, __('The AI is not set up.'));
        $data = $request->validate(['target' => ['required', 'in:finance,real_estate,business']]);
        abort_unless(in_array($data['target'], PaperlessInbox::targetsFor($this->user()), true), 422);
        $client = PaperlessClient::for($this->instance($request), $this->user());

        try {
            $response = $client->file($document, 'preview');
        } catch (Throwable) {
            abort(502, __('The document could not be loaded from paperless.'));
        }

        try {
            $result = PaperlessFiling::read($data['target'], $response->body(), (string) $response->header('Content-Type'));
        } catch (AiException $exception) {
            abort(502, $exception->getMessage());
        }

        return $this->ok($result ?? abort(422, __('The AI can only read PDFs and images.')));
    }

    /**
     * Creates the booking, invoice, receipt or task, links the document and (by default) takes it
     * out of the paperless inbox.
     */
    public function file(Request $request, int $document): JsonResponse
    {
        $user = $this->user();
        $instance = $this->instance($request);
        $data = $request->validate(PaperlessFiling::rules((string) $request->input('target'), PaperlessInbox::targetsFor($user)));
        $client = PaperlessClient::for($instance, $user);

        try {
            $title = $client->document($document)['title'];
        } catch (PaperlessException $exception) {
            abort(502, $exception->getMessage());
        }

        $link = PaperlessFiling::file($user, $this->householdId(), $instance, $document, $title, $data);

        return $this->ok([
            'type' => $link->linkable_type,
            'id' => $link->linkable_id,
            // False: filed, but paperless kept the inbox tag.
            'removed' => ! ($data['remove_from_inbox'] ?? true) || $this->removeFromInbox($client, $document),
        ], 201);
    }

    /**
     * Only removes the inbox tag in paperless (nothing to file).
     */
    public function dismiss(Request $request, int $document): JsonResponse
    {
        abort_unless($this->removeFromInbox(PaperlessClient::for($this->instance($request), $this->user()), $document), 502, __('paperless could not remove the inbox tag.'));

        return $this->ok();
    }

    private function removeFromInbox(PaperlessClient $client, int $document): bool
    {
        try {
            $client->removeFromInbox($document);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function instance(Request $request): PaperlessInstance
    {
        return PaperlessInstance::query()->availableTo($this->user())->findOrFail($request->integer('instance'));
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.')))->id;
    }
}
