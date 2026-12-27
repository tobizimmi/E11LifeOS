<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\PaperlessInstance;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessException;
use App\Support\Paperless\PaperlessUploader;
use App\Support\Paperless\ScanPdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Scan documents with the phone camera: capture several pages, enhance them, join them into one
 * PDF and send it to paperless. If paperless is unreachable the PDF is cached and the scheduler
 * retries the upload later, so a scan is never lost. PDF files from the computer go to paperless as
 * they are, each as a document of its own.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold, WithFileUploads;

    private const MAX_FILES = 10;

    private const MAX_KILOBYTES = 51200;

    /** After this time the remaining files are queued: the web server ends requests that take too long. */
    private const SEND_SECONDS = 25;

    public string $title = '';

    public ?int $instanceId = null;

    public ?string $message = null;

    public bool $queued = false;

    /** @var list<int> paperless tag ids chosen for the scan */
    public array $selectedTagIds = [];

    public ?int $correspondentId = null;

    public ?int $documentTypeId = null;

    /** @var array<int, string> */
    public array $tags = [];

    /** @var array<int, string> */
    public array $correspondents = [];

    /** @var array<int, string> */
    public array $documentTypes = [];

    public bool $optionsFailed = false;

    /** @var array<int, mixed> PDF files that were just chosen */
    public array $incoming = [];

    /** @var list<TemporaryUploadedFile> checked PDF files waiting to be sent */
    #[Locked]
    public array $documents = [];

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->instanceId = PaperlessInstance::defaultFor($this->currentUser())?->id;
        $this->loadOptions();
    }

    /**
     * Loads the tags, correspondents and document types of the chosen instance (empty when
     * paperless is offline – scanning still works and is queued).
     */
    public function loadOptions(): void
    {
        $this->reset('tags', 'correspondents', 'documentTypes', 'optionsFailed');
        $instance = PaperlessInstance::query()->availableTo($this->currentUser())->find($this->instanceId);

        if ($instance === null) {
            return;
        }

        try {
            $client = PaperlessClient::for($instance, $this->currentUser());
            $this->tags = $client->tags();
            $this->correspondents = $client->correspondents();
            $this->documentTypes = $client->documentTypes();
        } catch (PaperlessException) {
            $this->optionsFailed = true;
        }
    }

    public function updatedInstanceId(): void
    {
        $this->reset('selectedTagIds', 'correspondentId', 'documentTypeId');
        $this->loadOptions();
    }

    public function toggleTag(int $tagId): void
    {
        $this->selectedTagIds = in_array($tagId, $this->selectedTagIds, true)
            ? array_values(array_diff($this->selectedTagIds, [$tagId]))
            : [...$this->selectedTagIds, $tagId];
    }

    public function clearProblems(): void
    {
        $this->message = null;
        $this->resetValidation();
    }

    /**
     * Checks the chosen PDF files and puts them on the list; several rounds add up.
     */
    public function updatedIncoming(): void
    {
        $this->message = null;
        $files = $this->incoming;
        $this->incoming = [];

        if (count($this->documents) + count($files) > self::MAX_FILES) {
            $this->addError('documents', __('At most :max PDF files at once.', ['max' => self::MAX_FILES]));

            return;
        }

        foreach ($files as $file) {
            $valid = $file instanceof TemporaryUploadedFile
                && validator(['file' => $file], ['file' => ['file', 'mimes:pdf', 'max:'.self::MAX_KILOBYTES]])->passes()
                && str_contains((string) file_get_contents($file->getRealPath(), length: 1024), '%PDF-');

            if ($valid) {
                $this->documents[] = $file;
            } else {
                $this->addError('documents', __(':name is not a PDF file or larger than :mb MB.', ['name' => $file instanceof TemporaryUploadedFile ? $file->getClientOriginalName() : '?', 'mb' => intdiv(self::MAX_KILOBYTES, 1024)]));
            }
        }
    }

    public function removeDocument(int $index): void
    {
        $file = $this->documents[$index] ?? null;
        $file?->delete();
        unset($this->documents[$index]);
        $this->documents = array_values($this->documents);
    }

    public function discardDocuments(): void
    {
        foreach ($this->documents as $file) {
            $file->delete();
        }

        $this->documents = [];
        $this->resetValidation();
    }

    /**
     * Builds the PDF from the captured pages and sends it together with the chosen PDF files to paperless
     * (or queues them).
     *
     * @param  list<string>  $pages  data:image/...;base64,... – one per page
     */
    public function save(array $pages, string $title): void
    {
        $this->message = null;
        $user = $this->currentUser();
        $instance = PaperlessInstance::query()->availableTo($user)->find($this->instanceId)
            ?? PaperlessInstance::defaultFor($user);

        abort_if($instance === null, 404);

        if (($pages === [] && $this->documents === []) || count($pages) > ScanPdf::MAX_PAGES) {
            $this->message = __('Please capture between 1 and :max pages.', ['max' => ScanPdf::MAX_PAGES]);

            return;
        }

        $title = trim($title);
        $outgoing = [];

        if ($pages !== []) {
            try {
                $outgoing[] = ['contents' => ScanPdf::fromImages($pages), 'title' => $title ?: __('Scan :date', ['date' => now()->format('d.m.Y H:i')])];
            } catch (\InvalidArgumentException) {
                $this->message = __('The scan could not be processed. Please try again.');

                return;
            }
        }

        foreach ($this->documents as $file) {
            // The title belongs to the scan, or to the only file; several files keep their own names.
            $own = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: __('Document');
            $outgoing[] = ['contents' => (string) $file->get(), 'title' => $title !== '' && $pages === [] && count($this->documents) === 1 ? $title : $own];
        }

        $tagIds = array_values(array_intersect(array_map('intval', $this->selectedTagIds), array_keys($this->tags)));
        $correspondentId = $this->correspondentId !== null && isset($this->correspondents[$this->correspondentId]) ? (int) $this->correspondentId : null;
        $documentTypeId = $this->documentTypeId !== null && isset($this->documentTypes[$this->documentTypeId]) ? (int) $this->documentTypeId : null;

        $waiting = 0;
        $started = now();

        foreach ($outgoing as $document) {
            $arguments = [$instance, $user, (int) $this->householdId, $document['contents'], (Str::slug($document['title']) ?: 'scan').'.pdf', $document['title'], $tagIds, $correspondentId, $documentTypeId];

            if ($started->diffInSeconds(now()) >= self::SEND_SECONDS) {
                app(PaperlessUploader::class)->queue(...$arguments);
                $waiting++;
            } else {
                $waiting += (int) app(PaperlessUploader::class)->store(...$arguments);
            }
        }

        $this->queued = $waiting > 0;
        $this->message = $this->queued
            ? trans_choice('paperless did not take it right away – the document is saved and will be uploaded automatically within a few minutes.|paperless did not take all of them right away – :count documents are saved and will be uploaded automatically within a few minutes.', $waiting)
            : trans_choice('Document sent to paperless. It appears in the inbox for filing.|:count documents sent to paperless. They appear in the inbox for filing.', count($outgoing));

        $this->discardDocuments();
        $this->reset('title', 'selectedTagIds', 'correspondentId', 'documentTypeId');
        $this->dispatch('scan-done');
        $this->dispatch('inbox-updated');
    }

    public function with(): array
    {
        $user = $this->currentUser();

        return [
            'instances' => PaperlessInstance::query()->availableTo($user)->orderBy('name')->get(),
            'pendingCount' => \App\Models\PaperlessPendingUpload::where('household_id', $this->householdId)->count(),
            'maxPages' => ScanPdf::MAX_PAGES,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">📷 {{ __('Scan or upload a document') }}</h2>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
            @if ($instances->isEmpty())
                <div class="rounded-2xl bg-white p-6 text-sm text-gray-600 shadow-xs dark:bg-gray-800 dark:text-gray-300">
                    {{ __('No paperless connection set up yet. Add one under Profile → paperless to store scans.') }}
                    <a href="{{ route('profile') }}#tab-connections" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('To the settings') }}</a>
                </div>
            @else
                <div
                    class="relative space-y-4 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800"
                    x-on:dragover="if (hasFiles($event)) { $event.preventDefault(); over = true }"
                    x-on:dragleave="if (! $el.contains($event.relatedTarget)) over = false"
                    x-on:drop="if (hasFiles($event)) { $event.preventDefault(); over = false; addFiles($event.dataTransfer.files) }"
                    x-data="documentScanner({ max: {{ $maxPages }} })"
                >
                    @if ($instances->count() > 1)
                        <div>
                            <x-input-label for="scan-instance" :value="__('paperless instance')" />
                            <select id="scan-instance" wire:model="instanceId" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                @foreach ($instances as $paperlessInstance)
                                    <option value="{{ $paperlessInstance->id }}">{{ $paperlessInstance->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div>
                        <x-input-label for="scan-title" :value="__('Title (optional)')" />
                        <x-text-input id="scan-title" wire:model="title" class="mt-1 block w-full" placeholder="{{ __('e.g. electricity bill 2026') }}" />
                    </div>

                    {{-- paperless metadata: tags, correspondent, document type --}}
                    @if ($optionsFailed)
                        <p class="text-xs text-amber-700 dark:text-amber-300">{{ __('The paperless tags could not be loaded (offline?). You can still scan – the document is queued and tagged later.') }}</p>
                    @endif

                    @if ($tags !== [])
                        <div>
                            <x-input-label :value="__('Tags')" />
                            <div class="mt-1 flex flex-wrap gap-1.5">
                                @foreach ($tags as $tagId => $tagName)
                                    <button type="button" wire:click="toggleTag({{ $tagId }})" @class([
                                        'rounded-full border px-2.5 py-1 text-xs',
                                        'border-indigo-500 bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200' => in_array($tagId, $selectedTagIds, true),
                                        'border-gray-300 text-gray-600 dark:border-gray-600 dark:text-gray-300' => ! in_array($tagId, $selectedTagIds, true),
                                    ])>{{ $tagName }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($correspondents !== [] || $documentTypes !== [])
                        <div class="grid gap-3 sm:grid-cols-2">
                            @if ($correspondents !== [])
                                <div>
                                    <x-input-label for="scan-correspondent" :value="__('Correspondent')" />
                                    <select id="scan-correspondent" wire:model="correspondentId" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                        <option value="">— {{ __('none') }} —</option>
                                        @foreach ($correspondents as $cId => $cName)
                                            <option value="{{ $cId }}">{{ $cName }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            @if ($documentTypes !== [])
                                <div>
                                    <x-input-label for="scan-doctype" :value="__('Document type')" />
                                    <select id="scan-doctype" wire:model="documentTypeId" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                                        <option value="">— {{ __('none') }} —</option>
                                        @foreach ($documentTypes as $dId => $dName)
                                            <option value="{{ $dId }}">{{ $dName }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                        </div>
                    @endif

                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        <input type="checkbox" x-model="enhance" class="rounded-sm border-gray-300 dark:border-gray-700 dark:bg-gray-900">
                        {{ __('Auto-optimise (document mode: grey, higher contrast)') }}
                    </label>

                    {{-- Live camera --}}
                    <div x-show="cameraOn" x-cloak class="overflow-hidden rounded-lg bg-black">
                        <video x-ref="video" autoplay playsinline muted class="max-h-80 w-full object-contain"></video>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <x-primary-button type="button" x-show="!cameraOn" x-on:click="startCamera()">📷 {{ __('Start camera') }}</x-primary-button>
                        <x-primary-button type="button" x-show="cameraOn" x-cloak x-on:click="capture()">➕ {{ __('Capture page') }}</x-primary-button>
                        <x-secondary-button type="button" x-show="cameraOn" x-cloak x-on:click="stopCamera()">{{ __('Stop camera') }}</x-secondary-button>
                        <x-secondary-button type="button" x-on:click="$refs.fileInput.click()">📎 {{ __('Photos or PDF files') }}</x-secondary-button>
                        <input type="file" x-ref="fileInput" accept="image/*,application/pdf,.pdf" multiple class="hidden" x-on:change="addFiles($event.target.files); $event.target.value = ''">
                    </div>

                    <p class="hidden text-xs text-gray-500 sm:block dark:text-gray-400">{{ __('On the computer you can also drop PDF files and pictures here.') }}</p>

                    <p x-show="uploading" x-cloak role="status" class="text-sm text-gray-600 dark:text-gray-300">{{ __('Uploading …') }} <span x-text="progress + ' %'"></span></p>
                    @foreach ($errors->get('documents') as $documentError)
                        <p class="text-sm text-red-600 dark:text-red-400" role="alert">{{ $documentError }}</p>
                    @endforeach

                    <p x-show="error" x-cloak x-text="error" class="text-sm text-red-600 dark:text-red-400"></p>

                    {{-- Captured pages --}}
                    <div x-show="pages.length" x-cloak>
                        <p class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-300" x-text="pages.length + ' {{ __('page(s)') }}'"></p>
                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                            <template x-for="(page, index) in pages" :key="page.id">
                                <div class="relative rounded-md border border-gray-200 dark:border-gray-700 overflow-hidden">
                                    <img :src="page.src" alt="" class="h-28 w-full object-cover bg-gray-50">
                                    <span class="absolute left-1 top-1 rounded-sm bg-black/60 px-1 text-xs text-white" x-text="index + 1"></span>
                                    <div class="absolute inset-x-0 bottom-0 flex justify-between bg-black/50 px-1 py-0.5 text-white">
                                        <button type="button" x-on:click="move(index, -1)" :disabled="index === 0" class="disabled:opacity-30">↑</button>
                                        <button type="button" x-on:click="move(index, 1)" :disabled="index === pages.length - 1" class="disabled:opacity-30">↓</button>
                                        <button type="button" x-on:click="remove(index)" class="text-red-300">✕</button>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- PDF files --}}
                    @if ($documents !== [])
                        <div>
                            <p class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-300">{{ trans_choice(':count PDF file|:count PDF files', count($documents)) }}</p>
                            <ul class="divide-y divide-gray-100 rounded-md border border-gray-200 dark:divide-gray-700 dark:border-gray-700">
                                @foreach ($documents as $index => $document)
                                    <li wire:key="document-{{ $document->getFilename() }}" class="flex items-center gap-3 px-3 py-1 text-sm">
                                        <span class="min-w-0 flex-1 truncate text-gray-800 dark:text-gray-200">📄 {{ $document->getClientOriginalName() }}</span>
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Number::fileSize($document->getSize(), 1) }}</span>
                                        <button type="button" wire:click="removeDocument({{ $index }})" class="min-h-11 min-w-11 shrink-0 text-gray-500 hover:text-red-600 dark:text-gray-400" aria-label="{{ __('Remove :name', ['name' => $document->getClientOriginalName()]) }}">✕</button>
                                    </li>
                                @endforeach
                            </ul>
                            @if (count($documents) > 1)
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Every PDF becomes a document of its own, named after its file. Tags, correspondent and type apply to all.') }}</p>
                            @endif
                        </div>
                    @endif

                    <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4 dark:border-gray-700">
                        <x-primary-button type="button" x-bind:disabled="(pages.length === 0 && $wire.documents.length === 0) || saving || uploading" x-on:click="submit()">
                            <span x-show="!saving">📤 {{ __('Send to paperless') }}</span>
                            <span x-show="saving" x-cloak>{{ __('Processing …') }}</span>
                        </x-primary-button>
                        <button type="button" x-show="pages.length || $wire.documents.length" x-cloak x-on:click="pages = []; if ($wire.documents.length) $wire.discardDocuments()" class="min-h-11 text-sm text-gray-500 underline">{{ __('Discard all') }}</button>
                    </div>

                    @if ($message)
                        <p class="rounded-md px-3 py-2 text-sm {{ $queued ? 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200' : 'bg-green-50 text-green-800 dark:bg-green-900/30 dark:text-green-200' }}" role="status">{{ $message }}</p>
                    @endif

                    <canvas x-ref="canvas" class="hidden"></canvas>

                    <div x-show="over" x-cloak class="pointer-events-none absolute inset-0 z-20 flex items-center justify-center rounded-2xl border-2 border-dashed border-indigo-400 bg-indigo-50/90 text-sm font-medium text-indigo-700 dark:bg-indigo-950/80 dark:text-indigo-200">📥 {{ __('Drop files here') }}</div>
                </div>

                @if ($pendingCount > 0)
                    <p class="mt-3 text-xs text-amber-700 dark:text-amber-300">⏳ {{ trans_choice(':count scan is waiting to be uploaded to paperless.|:count scans are waiting to be uploaded to paperless.', $pendingCount) }}</p>
                @endif

                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Tip: fill the frame with the document on a dark, plain surface for the best result. Up to :max pages per document.', ['max' => $maxPages]) }}</p>
            @endif
        </div>
    </div>
</div>

@script
<script>
    Alpine.data('documentScanner', ({ max }) => ({
        cameraOn: false,
        enhance: true,
        pages: [],
        saving: false,
        uploading: false,
        progress: 0,
        over: false,
        error: '',
        stream: null,
        nextId: 1,

        async startCamera() {
            this.error = '';
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
                this.$refs.video.srcObject = this.stream;
                this.cameraOn = true;
            } catch (e) {
                this.error = @js(__('The camera could not be opened. Use “Photos or PDF files” instead.'));
            }
        },
        stopCamera() {
            if (this.stream) { this.stream.getTracks().forEach(t => t.stop()); this.stream = null; }
            this.cameraOn = false;
        },
        capture() {
            const video = this.$refs.video;
            if (!video.videoWidth) { return; }
            this.error = '';
            this.addPage(video, video.videoWidth, video.videoHeight);
        },
        hasFiles(event) { return Array.from(event.dataTransfer?.types ?? []).includes('Files'); },
        isPdf(file) { return file.type === 'application/pdf' || /\.pdf$/i.test(file.name); },
        addFiles(files) {
            this.error = '';
            files = Array.from(files);
            this.uploadPdfs(files.filter(file => this.isPdf(file)));
            files.filter(file => !this.isPdf(file)).forEach(file => {
                if (!file.type.startsWith('image/')) { this.error = @js(__('Only pictures and PDF files can be added.')); return; }
                const img = new Image();
                img.onload = () => { this.addPage(img, img.naturalWidth, img.naturalHeight); URL.revokeObjectURL(img.src); };
                img.src = URL.createObjectURL(file);
            });
        },
        // One after another: together they could be more than the server takes in one request.
        async uploadPdfs(files) {
            if (!files.length) { return; }
            if (this.uploading) { this.error = @js(__('Please wait until the upload is finished.')); return; }
            this.uploading = true;
            this.progress = 0;
            await this.$wire.clearProblems();
            for (const [index, file] of files.entries()) {
                await new Promise(resolve => this.$wire.uploadMultiple('incoming', [file], resolve,
                    () => { this.error = @js(__('The upload failed. A PDF file may have up to 50 MB.')); resolve(); },
                    (event) => { this.progress = Math.round((index * 100 + event.detail.progress) / files.length); }));
            }
            this.uploading = false;
        },
        addPage(source, w, h) {
            if (this.pages.length >= max) { this.error = @js(__('The maximum number of pages is reached.')); return; }
            const maxDim = 1600;
            const scale = Math.min(1, maxDim / Math.max(w, h));
            const cw = Math.round(w * scale), ch = Math.round(h * scale);
            const canvas = this.$refs.canvas;
            canvas.width = cw; canvas.height = ch;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(source, 0, 0, cw, ch);
            if (this.enhance) { this.optimise(ctx, cw, ch); }
            this.pages.push({ id: this.nextId++, src: canvas.toDataURL('image/jpeg', 0.82) });
        },
        optimise(ctx, w, h) {
            const image = ctx.getImageData(0, 0, w, h);
            const d = image.data;
            const contrast = 1.45, intercept = 128 * (1 - contrast);
            for (let i = 0; i < d.length; i += 4) {
                const gray = 0.3 * d[i] + 0.59 * d[i + 1] + 0.11 * d[i + 2];
                const v = Math.max(0, Math.min(255, contrast * gray + intercept));
                d[i] = d[i + 1] = d[i + 2] = v;
            }
            ctx.putImageData(image, 0, 0);
        },
        move(index, delta) {
            const to = index + delta;
            if (to < 0 || to >= this.pages.length) { return; }
            const copy = this.pages.slice();
            [copy[index], copy[to]] = [copy[to], copy[index]];
            this.pages = copy;
        },
        remove(index) { this.pages.splice(index, 1); },
        async submit() {
            if ((!this.pages.length && !this.$wire.documents.length) || this.saving || this.uploading) { return; }
            this.saving = true;
            this.stopCamera();
            try {
                await this.$wire.save(this.pages.map(p => p.src), this.$wire.title || '');
                this.pages = [];
            } finally {
                this.saving = false;
            }
        },
        init() {
            this.$wire.$on('scan-done', () => { this.pages = []; });
            window.addEventListener('beforeunload', () => this.stopCamera());
        },
    }));
</script>
@endscript
