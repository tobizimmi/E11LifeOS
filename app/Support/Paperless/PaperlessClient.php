<?php

namespace App\Support\Paperless;

use App\Models\PaperlessInstance;
use App\Models\User;
use App\Support\Security\PrivateNetwork;
use App\Support\Security\UrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * REST client for a user's paperless-ngx instance (token authentication). The documents stay
 * in paperless; the app only searches, links, previews, uploads and edits their metadata.
 */
class PaperlessClient
{
    /**
     * API version the app is written for; older instances are asked without a version.
     */
    private const API_VERSION = 5;

    /** After waiting in vain nobody asks for this long, so an outage slows down one page and not all. */
    public const PAUSE_SECONDS = 60;

    /** A failure that came faster than this held nobody up. */
    private const LONG_WAIT_SECONDS = 3;

    public function __construct(private string $baseUrl, private string $token, private ?int $householdId = null) {}

    /**
     * Client for an instance the user may use (own or shared with the household).
     */
    public static function for(PaperlessInstance $instance, User $user): self
    {
        abort_unless($instance->isAvailableTo($user), 404);

        return new self($instance->baseUrl(), (string) $instance->token, $instance->household_id);
    }

    /**
     * Normalises and checks a paperless address: http(s) only, no credentials, and never the
     * server itself (loopback, link-local and metadata addresses).
     */
    public static function normaliseUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');

        if (! UrlGuard::hasValidShape($url)) {
            return null;
        }

        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        if (in_array($host, ['localhost', 'metadata.google.internal'], true) || ! UrlGuard::isNotLocalHost($host)) {
            return null;
        }

        return preg_replace('#/api$#', '', $url);
    }

    public function documentUrl(int $id): string
    {
        return $this->baseUrl.'/documents/'.$id.'/details';
    }

    /**
     * Total number of documents – used to test the connection, so it asks in any case.
     */
    public function count(): int
    {
        Cache::forget($this->pauseKey());

        return (int) $this->get('/api/documents/', ['page_size' => 1])->json('count');
    }

    /**
     * Full-text search, newest first.
     *
     * @return list<array{id: int, title: string, created: ?string, correspondent: ?int}>
     */
    public function search(string $query, int $limit = 12): array
    {
        $parameters = ['page_size' => $limit, 'ordering' => '-created', 'truncate_content' => 'true'];

        if (trim($query) !== '') {
            $parameters['query'] = trim($query);
        }

        return collect($this->get('/api/documents/', $parameters)->json('results') ?? [])
            ->map(fn (array $document) => [
                'id' => (int) $document['id'],
                'title' => (string) ($document['title'] ?? ''),
                'created' => isset($document['created']) ? substr((string) $document['created'], 0, 10) : null,
                'correspondent' => $document['correspondent'] ?? null,
            ])->values()->all();
    }

    /**
     * Full-text search as you type: the best matches first with the text around the hit. Paperless
     * itself only finds whole words; without a hit the words are searched as beginnings.
     *
     * @return list<array{id: int, title: string, created: ?string, snippet: string}>
     */
    public function searchText(string $term, int $limit = 8, ?string $from = null, ?string $to = null, ?string $order = null): array
    {
        $find = fn (string $query): array => $this->get('/api/documents/', array_filter(['page_size' => $limit, 'truncate_content' => 'true', 'query' => $query, 'created__date__gte' => $from, 'created__date__lte' => $to, 'ordering' => $order]))->json('results') ?? [];
        $results = $find(trim($term));
        $words = preg_split('/[^\p{L}\p{N}]+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($results === [] && $words !== []) {
            $results = $find(implode(' ', array_map(fn (string $word) => $word.'*', $words)));
        }

        return collect($results)->map(fn (array $document) => [
            'id' => (int) $document['id'],
            'title' => (string) ($document['title'] ?? ''),
            'created' => isset($document['created']) ? substr((string) $document['created'], 0, 10) : null,
            'snippet' => str(html_entity_decode(strip_tags((string) ($document['__search_hit__']['highlights'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'))->squish()->limit(140)->toString(),
        ])->values()->all();
    }

    /**
     * A page of documents for the archive view, with optional filters. Documents stay in paperless;
     * this only reads them through the API.
     *
     * @param  array{query?: ?string, tag?: ?int, correspondent?: ?int, document_type?: ?int, created_from?: ?string, created_to?: ?string, ordering?: ?string}  $filters
     * @return array{count: int, pages: int, page: int, results: list<array{id: int, title: string, created: ?string, correspondent: ?int, document_type: ?int, tags: list<int>}>}
     */
    public function documents(array $filters = [], int $page = 1, int $perPage = 24): array
    {
        $parameters = array_filter([
            'page' => max(1, $page),
            'page_size' => $perPage,
            'ordering' => $filters['ordering'] ?? '-created',
            'truncate_content' => 'true',
            'query' => filled($filters['query'] ?? null) ? trim((string) $filters['query']) : null,
            'tags__id__all' => $filters['tag'] ?? null,
            'correspondent__id' => $filters['correspondent'] ?? null,
            'document_type__id' => $filters['document_type'] ?? null,
            'created__date__gte' => $filters['created_from'] ?? null,
            'created__date__lte' => $filters['created_to'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        $response = $this->get('/api/documents/', $parameters);
        $count = (int) $response->json('count');

        return [
            'count' => $count,
            'page' => max(1, $page),
            'pages' => (int) max(1, (int) ceil($count / $perPage)),
            'results' => collect($response->json('results') ?? [])->map(fn (array $document) => [
                'id' => (int) $document['id'],
                'title' => (string) ($document['title'] ?? ''),
                'created' => isset($document['created']) ? substr((string) $document['created'], 0, 10) : null,
                'correspondent' => $document['correspondent'] !== null ? (int) $document['correspondent'] : null,
                'document_type' => $document['document_type'] !== null ? (int) $document['document_type'] : null,
                'tags' => array_map('intval', (array) ($document['tags'] ?? [])),
            ])->values()->all(),
        ];
    }

    /**
     * Permanently deletes a document in paperless (irreversible).
     */
    public function deleteDocument(int $id): void
    {
        $this->send(fn (PendingRequest $request) => $request->delete($this->baseUrl.'/api/documents/'.$id.'/'));
    }

    /**
     * Documents that still carry an inbox tag (newly consumed, e.g. from a mail rule), newest first.
     *
     * @return list<array{id: int, title: string, created: ?string, tags: list<int>, content: string}>
     */
    public function inbox(int $limit = 25): array
    {
        return collect($this->get('/api/documents/', ['is_in_inbox' => 'true', 'page_size' => $limit, 'ordering' => '-added', 'truncate_content' => 'true'])->json('results') ?? [])
            ->map(fn (array $document) => [
                'id' => (int) $document['id'],
                'title' => (string) ($document['title'] ?? ''),
                'created' => isset($document['created']) ? substr((string) $document['created'], 0, 10) : null,
                'tags' => array_map('intval', (array) ($document['tags'] ?? [])),
                'content' => mb_substr(trim((string) ($document['content'] ?? '')), 0, 300),
            ])->values()->all();
    }

    /**
     * Ids of the tags paperless treats as inbox tags.
     *
     * @return list<int>
     */
    public function inboxTagIds(): array
    {
        return Cache::remember('paperless-inbox-tags:'.md5($this->baseUrl.$this->token), 600, fn () => collect($this->get('/api/tags/', ['is_inbox_tag' => 'true', 'page_size' => 100])->json('results') ?? [])
            ->filter(fn (array $tag) => (bool) ($tag['is_inbox_tag'] ?? true))
            ->map(fn (array $tag) => (int) $tag['id'])->values()->all());
    }

    /**
     * Removes the inbox tags from a document, so it leaves the inbox in paperless too.
     */
    public function removeFromInbox(int $id): void
    {
        $inboxTags = $this->inboxTagIds();
        $tags = array_values(array_diff($this->document($id)['tags'], $inboxTags));

        $this->update($id, ['tags' => $tags]);
    }

    /**
     * @return array{id: int, title: string, created: ?string, correspondent: ?int, document_type: ?int, tags: list<int>, notes: list<array{id: ?int, note: string, created: ?string}>}
     */
    public function document(int $id): array
    {
        $document = $this->get('/api/documents/'.$id.'/')->json();

        return [
            'id' => (int) $document['id'],
            'title' => (string) ($document['title'] ?? ''),
            'created' => isset($document['created']) ? substr((string) $document['created'], 0, 10) : null,
            'correspondent' => ($document['correspondent'] ?? null) !== null ? (int) $document['correspondent'] : null,
            'document_type' => ($document['document_type'] ?? null) !== null ? (int) $document['document_type'] : null,
            'tags' => array_map('intval', (array) ($document['tags'] ?? [])),
            'notes' => collect($document['notes'] ?? [])->map(fn ($note) => ['id' => isset($note['id']) ? (int) $note['id'] : null, 'note' => (string) ($note['note'] ?? ''), 'created' => isset($note['created']) ? substr((string) $note['created'], 0, 10) : null])->all(),
        ];
    }

    /**
     * All tags (id => name), cached for ten minutes.
     *
     * @return array<int, string>
     */
    public function tags(): array
    {
        return Cache::remember('paperless-tags:'.md5($this->baseUrl.$this->token), 600, fn () => collect($this->get('/api/tags/', ['page_size' => 1000])->json('results') ?? [])
            ->mapWithKeys(fn (array $tag) => [(int) $tag['id'] => (string) $tag['name']])->sort()->all());
    }

    /**
     * All correspondents (id => name), cached for ten minutes.
     *
     * @return array<int, string>
     */
    public function correspondents(): array
    {
        return Cache::remember('paperless-correspondents:'.md5($this->baseUrl.$this->token), 600, fn () => collect($this->get('/api/correspondents/', ['page_size' => 1000])->json('results') ?? [])
            ->mapWithKeys(fn (array $item) => [(int) $item['id'] => (string) $item['name']])->sort()->all());
    }

    /**
     * All document types (id => name), cached for ten minutes.
     *
     * @return array<int, string>
     */
    public function documentTypes(): array
    {
        return Cache::remember('paperless-document-types:'.md5($this->baseUrl.$this->token), 600, fn () => collect($this->get('/api/document_types/', ['page_size' => 1000])->json('results') ?? [])
            ->mapWithKeys(fn (array $item) => [(int) $item['id'] => (string) $item['name']])->sort()->all());
    }

    /**
     * Thumbnail, preview (PDF/image) or original file.
     */
    public function file(int $id, string $variant): Response
    {
        abort_unless(in_array($variant, ['thumb', 'preview', 'download'], true), 404);

        return $this->unlessPaused(fn () => $this->send(fn (PendingRequest $request) => $request->timeout(30)->get($this->baseUrl.'/api/documents/'.$id.'/'.$variant.'/')));
    }

    /**
     * Uploads a file for consumption; returns the task id.
     *
     * @param  list<int>  $tagIds
     */
    public function upload(UploadedFile $file, ?string $title = null, array $tagIds = []): string
    {
        return $this->uploadContents((string) file_get_contents($file->getRealPath()), $file->getClientOriginalName(), $title, $tagIds);
    }

    /**
     * Uploads generated content (e.g. a PDF) for consumption; returns the task id.
     *
     * @param  list<int>  $tagIds
     * @param  ?string  $created  date of the document (Y-m-d)
     */
    public function uploadContents(string $contents, string $filename, ?string $title = null, array $tagIds = [], ?string $created = null, ?int $correspondentId = null, ?int $documentTypeId = null): string
    {
        $data = array_filter([
            'title' => $title,
            'created' => $created,
            'correspondent' => $correspondentId,
            'document_type' => $documentTypeId,
        ]);

        foreach (array_values(array_unique($tagIds)) as $index => $tagId) {
            $data['tags['.$index.']'] = $tagId;
        }

        // Large files over a slow home connection: the scheduler has time, a waiting page does not (the
        // document is then queued).
        $response = $this->send(fn (PendingRequest $request) => $request->timeout(app()->runningInConsole() ? 300 : 50)
            ->attach('document', $contents, $filename)
            ->post($this->baseUrl.'/api/documents/post_document/', $data));

        return trim((string) $response->body(), "\" \n");
    }

    /**
     * Id of the tag with this name (ignoring case); created when it does not exist yet.
     */
    public function ensureTag(string $name): int
    {
        foreach ($this->tags() as $id => $tagName) {
            if (mb_strtolower($tagName) === mb_strtolower($name)) {
                return $id;
            }
        }

        $tag = $this->send(fn (PendingRequest $request) => $request->post($this->baseUrl.'/api/tags/', ['name' => $name]))->json();
        Cache::forget('paperless-tags:'.md5($this->baseUrl.$this->token));

        return (int) $tag['id'];
    }

    /**
     * The document id once paperless has consumed an upload, null while it is still running,
     * false if it failed.
     */
    public function taskResult(string $taskId): int|false|null
    {
        $task = $this->get('/api/tasks/', ['task_id' => $taskId])->json('0');

        return match ($task['status'] ?? null) {
            'SUCCESS' => isset($task['related_document']) ? (int) $task['related_document'] : false,
            'FAILURE' => false,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data  e.g. ['title' => …, 'tags' => [1, 2]]
     */
    public function update(int $id, array $data): void
    {
        $this->send(fn (PendingRequest $request) => $request->patch($this->baseUrl.'/api/documents/'.$id.'/', $data));
    }

    public function addNote(int $id, string $note): void
    {
        $this->send(fn (PendingRequest $request) => $request->post($this->baseUrl.'/api/documents/'.$id.'/notes/', ['note' => $note]));
    }

    private function request(): PendingRequest
    {
        $accept = Cache::get($this->versionCacheKey()) === 'none' ? 'application/json' : 'application/json; version='.self::API_VERSION;

        return Http::withHeaders(['Authorization' => 'Token '.$this->token, 'Accept' => $accept])->connectTimeout(5)->timeout(10)->withoutRedirecting()
            ->withOptions(PrivateNetwork::httpOptions($this->baseUrl, $this->householdId));
    }

    /**
     * Sends a request and throws on errors. Older paperless versions reject the API version the
     * app asks for (HTTP 406 "Invalid version"): then the request is repeated without a version,
     * which is remembered for this address.
     *
     * @param  \Closure(PendingRequest): Response  $call
     */
    private function send(\Closure $call): Response
    {
        $response = $call($this->request());

        if ($response->status() === 406 && str_contains($response->body(), 'version') && Cache::get($this->versionCacheKey()) !== 'none') {
            Cache::put($this->versionCacheKey(), 'none', now()->addDay());
            $response = $call($this->request());
        }

        return $response->throw();
    }

    /**
     * For what a page only reads: uploads and changes always try.
     *
     * @param  \Closure(): Response  $read
     */
    private function unlessPaused(\Closure $read): Response
    {
        if (Cache::has($this->pauseKey())) {
            throw PaperlessException::paused();
        }

        $start = now();

        try {
            return $read();
        } catch (ConnectionException $exception) {
            if ($start->diffInSeconds(now()) >= self::LONG_WAIT_SECONDS) {
                Cache::put($this->pauseKey(), true, self::PAUSE_SECONDS);
            }

            throw $exception;
        }
    }

    private function pauseKey(): string
    {
        return 'paperless-pause:'.md5($this->baseUrl);
    }

    private function versionCacheKey(): string
    {
        return 'paperless-api-version:'.md5($this->baseUrl);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function get(string $path, array $query = []): Response
    {
        try {
            return $this->unlessPaused(fn () => $this->send(fn (PendingRequest $request) => $request->get($this->baseUrl.$path, $query)));
        } catch (PaperlessException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PaperlessException(__('paperless is not reachable: :message', ['message' => class_basename($exception).' '.str($exception->getMessage())->limit(120)]), 0, $exception);
        }
    }
}
