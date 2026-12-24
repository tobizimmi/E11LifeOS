<?php

namespace App\Support\Paperless;

use App\Models\Attachment;
use App\Models\BookkeepingEntry;
use App\Models\ExternalLink;
use App\Models\Item;
use App\Models\PaperlessInstance;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Documents live in paperless, the app only keeps the link. A file stays here until paperless has really
 * taken it in, so nothing gets lost when paperless is down or refuses a file.
 */
class PaperlessDocuments
{
    /** What counts as a document; pictures in notes and lists stay in the app. */
    public const EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'txt', 'eml', 'msg'];

    private const BATCH = 25;

    public static function connected(User $user): ?PaperlessInstance
    {
        return PaperlessInstance::defaultFor($user);
    }

    public static function isDocument(string $filename): bool
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * Files an upload in paperless and links it to a record.
     *
     * @param  string  $type  see ExternalLinks::TYPES; the caller has checked that the member may see the record
     */
    public function attach(PaperlessInstance $instance, User $user, int $householdId, string $type, int $id, UploadedFile $file, ?string $title = null): ExternalLink
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $path = $file->storeAs('external/'.$householdId, Str::uuid().'.'.preg_replace('/[^a-z0-9]/', '', $extension), ExternalLink::DISK);

        $link = ExternalLink::create([
            'household_id' => $householdId, 'created_by' => $user->id, 'linkable_type' => $type, 'linkable_id' => $id,
            'kind' => ExternalLink::FILE, 'paperless_instance_id' => $instance->id, 'path' => $path, 'mime_type' => $file->getMimeType(),
            'title' => mb_substr(trim((string) $title) ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 0, 255),
        ]);
        $this->send($link);

        return $link;
    }

    /**
     * Hands a waiting file to paperless. Returns whether paperless accepted it; otherwise it is tried again later.
     */
    public function send(ExternalLink $link): bool
    {
        $user = User::find($link->created_by);
        $instance = $link->paperlessInstance;

        if ($link->kind !== ExternalLink::FILE || ! $user || ! $instance?->isAvailableTo($user) || ! $link->path || ! Storage::disk(ExternalLink::DISK)->exists($link->path)) {
            return false;
        }

        try {
            $extension = pathinfo($link->path, PATHINFO_EXTENSION);
            $taskId = PaperlessClient::for($instance, $user)->uploadContents((string) Storage::disk(ExternalLink::DISK)->get($link->path), (Str::slug($link->title) ?: 'dokument').'.'.$extension, $link->title);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        $link->update(['kind' => ExternalLink::PAPERLESS, 'paperless_task_id' => mb_substr($taskId, 0, 64)]);

        return true;
    }

    /**
     * Asks what became of an upload: once paperless has the document, the local file is removed; if paperless
     * refused it, the file simply stays in the app.
     */
    public function settle(ExternalLink $link): void
    {
        $user = User::find($link->created_by);

        if (! $link->isPending() || ! $link->paperless_task_id || ! $user || ! $link->paperlessInstance?->isAvailableTo($user)) {
            return;
        }

        $result = PaperlessClient::for($link->paperlessInstance, $user)->taskResult($link->paperless_task_id);

        if (is_int($result)) {
            $path = $link->path;
            $link->update(['paperless_document_id' => $result, 'paperless_task_id' => null, 'path' => null]);

            if ($path) {
                Storage::disk(ExternalLink::DISK)->delete($path);
            }
        } elseif ($result === false) {
            $link->update($link->path
                ? ['kind' => ExternalLink::FILE, 'paperless_instance_id' => null, 'paperless_task_id' => null]
                : ['paperless_task_id' => null, 'title' => mb_substr('⚠ '.$link->title.' – '.__('paperless could not process the file'), 0, 255)]);
        }
    }

    /**
     * Sends what is waiting and settles finished uploads (scheduler).
     */
    public function flush(): int
    {
        $done = 0;

        foreach (ExternalLink::where('kind', ExternalLink::FILE)->whereNotNull('paperless_instance_id')->whereNotNull('path')->with('paperlessInstance')->orderBy('updated_at')->limit(self::BATCH)->get() as $link) {
            // Failing ones go to the end of the queue.
            $this->send($link) ? $done++ : $link->touch();
        }

        foreach (ExternalLink::where('kind', ExternalLink::PAPERLESS)->whereNull('paperless_document_id')->whereNotNull('paperless_task_id')->whereNotNull('path')->with('paperlessInstance')->orderBy('updated_at')->limit(self::BATCH * 2)->get() as $link) {
            rescue(fn () => $this->settle($link), report: false);
            $link->touch();
        }

        return $done;
    }

    // ── Documents that are still stored in the app ───────────────────────

    /**
     * How many documents of the member are kept in the app although paperless is connected.
     */
    public function localCount(User $user): int
    {
        return $this->localLinks($user)->count() + $this->localAttachments($user)->count() + $this->localReceipts($user)->count();
    }

    /**
     * Puts all of them in the queue to paperless; they stay linked where they are now.
     */
    public function moveAll(User $user): int
    {
        $instance = self::connected($user);

        if (! $instance) {
            return 0;
        }

        $moved = 0;

        foreach ($this->localLinks($user) as $link) {
            $link->update(['paperless_instance_id' => $instance->id]);
            $moved++;
        }

        foreach ($this->localAttachments($user) as $attachment) {
            if ($this->queueCopy($instance, $user, (int) $attachment->household_id, 'item', (int) $attachment->item_id, Attachment::DISK, $attachment->path, $attachment->original_name, $attachment->mime_type)) {
                $attachment->delete();
                $moved++;
            }
        }

        foreach ($this->localReceipts($user) as $record) {
            $invoice = $record instanceof RealEstateInvoice;
            $householdId = $invoice ? (int) RealEstate::whereKey($record->real_estate_id)->value('household_id') : (int) $record->household_id;
            $disk = $invoice ? RealEstateInvoice::RECEIPT_DISK : BookkeepingEntry::RECEIPT_DISK;
            $name = $invoice ? trim($record->vendor.' '.$record->number) : trim($record->description.' '.Carbon::parse($record->booked_on)->format('d.m.Y'));

            if ($this->queueCopy($instance, $user, $householdId, $invoice ? 'real_estate_invoice' : 'bookkeeping_entry', (int) $record->id, $disk, (string) $record->receipt_path, $name.'.'.pathinfo((string) $record->receipt_path, PATHINFO_EXTENSION), (string) $record->receipt_mime)) {
                Storage::disk($disk)->delete((string) $record->receipt_path);
                $record->update(['receipt_path' => null, 'receipt_name' => null, 'receipt_mime' => null]);
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * Copies a stored file into the queue; false (and nothing changed) when the copy is not complete.
     */
    private function queueCopy(PaperlessInstance $instance, User $user, int $householdId, string $type, int $id, string $disk, string $path, string $name, ?string $mime): bool
    {
        if ($householdId === 0 || ! Storage::disk($disk)->exists($path)) {
            return false;
        }

        $contents = (string) Storage::disk($disk)->get($path);
        $target = 'external/'.$householdId.'/'.Str::uuid().'.'.(preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($name, PATHINFO_EXTENSION))) ?: 'bin');

        if ($contents === '' || ! Storage::disk(ExternalLink::DISK)->put($target, $contents) || Storage::disk(ExternalLink::DISK)->get($target) !== $contents) {
            return false;
        }

        ExternalLink::create([
            'household_id' => $householdId, 'created_by' => $user->id, 'linkable_type' => $type, 'linkable_id' => $id, 'kind' => ExternalLink::FILE,
            'paperless_instance_id' => $instance->id, 'path' => $target, 'mime_type' => $mime, 'title' => mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 255),
        ]);

        return true;
    }

    /**
     * @return Collection<int, ExternalLink>
     */
    private function localLinks(User $user): Collection
    {
        return ExternalLink::where('created_by', $user->id)->where('kind', ExternalLink::FILE)->whereNull('paperless_instance_id')->whereNotNull('path')->get()->toBase();
    }

    /**
     * Files at pages and entries that are documents. One used inside a text or a file column stays, its place would be empty.
     *
     * @return Collection<int, Attachment>
     */
    private function localAttachments(User $user): Collection
    {
        $attachments = Attachment::where('created_by', $user->id)->whereNotNull('item_id')->get()->filter(fn (Attachment $attachment) => self::isDocument($attachment->original_name));
        $items = Item::whereIn('id', $attachments->pluck('item_id')->unique())->get()->keyBy('id');

        return $attachments->filter(function (Attachment $attachment) use ($items) {
            $item = $items->get($attachment->item_id);

            if (! $item) {
                return false;
            }

            $text = (string) json_encode($item->content, JSON_UNESCAPED_SLASHES);
            // File columns hold a list of attachment ids.
            $inColumn = (bool) preg_match('/\[[^\[\]{}]*(?<!\d)'.$attachment->id.'(?!\d)[^\[\]{}]*\]/', (string) json_encode($item->properties));

            return ! $inColumn && ! preg_match('#/attachments/'.$attachment->id.'(?!\d)#', $text);
        })->values()->toBase();
    }

    /**
     * Receipts of the small business and invoices of properties.
     *
     * @return Collection<int, BookkeepingEntry|RealEstateInvoice>
     */
    private function localReceipts(User $user): Collection
    {
        return collect([
            ...BookkeepingEntry::where('user_id', $user->id)->whereNotNull('receipt_path')->get(),
            ...RealEstateInvoice::where('created_by', $user->id)->whereNotNull('receipt_path')->get(),
        ]);
    }
}
