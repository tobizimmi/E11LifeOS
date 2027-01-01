import sort from '@alpinejs/sort';
import { browserSupportsWebAuthn, startAuthentication, startRegistration } from '@simplewebauthn/browser';
import { createDeviceKey, signWithDeviceKey } from './device-key';
import { unlockMethod } from './unlock-method';

import './echo';
import 'leaflet/dist/leaflet.css';
import tripMap from './trip-map';
import entryMap from './entry-map';

const isAuthenticated = !!document.querySelector('meta[name="e11-authenticated"]');
const baseUrl = () => document.querySelector('meta[name="app-base-url"]')?.content?.replace(/\/$/, '') ?? '';

// Offline copies of pages belong to the signed-in user: drop them on the login/welcome pages.
if (!isAuthenticated && 'caches' in window) {
    caches.delete('e11lifeos-pages').catch(() => {});
}

/**
 * Inbox entries and tasks captured while offline wait in localStorage and are sent
 * (with a fresh CSRF token) as soon as the device is online again.
 */
const QUEUE_KEY = 'e11-offline-queue';

window.E11Offline = {
    items() {
        try {
            return JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]');
        } catch {
            return [];
        }
    },

    save(items) {
        localStorage.setItem(QUEUE_KEY, JSON.stringify(items));
        window.dispatchEvent(new CustomEvent('offline-queue', { detail: { count: items.length } }));
    },

    add(kind, text, options = {}) {
        const id = (crypto.randomUUID?.() ?? `${Date.now()}-${Math.random()}`).toString();
        this.save([...this.items(), { id, kind, text, ...options }]);
    },

    flushing: false,

    async flush() {
        if (this.flushing || !navigator.onLine || this.items().length === 0) {
            return;
        }

        this.flushing = true;
        let sent = 0;

        try {
            const tokenResponse = await fetch(`${baseUrl()}/offline/token`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!tokenResponse.ok) {
                return;
            }

            const { token } = await tokenResponse.json();

            for (const item of this.items()) {
                const response = await fetch(`${baseUrl()}/offline/capture`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify(item),
                });

                // Server errors and rate limits: try again later. Everything else is done with.
                if (response.status >= 500 || response.status === 429 || response.status === 419) {
                    break;
                }

                this.save(this.items().filter((queued) => queued.id !== item.id));
                sent += response.ok ? 1 : 0;
            }
        } catch {
            // Still no connection: keep everything for the next attempt.
        } finally {
            this.flushing = false;
        }

        if (sent > 0) {
            const template = document.querySelector('meta[name="e11-offline-sent"]')?.content ?? ':count sent';
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: template.replace(':count', sent) } }));
            window.Livewire?.dispatch('offline-queue-flushed');
        }
    },
};

if (isAuthenticated) {
    window.addEventListener('online', () => window.E11Offline.flush());
    window.addEventListener('load', () => window.E11Offline.flush());
}

/**
 * Update notice: an app that stays open keeps the old page (and its look) after a deploy. Coming
 * back to it asks for the current version, at most every five minutes; nothing reloads by itself,
 * so a half-written text is never lost.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('e11Update', () => ({
        ready: false,
        asked: Date.now(),
        dismissed: null,
        init() {
            this.onVisibility = () => { if (document.visibilityState === 'visible') this.ask(); };
            document.addEventListener('visibilitychange', this.onVisibility);
        },
        destroy() {
            document.removeEventListener('visibilitychange', this.onVisibility);
        },
        async ask() {
            if (Date.now() - this.asked < 300000) return;
            this.asked = Date.now();

            try {
                const response = await fetch(`${baseUrl()}/app-version`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (! response.ok) return;
                const { version } = await response.json();
                this.latest = version;
                this.ready = version !== document.querySelector('meta[name="e11-version"]')?.content && version !== this.dismissed;
            } catch (e) {
                // Offline: ask again next time.
            }
        },
        later() {
            this.dismissed = this.latest;
            this.ready = false;
        },
    }));
});

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        // Base URL is injected server-side (works whether the app is deployed
        // at the domain root or under a path, e.g. https://host/E11LifeOS).
        navigator.serviceWorker.register(`${baseUrl()}/service-worker.js`, { scope: `${baseUrl()}/` });
    });
}

document.addEventListener('alpine:init', () => {
    window.Alpine.plugin(sort);

    // Trip map with pins per day (Leaflet is loaded only there, see trip-map.js).
    window.Alpine.data('tripMap', tripMap);
    window.Alpine.data('entryMap', entryMap);

    /**
     * Page editor (Tiptap) bound to the Livewire "body" property as Markdown.
     * Tiptap is loaded on demand so pages that only display content stay light.
     * The editor instance lives in the closure, not in Alpine's reactive state:
     * wrapping it in a proxy breaks ProseMirror.
     */
    window.e11WriteAt = (event) => {
        // Links, boxes, buttons and the living lists in the page do what they always do.
        if (event.target.closest('a, button, input, select, textarea, summary, label, video, audio, .page-live, .note-embed, [wire\\:id] [wire\\:id]') || ! window.getSelection()?.isCollapsed) {
            return false;
        }

        const spot = document.caretPositionFromPoint?.(event.clientX, event.clientY) ?? document.caretRangeFromPoint?.(event.clientX, event.clientY);
        const node = spot?.offsetNode ?? spot?.startContainer;
        const block = (node?.nodeType === 3 ? node.parentElement : node)?.closest?.('p, h1, h2, h3, h4, li, blockquote, td, th, pre');
        writeAt = { text: '', offset: 0 };

        if (block && event.currentTarget.contains(block) && node.nodeType === 3) {
            const before = document.createRange();
            before.setStart(block, 0);
            before.setEnd(node, spot.offset ?? spot.startOffset);
            writeAt = { text: block.textContent.trim(), offset: before.toString().trimStart().length };
        }

        return true;
    };

    let writeAt = null;

    window.Alpine.data('pageEditor', ({ pageTitles, translations, autosave = false, writing = false }) => {
        let editor = null;
        let nudgeColumnWidth = null;
        let tablePlace = null;
        let showJoinedText = null;
        let togetherTimer = null;

        return {
            mode: 'loading',
            selectionTick: 0,
            // Raw HTML has no editor equivalent and would be dropped on save.
            hasUnsupportedContent: false,
            uploadStatus: '',

            async init() {
                try {
                    const editorModule = await import('./editor');
                    const { createPageEditor, hasUnsupportedHtml } = editorModule;
                    nudgeColumnWidth = editorModule.nudgeColumnWidth;
                    tablePlace = editorModule.tablePlace;
                    showJoinedText = editorModule.showJoinedText;

                    editor = createPageEditor(this.$refs.editor, this.$refs.bubble, {
                        markdown: this.$wire.body ?? '',
                        pageTitles: writing ? JSON.parse(this.$refs.titles?.textContent || '[]') : pageTitles,
                        translations,
                        onChange: (markdown) => {
                            this.$wire.$set('body', markdown, false);
                            this.scheduleAutosave();
                        },
                        onFiles: (files) => this.uploadFiles(files),
                        onPickFile: () => this.pickFile(),
                        onPickList: () => this.openListPicker(),
                        // After the menu has closed and taken its text away.
                        onLinkCard: () => setTimeout(() => this.insertLinkCard(window.prompt(translations.linkPreviewAsk, 'https://')), 50),
                        searchLinks: (term) => this.$wire.linkTargets(term),
                        searchMentions: (term) => this.$wire.atTargets(term),
                        remind: (date) => this.$wire.remindFromPage(date),
                        // Only a page can get pages below it.
                        addPage: writing ? (title, body = '') => this.$wire.addSubpage(title, body) : null,
                        handles: writing,
                        // A page that is not saved yet has no place where they could live.
                        embedUrl: writing ? () => (typeof this.$wire.editingId === 'number' ? `${this.$root.dataset.embeds}/${this.$wire.editingId}/embed` : null) : null,
                        leave: (url) => {
                            this.flush();
                            window.Livewire.navigate(url);
                        },
                    });

                    if (writing) {
                        editorModule.placeCursor(editor, writeAt, ! this.$wire.title);
                        writeAt = null;
                    }

                    editor.on('selectionUpdate', () => this.selectionTick++);
                    editor.on('transaction', () => this.selectionTick++);
                    this.hasUnsupportedContent = hasUnsupportedHtml(this.$wire.body ?? '');
                    this.mode = this.hasUnsupportedContent ? 'markdown' : 'rich';

                    if (writing) {
                        togetherTimer = setInterval(() => this.together(), 8000);
                        this.together();
                    }
                } catch (error) {
                    console.error(error);
                    this.mode = 'markdown';
                }
            },

            destroy() {
                clearTimeout(this.autosaveTimer);
                clearInterval(togetherTimer);
                editor?.destroy();
                editor = null;
            },

            autosaveTimer: null,

            /**
             * Existing pages save title and text a moment after typing stops; the status line
             * next to the save button listens to "page-autosave".
             */
            scheduleAutosave() {
                // Only components with an autosave() method ask for it (pages). Unknown $wire
                // properties are callable proxies, so checking editingId alone is always true.
                if (!autosave || (!writing && typeof this.$wire.editingId !== 'number')) {
                    return;
                }

                this.unsaved = true;

                clearTimeout(this.autosaveTimer);
                this.autosaveTimer = setTimeout(async () => {
                    const report = (detail) => window.dispatchEvent(new CustomEvent('page-autosave', { detail }));
                    report({ state: 'saving' });

                    try {
                        this.unsaved = false;
                        const at = await this.$wire.autosave(this.$wire.title ?? '', this.$wire.body ?? '');
                        report(at ? { state: 'saved', at } : { state: '' });
                    } catch (error) {
                        this.unsaved = true;
                        report({ state: 'error' });
                    }
                }, 1200);
            },

            unsaved: false,
            /** Who else is writing on this page right now. */
            others: [],
            asking: false,

            /**
             * Two people on one page: brings what the others wrote. While someone is typing here nothing
             * is replaced; the server joins both texts and the next quiet moment shows the result.
             */
            async together() {
                if (this.asking || document.hidden || typeof this.$wire.editingId !== 'number' || editor?.view.composing) {
                    return;
                }

                this.asking = true;
                const [title, body] = [this.$wire.title ?? '', this.$wire.body ?? ''];

                try {
                    const page = await this.$wire.together(title, body);

                    if (!page) {
                        return;
                    }

                    this.others = page.names;

                    if ((this.$wire.title ?? '') !== title || (this.$wire.body ?? '') !== body || editor?.view.composing) {
                        return;
                    }

                    clearTimeout(this.autosaveTimer);
                    this.unsaved = false;

                    if (page.body !== body || (page.title !== title && title.trim() !== '')) {
                        if (page.body !== body && this.mode === 'rich') {
                            showJoinedText(editor, page.body);
                        }

                        this.$wire.$set('body', page.body, false);
                        this.$wire.$set('title', page.title, false);
                        await this.$wire.shown(page.title, page.body);
                        this.$nextTick(() => this.$refs.title && this.grow(this.$refs.title));
                    }

                    window.dispatchEvent(new CustomEvent('page-autosave', { detail: { state: 'saved', at: page.at } }));
                } catch (error) {
                    // No connection: the ordinary saving says so.
                } finally {
                    this.asking = false;
                }
            },

            /** Leaving through a link: what was typed in the last second is saved, too. */
            flush() {
                if (writing && this.unsaved) {
                    clearTimeout(this.autosaveTimer);
                    this.unsaved = false;
                    this.$wire.autosave(this.$wire.title ?? '', this.$wire.body ?? '');
                }
            },

            async finishWriting() {
                clearTimeout(this.autosaveTimer);
                this.unsaved = false;
                await this.$wire.finishWriting(this.$wire.title ?? '', this.$wire.body ?? '');
            },

            openDetails() {
                clearTimeout(this.autosaveTimer);
                this.unsaved = false;
                this.$wire.showDetails(this.$wire.title ?? '', this.$wire.body ?? '');
            },

            grow(field) {
                field.style.height = 'auto';
                field.style.height = `${field.scrollHeight}px`;
            },

            focusStart() {
                // At once, so that not a single letter typed next is lost.
                editor?.view.focus();
                editor?.commands.setTextSelection(1);
            },

            /** "+" in the toolbar: the same list as "/", on a line of its own. */
            openBlocks() {
                const { $from } = editor.state.selection;
                const chain = editor.chain().focus();

                if ($from.parent.content.size > 0 && $from.depth > 0) {
                    const end = $from.after(1);
                    chain.insertContentAt(end, { type: 'paragraph' }).setTextSelection(end + 1);
                }

                chain.insertContent('/').run();
            },

            openBlockMenu(button) {
                editor?.storage.blockHandle?.openAtCursor(button.getBoundingClientRect());
            },

            toggleMode() {
                if (!editor) {
                    return;
                }

                if (this.mode === 'rich') {
                    this.mode = 'markdown';
                } else {
                    editor.commands.setContent(this.$wire.body ?? '', { contentType: 'markdown', emitUpdate: false });
                    this.mode = 'rich';
                    editor.commands.focus();
                }
            },

            pickFile() {
                this.$refs.file?.click();
            },

            // "/ Insert list": packing lists, checklists and shopping lists from the server.
            listPicker: { open: false, loading: false, options: [], filter: '' },

            async openListPicker() {
                this.listPicker = { open: true, loading: true, options: [], filter: '' };

                try {
                    this.listPicker.options = await this.$wire.insertableLists();
                } finally {
                    this.listPicker.loading = false;
                }
            },

            listGroups() {
                const term = this.listPicker.filter.trim().toLowerCase();
                const groups = {};

                for (const option of this.listPicker.options) {
                    if (term === '' || option.name.toLowerCase().includes(term)) {
                        (groups[option.group] ??= []).push(option);
                    }
                }

                return Object.entries(groups);
            },

            /** What was just inserted is still selected: the next block goes below it instead of in its place. */
            insertBlock(markdown) {
                const { selection } = editor.state;
                const chain = editor.chain().focus();
                (selection.node ? chain.insertContentAt(selection.to, markdown, { contentType: 'markdown' }) : chain.insertContent(markdown, { contentType: 'markdown' })).run();
            },

            pickerUrl() {
                const text = this.listPicker.filter.trim();

                return /^https?:\/\/[^\s/]+\.\S+$/i.test(text) ? text : '';
            },

            /** A web address as a card: the server reads its title, text and picture once. */
            async insertLinkCard(url) {
                this.listPicker.open = false;

                if (!url || url.trim() === 'https://') {
                    return;
                }

                this.uploadStatus = translations.linkPreviewLoading;

                try {
                    const markdown = await this.$wire.linkCard(url.trim());
                    this.uploadStatus = markdown ? '' : translations.linkPreviewFailed;

                    if (editor && markdown) {
                        this.insertBlock(markdown);
                    }
                } catch {
                    this.uploadStatus = translations.linkPreviewFailed;
                }
            },

            async insertList(key, live = false) {
                this.listPicker.open = false;

                // "newdb:<template>" creates a fresh collection (database) and embeds it live;
                // everything else is an existing list inserted as checklist or live block.
                const markdown = key.startsWith('newdb:')
                    ? await this.$wire.createDatabase(key.slice(6))
                    : await this.$wire.listMarkdown(key, live);

                if (!editor || !markdown) {
                    return;
                }

                this.insertBlock(markdown);
            },

            /**
             * Uploads files one after another and inserts each at the cursor
             * (images inline, other files as a link).
             */
            async uploadFiles(files) {
                for (const file of Array.from(files)) {
                    this.uploadStatus = `${translations.uploading} ${file.name}`;

                    try {
                        await new Promise((resolve, reject) => this.$wire.upload('attachmentUpload', file, resolve, reject));
                        const result = await this.$wire.storeAttachment();

                        if (!result) {
                            throw new Error('rejected');
                        }

                        this.insertAttachment(result);
                        this.uploadStatus = '';
                    } catch (error) {
                        this.uploadStatus = translations.uploadFailed;
                    }
                }
            },

            insertAttachment({ markdown, url, name, isImage }) {
                if (editor && this.mode === 'rich') {
                    const content = isImage
                        ? { type: 'image', attrs: { src: url, alt: name } }
                        : { type: 'text', text: `📎 ${name}`, marks: [{ type: 'link', attrs: { href: url } }] };

                    editor.chain().focus().insertContent([content, { type: 'text', text: ' ' }]).run();
                } else {
                    const body = (this.$wire.body ?? '').trimEnd();
                    this.$wire.$set('body', (body ? `${body}\n\n` : '') + markdown + '\n', false);
                    this.$wire.$refresh();
                }
            },

            isActive(name, attributes = {}) {
                return this.selectionTick >= 0 && editor?.isActive(name, attributes);
            },

            run(command, ...args) {
                editor?.chain().focus()[command](...args).run();
            },

            /** The plain table the cursor is in becomes a collection; what was typed last is saved before. */
            async tableToCollection() {
                const { index, count } = tablePlace(editor);

                if (index >= 0) {
                    clearTimeout(this.autosaveTimer);
                    this.unsaved = false;
                    await this.$wire.finishWithCollection(this.$wire.title ?? '', this.$wire.body ?? '', index, count);
                }
            },

            nudgeTableColumn(delta) {
                if (editor) {
                    nudgeColumnWidth(editor, delta);
                }
            },

            setLink() {
                const previous = editor?.getAttributes('link').href ?? '';
                const url = window.prompt(translations.linkPrompt, previous);

                if (url === null) {
                    return;
                }

                if (url.trim() === '') {
                    this.run('unsetLink');
                } else {
                    editor.chain().focus().extendMarkRange('link').setLink({ href: url.trim() }).run();
                }
            },

            // Text colour of the selection; an empty value removes the colour again.
            setTextColor(color) {
                if (!editor) {
                    return;
                }

                if (color) {
                    editor.chain().focus().setMark('textColor', { color }).run();
                } else {
                    editor.chain().focus().unsetMark('textColor').run();
                }
            },

            // Font size of the selection; an empty value removes the size again.
            setTextSize(size) {
                if (!editor) {
                    return;
                }

                if (size) {
                    editor.chain().focus().setMark('textSize', { size }).run();
                } else {
                    editor.chain().focus().unsetMark('textSize').run();
                }
            },
        };
    });


    /**
     * Cooking mode: step navigation, several kitchen timers with alarm, screen wake lock.
     */
    window.Alpine.data('cookingMode', (total) => ({
        step: 0,
        total,
        timers: [],
        wakeLock: null,
        ticker: null,

        init() {
            this.requestWakeLock();
            this.onVisibility = () => document.visibilityState === 'visible' && this.requestWakeLock();
            document.addEventListener('visibilitychange', this.onVisibility);
            this.ticker = setInterval(() => this.tick(), 250);
        },

        destroy() {
            clearInterval(this.ticker);
            document.removeEventListener('visibilitychange', this.onVisibility);
            this.wakeLock?.release().catch(() => {});
        },

        async requestWakeLock() {
            try {
                this.wakeLock = await navigator.wakeLock?.request('screen') ?? null;
            } catch (error) {
                this.wakeLock = null;
            }
        },

        onKey(event) {
            if (['INPUT', 'TEXTAREA'].includes(event.target.tagName)) {
                return;
            }
            if (event.key === 'ArrowRight') this.next();
            if (event.key === 'ArrowLeft') this.previous();
        },

        next() {
            this.step = Math.min(this.total, this.step + 1);
        },

        previous() {
            this.step = Math.max(0, this.step - 1);
        },

        startTimer(seconds, label) {
            this.timers.push({ id: Date.now() + Math.random(), label, remaining: seconds, endsAt: Date.now() + seconds * 1000, alerted: false });
        },

        toggleTimer(timer) {
            timer.endsAt = timer.endsAt ? null : Date.now() + timer.remaining * 1000;
        },

        removeTimer(timer) {
            this.timers = this.timers.filter((other) => other.id !== timer.id);
        },

        tick() {
            this.timers.forEach((timer) => {
                if (! timer.endsAt) {
                    return;
                }
                timer.remaining = Math.max(0, Math.ceil((timer.endsAt - Date.now()) / 1000));
                if (timer.remaining === 0 && ! timer.alerted) {
                    timer.alerted = true;
                    timer.endsAt = null;
                    this.alarm();
                }
            });
        },

        alarm() {
            navigator.vibrate?.([300, 150, 300, 150, 300]);
            try {
                const audio = new (window.AudioContext || window.webkitAudioContext)();
                [0, 0.4, 0.8].forEach((offset) => {
                    const oscillator = audio.createOscillator();
                    oscillator.frequency.value = 880;
                    oscillator.connect(audio.destination);
                    oscillator.start(audio.currentTime + offset);
                    oscillator.stop(audio.currentTime + offset + 0.25);
                });
            } catch (error) {
                // No audio available – the pulsing timer is the fallback.
            }
        },

        format(seconds) {
            const hours = Math.floor(seconds / 3600);
            const minutes = Math.floor((seconds % 3600) / 60);
            const rest = String(seconds % 60).padStart(2, '0');

            return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`;
        },
    }));

    /**
     * Scans one product after the other onto the shopping list (shopping-list/scan): the camera stays on.
     * The same code counts again only after it was out of sight for a moment. Uses the browser's
     * BarcodeDetector, or where it is missing (Safari on iPhone) ean.js and the ZXing library, loaded only then.
     */
    window.Alpine.data('productScanner', () => {
        const GONE_AFTER = 1500;
        const SHARP = { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } };
        const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code', 'data_matrix'];
        const seen = new Map();
        let stream = null;
        let timer = null;
        let helper = null;
        let gone = false;

        return {
            state: 'starting',
            flash: false,
            /** Nothing read for a while: say what helps. */
            hint: false,

            async init() {
                if (!navigator.mediaDevices?.getUserMedia) {
                    this.state = 'missing';

                    return;
                }

                try {
                    // Some browsers have the detector without a single format.
                    const known = 'BarcodeDetector' in window ? await window.BarcodeDetector.getSupportedFormats().catch(() => []) : [];
                    await (known.includes('ean_13') ? this.detect(FORMATS.filter((format) => known.includes(format))) : this.zxing());
                    this.state = gone ? 'off' : 'on';
                    helper = setTimeout(() => (this.hint = true), 7000);
                } catch {
                    this.state = 'failed';
                    this.stop();
                }
            },

            /**
             * Barcodes on packs are small: without asking for more, browsers deliver 640 × 480 pixels, where a
             * bar is hardly one pixel wide.
             */
            async openCamera() {
                stream = await navigator.mediaDevices.getUserMedia({ video: SHARP });

                if (gone) {
                    return this.stop();
                }

                const track = stream.getVideoTracks()[0];
                const can = track.getCapabilities?.() ?? {};

                // Zoomed in, the pack stays at a distance the lens can focus on. Not every camera can do it.
                await track.applyConstraints({ advanced: [{ ...(can.focusMode?.includes('continuous') ? { focusMode: 'continuous' } : {}), ...(can.zoom?.max >= 2 ? { zoom: 2 } : {}) }] }).catch(() => {});
                this.$refs.video.srcObject = stream;
                await this.$refs.video.play();
            },

            async detect(formats) {
                const detector = new window.BarcodeDetector({ formats });
                await this.openCamera();
                timer = gone ? null : setInterval(async () => (await detector.detect(this.$refs.video).catch(() => [])).forEach((code) => this.found(code.rawValue)), 200);
            },

            async zxing() {
                const libraries = await Promise.all([import('@zxing/browser'), import('@zxing/library'), import('./ean.js')]).catch(() => null);

                // Opened before an update: the file of the old version is gone. The new page has the new one.
                if (libraries === null && !sessionStorage.getItem('e11-scan-reloaded')) {
                    sessionStorage.setItem('e11-scan-reloaded', '1');
                    window.location.reload();

                    return new Promise(() => {});
                }

                sessionStorage.removeItem('e11-scan-reloaded');
                const [{ BrowserMultiFormatReader }, { BarcodeFormat, DecodeHintType }, { readEan }] = libraries;
                const reader = new BrowserMultiFormatReader(new Map([
                    [DecodeHintType.POSSIBLE_FORMATS, FORMATS.map((format) => BarcodeFormat[format.toUpperCase()])],
                    [DecodeHintType.TRY_HARDER, true],
                ]));
                const canvas = document.createElement('canvas');
                const votes = new Map();
                let round = 0;

                // A blurred digit can look like another one: a number counts once it was read again.
                const sure = (code) => {
                    const now = Date.now();
                    const read = (votes.get(code) ?? []).filter((at) => now - at < 1500);
                    votes.set(code, [...read, now]);

                    return read.length >= (code.length === 8 ? 2 : 1);
                };
                await this.openCamera();

                const look = () => {
                    if (gone) {
                        return;
                    }

                    // Barcodes first (ean.js copes with blur), now and then upright; every fourth time ZXing for QR codes.
                    const turn = round++ % 4;

                    if (turn < 3 && this.draw(canvas, turn === 1 ? 0.75 : 1, turn === 2)) {
                        const code = readEan(canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height);

                        if (code && sure(code)) {
                            this.found(code);
                        }
                    } else if (turn === 3 && this.draw(canvas, 0.85)) {
                        try {
                            this.found(reader.decodeFromCanvas(canvas).getText());
                        } catch {
                            // Nothing readable in this picture; the next one follows.
                        }
                    }

                    timer = setTimeout(look, 60);
                };

                look();
            },

            /** The middle of what is seen of the camera (the video is cut to fill its box). */
            draw(canvas, share, upright = false) {
                const video = this.$refs.video;

                if (!video.videoWidth || !video.clientWidth) {
                    return false;
                }

                const scale = Math.max(video.clientWidth / video.videoWidth, video.clientHeight / video.videoHeight);
                const width = Math.min(video.videoWidth, (video.clientWidth / scale) * share);
                const height = Math.min(video.videoHeight, (video.clientHeight / scale) * share);
                const shrink = Math.min(1, 1100 / width);
                const [w, h] = [Math.round(width * shrink), Math.round(height * shrink)];
                [canvas.width, canvas.height] = upright ? [h, w] : [w, h];
                const context = canvas.getContext('2d', { willReadFrequently: true });

                if (upright) {
                    context.setTransform(0, 1, -1, 0, h, 0);
                }

                context.drawImage(video, (video.videoWidth - width) / 2, (video.videoHeight - height) / 2, width, height, 0, 0, w, h);

                return true;
            },

            found(code) {
                const now = Date.now();
                const last = seen.get(code) ?? 0;
                seen.set(code, now);

                // Still in view, or the name of an unknown product is being typed.
                if (now - last < GONE_AFTER || this.$wire.unknownCode) {
                    return;
                }

                clearTimeout(helper);
                this.hint = false;
                navigator.vibrate?.(80);
                this.flash = true;
                setTimeout(() => (this.flash = false), 250);
                this.$wire.scan(code);
            },

            stop() {
                clearInterval(timer);
                clearTimeout(timer);
                clearTimeout(helper);
                stream?.getTracks().forEach((track) => track.stop());
                timer = helper = stream = null;
            },

            destroy() {
                gone = true;
                this.stop();
            },
        };
    });

    /**
     * Loyalty-card scanner: reads a barcode or QR code from the rear camera, or decodes one from an
     * uploaded image, using ZXing. Reports both the value and its symbology (e.g. EAN_13, QR_CODE)
     * to the Livewire component via setScanned(code, format), so the card is reproduced in the same
     * code type. Always loads ZXing (needs the format, which the native BarcodeDetector omits).
     */
    window.Alpine.data('cardScanner', () => {
        const FORMATS = ['AZTEC', 'CODABAR', 'CODE_39', 'CODE_93', 'CODE_128', 'DATA_MATRIX', 'EAN_8', 'EAN_13', 'ITF', 'MAXICODE', 'PDF_417', 'QR_CODE', 'RSS_14', 'RSS_EXPANDED', 'UPC_A', 'UPC_E', 'UPC_EAN_EXTENSION'];
        let controls = null;
        let reader = null;

        const formatName = (result) => FORMATS[result.getBarcodeFormat()] ?? 'CODE_128';

        return {
            visible: false,
            supported: !!navigator.mediaDevices?.getUserMedia,
            failed: false,
            fileError: false,

            async open() {
                this.visible = true;
                this.failed = false;
                this.fileError = false;

                if (!this.supported) {
                    return;
                }

                await this.$nextTick();

                if (!this.visible) {
                    return;
                }

                try {
                    const { BrowserMultiFormatReader } = await import('@zxing/browser');
                    reader = new BrowserMultiFormatReader(undefined, { delayBetweenScanAttempts: 120 });

                    if (!this.visible) {
                        return;
                    }

                    controls = await reader.decodeFromConstraints(
                        { video: { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } } },
                        this.$refs.video,
                        (result) => result && this.found(result.getText(), formatName(result)),
                    );
                } catch (error) {
                    this.failed = true;
                    this.stop();
                }
            },

            async decodeFile(event) {
                const file = event.target.files?.[0];
                event.target.value = '';

                if (!file) {
                    return;
                }

                this.fileError = false;
                const url = URL.createObjectURL(file);

                try {
                    const { BrowserMultiFormatReader } = await import('@zxing/browser');
                    const result = await new BrowserMultiFormatReader().decodeFromImageUrl(url);
                    this.found(result.getText(), formatName(result));
                } catch (error) {
                    this.fileError = true;
                } finally {
                    URL.revokeObjectURL(url);
                }
            },

            found(code, format) {
                navigator.vibrate?.(100);
                this.close();
                this.$wire.setScanned(code, format);
            },

            stop() {
                controls?.stop();
                controls = null;
                reader = null;
            },

            close() {
                this.stop();
                this.visible = false;
            },

            destroy() {
                this.stop();
            },
        };
    });

    /**
     * Crops an uploaded card photo/logo before it is sent to Livewire. The image is drawn on a
     * canvas inside a fixed-aspect frame (card or square) the user can pan and zoom; on confirm the
     * visible area is exported as a JPEG and uploaded to the given Livewire file property. No
     * cropping library – just canvas. Opened via a window `open-cropper` event with {target, file}.
     */
    window.Alpine.data('cardCropper', (config = {}) => {
        let img = null;
        let objectUrl = null;
        let originalFile = null;
        let dragging = false;
        let lastX = 0;
        let lastY = 0;

        return {
            visible: false,
            busy: false,
            target: null,
            ratio: 1.586, // card aspect (w / h); 1 = square (for logos)
            frameW: 300,
            frameH: 189,
            scale: 1,
            minScale: 1,
            offsetX: 0,
            offsetY: 0,
            zoomValue: 1,

            init() {
                window.addEventListener('open-cropper', (event) => this.start(event.detail.target, event.detail.file));
            },

            start(target, file) {
                if (!target || !file?.type?.startsWith('image/')) {
                    return;
                }

                this.target = target;
                originalFile = file;
                this.busy = false;
                this.ratio = 1.586;
                objectUrl && URL.revokeObjectURL(objectUrl);
                objectUrl = URL.createObjectURL(file);
                img = new Image();
                img.onload = () => {
                    this.visible = true;
                    this.$nextTick(() => { this.setFrame(); this.fit(); this.draw(); });
                };
                // Can't decode it for a preview (e.g. HEIC) – upload as is, shrunk.
                img.onerror = () => this.upload(file);
                img.src = objectUrl;
            },

            setFrame() {
                this.frameW = Math.min(320, window.innerWidth - 64);
                this.frameH = Math.round(this.frameW / this.ratio);
                const canvas = this.$refs.canvas;
                canvas.width = this.frameW;
                canvas.height = this.frameH;
            },

            setRatio(ratio) {
                this.ratio = ratio;
                this.setFrame();
                this.fit();
                this.draw();
            },

            fit() {
                this.minScale = Math.max(this.frameW / img.width, this.frameH / img.height);
                this.scale = this.minScale;
                this.zoomValue = 1;
                this.offsetX = (this.frameW - img.width * this.scale) / 2;
                this.offsetY = (this.frameH - img.height * this.scale) / 2;
                this.clamp();
            },

            clamp() {
                const w = img.width * this.scale;
                const h = img.height * this.scale;
                this.offsetX = Math.min(0, Math.max(this.frameW - w, this.offsetX));
                this.offsetY = Math.min(0, Math.max(this.frameH - h, this.offsetY));
            },

            draw() {
                if (!img) {
                    return;
                }
                const ctx = this.$refs.canvas.getContext('2d');
                ctx.clearRect(0, 0, this.frameW, this.frameH);
                ctx.drawImage(img, this.offsetX, this.offsetY, img.width * this.scale, img.height * this.scale);
            },

            point(event) {
                const rect = this.$refs.canvas.getBoundingClientRect();
                const touch = event.touches?.[0] || event;

                return { x: touch.clientX - rect.left, y: touch.clientY - rect.top };
            },

            onDown(event) {
                dragging = true;
                const p = this.point(event);
                lastX = p.x;
                lastY = p.y;
            },

            onMove(event) {
                if (!dragging) {
                    return;
                }
                event.preventDefault();
                const p = this.point(event);
                this.offsetX += p.x - lastX;
                this.offsetY += p.y - lastY;
                lastX = p.x;
                lastY = p.y;
                this.clamp();
                this.draw();
            },

            onUp() {
                dragging = false;
            },

            zoom(value) {
                const factor = Math.max(1, parseFloat(value) || 1);
                const cx = this.frameW / 2;
                const cy = this.frameH / 2;
                const ix = (cx - this.offsetX) / this.scale;
                const iy = (cy - this.offsetY) / this.scale;
                this.scale = this.minScale * factor;
                this.offsetX = cx - ix * this.scale;
                this.offsetY = cy - iy * this.scale;
                this.clamp();
                this.draw();
            },

            async confirm() {
                if (!img || this.busy) {
                    return;
                }
                this.busy = true;
                const targetW = 1000;
                const out = document.createElement('canvas');
                out.width = targetW;
                out.height = Math.round(targetW / this.ratio);
                const f = targetW / this.frameW;
                out.getContext('2d').drawImage(img, this.offsetX * f, this.offsetY * f, img.width * this.scale * f, img.height * this.scale * f);
                const blob = await new Promise((resolve) => out.toBlob(resolve, 'image/jpeg', 0.85));

                if (!blob) {
                    this.busy = false;

                    return;
                }

                this.upload(new File([blob], (this.target || 'card') + '.jpg', { type: 'image/jpeg' }));
            },

            async useOriginal() {
                if (this.busy) {
                    return;
                }
                this.busy = true;
                this.upload(await window.e11ShrinkImage(originalFile));
            },

            upload(file) {
                const target = this.target;

                if (!target) {
                    return;
                }

                this.$wire.upload(
                    target,
                    file,
                    () => this.close(),
                    () => { this.busy = false; this.$dispatch('toast', { message: config.uploadError || 'Upload failed.' }); },
                );
            },

            close() {
                this.visible = false;
                this.busy = false;
                dragging = false;
                objectUrl && URL.revokeObjectURL(objectUrl);
                objectUrl = null;
                img = null;
                originalFile = null;
                this.target = null;
            },

            destroy() {
                objectUrl && URL.revokeObjectURL(objectUrl);
            },
        };
    });

    /**
     * Dictation into a text field with the browser's speech recognition (German).
     * The recognised text is appended to the field and sent to Livewire as if typed.
     */
    window.Alpine.data('voiceInput', (inputId, submitWhenDone) => {
        const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        let recognition = null;

        return {
            supported: !!Recognition,
            listening: false,

            toggle() {
                this.listening ? recognition?.stop() : this.start();
            },

            start() {
                const input = document.getElementById(inputId);

                if (!Recognition || !input) {
                    return;
                }

                const before = input.value.trim();
                recognition = new Recognition();
                recognition.lang = document.documentElement.lang || 'de-DE';
                recognition.interimResults = true;
                recognition.continuous = false;

                recognition.onresult = (event) => {
                    const spoken = Array.from(event.results).map((result) => result[0].transcript).join('').trim();
                    input.value = [before, spoken].filter(Boolean).join(' ');
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                };
                recognition.onend = () => {
                    this.listening = false;
                    input.focus();

                    if (submitWhenDone && input.value.trim() !== '' && input.value.trim() !== before) {
                        input.form?.requestSubmit();
                    }
                };
                recognition.onerror = () => {
                    this.listening = false;
                };

                this.listening = true;
                recognition.start();
            },

            destroy() {
                recognition?.abort();
            },
        };
    });

    /**
     * x-roll: a list that is longer than its place moves through it like closing credits: it waits at the top,
     * glides to the end, waits and begins again. A finger takes over at once, and it goes on by itself later.
     */
    window.Alpine.directive('roll', (element, _, { cleanup }) => {
        // A whole page of cards (phone) may pass quicker than a list in its card.
        const SPEED = element.classList.contains('e11-page') ? 26 : 16;
        const WAIT = 6000;
        const TOUCHED = 25000;
        const still = window.matchMedia('(prefers-reduced-motion: reduce)');
        let position = 0;
        let until = performance.now() + WAIT;
        let last = 0;
        let isEnding = false;
        let frame = null;

        const step = (now) => {
            frame = requestAnimationFrame(step);
            const passed = Math.min(now - last, 100);
            last = now;
            const room = element.scrollHeight - element.clientHeight;
            element.toggleAttribute('data-rolls', room > 4);
            element.toggleAttribute('data-moved', element.scrollTop > 4);
            if (room <= 4 || now < until || document.visibilityState !== 'visible') return;

            if (isEnding) {
                isEnding = false;
                element.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 400, fill: 'forwards' }).onfinish = (event) => {
                    position = 0;
                    element.scrollTop = 0;
                    element.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 500 });
                    event.target.cancel();
                };
                until = now + WAIT + 400;

                return;
            }

            if (still.matches) {
                // Page by page instead of gliding.
                position = Math.min(room, position + element.clientHeight * 0.85);
                until = now + WAIT * 1.5;
            } else {
                position = Math.min(room, position + SPEED * passed / 1000);
            }

            element.scrollTop = position;

            if (position >= room - 0.5) {
                isEnding = true;
                until = now + WAIT;
                // The family screen changes to the next view only after everything was seen once.
                element.setAttribute('data-seen', '');
            }
        };

        const touched = () => {
            until = performance.now() + TOUCHED;
            isEnding = false;
            window.setTimeout(() => { position = element.scrollTop; }, TOUCHED - 100);
        };
        ['pointerdown', 'wheel', 'touchmove'].forEach((name) => element.addEventListener(name, touched, { passive: true }));
        frame = requestAnimationFrame(step);
        cleanup(() => {
            cancelAnimationFrame(frame);
            ['pointerdown', 'wheel', 'touchmove'].forEach((name) => element.removeEventListener(name, touched));
        });
    });

    /**
     * The family screen on the wall: clock, photos taking turns behind it, a bar that comes with a tap, and
     * adding appointments and shopping by voice (or typed, where the browser cannot listen).
     */
    window.Alpine.data('familyScreen', ({ texts, urls }) => {
        const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        // An app on the home screen of an iPad or iPhone has the recognition, but on some versions it never answers.
        // That is tried once and remembered for this version of the browser; then the microphone of the keyboard does it.
        const isAppleApp = navigator.standalone === true;
        const EARS = 'e11-kiosk-deaf';
        const remembered = () => { try { return window.localStorage.getItem(EARS) === navigator.userAgent; } catch { return false; } };
        const remember = (isDeaf) => { try { isDeaf ? window.localStorage.setItem(EARS, navigator.userAgent) : window.localStorage.removeItem(EARS); } catch { /* private window */ } };
        let misses = 0;
        // In Safari itself it listens once and stays deaf until the page is loaded anew.
        const isAppleTouch = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        let wasHeard = false;
        const SILENT = 7000;
        const quietly = (work) => {
            try {
                work();
            } catch {
                // Safari throws when it is stopped before it has begun.
            }
        };
        const BAR = 8000;
        const HOME = 3 * 60 * 1000;
        const LONGEST = 4 * 60 * 1000;
        const timers = [];
        let recognition = null;
        let hide = null;
        let home = null;
        let shown = { url: '', layer: null, at: 0 };
        let lock = null;
        let used = 0;
        let since = Date.now();
        let isTurning = false;
        let measure = null;
        let sky = null;
        let skyUntil = 0;
        const RELOCK = 'e11-kiosk-relock';
        let hinted = null;
        const LOOK = 3000;
        let isThere = true;
        let looked = 0;
        let unanswered = 0;

        return {
            now: '',
            nav: false,
            canListen: !!Recognition,
            byKeyboard: !Recognition || (isAppleApp && remembered()),
            mode: '',
            text: '',
            date: '',
            heard: null,
            done: null,
            error: '',
            listening: false,
            busy: false,
            peeking: false,
            dark: false,
            locked: false,
            hinting: false,
            asking: '',
            pin: '',
            typing: false,
            checking: false,
            lockError: '',
            canPasskey: browserSupportsWebAuthn(),

            init() {
                this.locked = this.$root.dataset.locked === '1';
                window.E11KioskLocked = this.locked;
                this.nav = this.isPinned();
                this.tick();
                timers.push(window.setInterval(() => this.tick(), 1000));
                // On a phone the cards pass behind the clock: they have to know how much room it takes.
                measure = new ResizeObserver(() => this.$root.style.setProperty('--kiosk-head', `${this.$refs.head.offsetTop + this.$refs.head.offsetHeight}px`));
                measure.observe(this.$refs.head);
                this.$watch('$wire.view', () => this.arrive());
                this.keepAwake();
                this.visible = () => document.visibilityState === 'visible' && this.keepAwake();
                document.addEventListener('visibilitychange', this.visible);
            },

            destroy() {
                timers.forEach(window.clearInterval);
                window.clearTimeout(hide);
                window.clearTimeout(home);
                document.removeEventListener('visibilitychange', this.visible);
                measure?.disconnect();
                window.E11KioskLocked = false;
                sky?.then((scene) => scene.stop());
                quietly(() => recognition?.abort());
                lock?.release?.().catch(() => {});
            },

            async keepAwake() {
                try {
                    lock = await navigator.wakeLock?.request('screen');
                } catch {
                    // The device decides on its own then.
                }
            },

            tick() {
                const before = this.now;
                this.now = new Date().toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
                this.turnPhoto();
                this.relock();
                this.look();
                this.dark = this.isUnwatched() && Date.now() - used > (Number(this.$root.dataset.awake) || 1) * 60 * 1000 && this.asking === '' && this.mode === '' && !this.$wire.showSettings;
                if (this.dark) return this.showSky('', 1);
                // Every minute for a moment, but not while somebody is speaking or setting up.
                if (before !== this.now && this.mode === '' && !this.$wire.showSettings && document.visibilityState === 'visible') this.party(this.$root.dataset.party);
                this.turnView();
                if (Date.now() > skyUntil) this.showSky(...(this.$root.dataset.sky ? JSON.parse(this.$root.dataset.sky) : ['', 1]));
            },

            showSky(kind, level) {
                if (Motion.reduced() || (!sky && !kind)) return;
                sky ??= import('./weather').then((module) => module.default(this.$refs.sky));
                sky.then((scene) => scene.set(kind, level)).catch(() => {});
            },

            /** Whether the plan says dark now: from the evening of today, or still from yesterday's. */
            isNight() {
                if (!this.$root.dataset.night) return false;
                const nights = JSON.parse(this.$root.dataset.night);
                const now = new Date();
                const [month, date, hour] = [now.getMonth(), now.getDate(), now.getHours()];
                // Nobody sleeps through the fireworks at the turn of the year.
                if (this.$root.dataset.party === 'fireworks' && ((month === 11 && date === 31 && hour >= 12) || (month === 0 && date === 1 && hour < 1))) return false;
                const minutes = (time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3));
                const at = hour * 60 + now.getMinutes();
                const day = now.getDay() || 7;
                const [today, yesterday] = [nights[day], nights[day === 1 ? 7 : day - 1]];
                const [from, until] = [minutes(today.from), minutes(today.until)];
                if (from < until ? at >= from && at < until : from > until && at >= from) return true;

                return minutes(yesterday.from) > minutes(yesterday.until) && at < minutes(yesterday.until);
            },

            /** Asks the smart home whether somebody is there (App\Support\Kiosk\Presence). */
            look() {
                if (this.$root.dataset.steered !== '1') {
                    isThere = true;
                    return;
                }
                if (Date.now() - looked < LOOK || document.visibilityState !== 'visible') return;
                looked = Date.now();
                fetch(urls.presence, { headers: { Accept: 'application/json' } }).then((answer) => (answer.ok ? answer.json() : Promise.reject(new Error()))).then(({ there }) => {
                    unanswered = 0;
                    isThere = there;
                }).catch(() => {
                    // Once may happen; without an answer for longer the screen stays on.
                    unanswered += 1;
                    if (unanswered > 3) isThere = true;
                });
            },

            isUnwatched() {
                const isSteered = this.$root.dataset.steered === '1';
                if (this.isNight() && !(isSteered && isThere && this.$root.dataset.wakesAtNight === '1')) return true;

                return isSteered && !isThere;
            },

            async post(url, body = {}) {
                const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' }, body: JSON.stringify(body) });
                // Signed in anew in the meantime: the page needs its new token, the lock stays.
                if (response.status === 419) window.location.reload();
                if (!response.ok) throw Object.assign(new Error(), { shown: (await response.json().catch(() => ({}))).message });
            },

            async lockNow() {
                try {
                    await this.post(urls.lock);
                    window.E11KioskLocked = this.locked = true;
                    this.nav = false;
                    if (this.mode !== '') this.close();
                    this.$wire.$refresh();
                } catch {
                    this.lockError = texts.lock;
                }
            },

            /** Somebody unlocked it and went away: it locks again by itself. */
            relock() {
                const seconds = Number(this.$root.dataset.relock);
                if (this.locked || seconds === 0 || Date.now() - used < seconds * 1000 || this.mode !== '' || this.$wire.showSettings || this.asking !== '') return;
                if (window.sessionStorage.getItem(RELOCK) !== '1') return;
                used = Date.now();
                this.lockNow();
            },

            hint() {
                this.touched();
                this.hinting = true;
                window.clearTimeout(hinted);
                hinted = window.setTimeout(() => { this.hinting = false; }, 5000);
            },

            ask(what) {
                Object.assign(this, { asking: what, pin: '', lockError: '', typing: !this.$root.querySelector('[data-pad]') });
            },

            cancelAsking() {
                if (!this.checking) Object.assign(this, { asking: '', pin: '', lockError: '' });
            },

            /** Leaving and the settings: with the code, when the household wants that. */
            guarded(what) {
                this.$root.dataset.guard === '1' ? this.ask(what) : this.go(what);
            },

            go(what) {
                if (what === 'exit') {
                    window.sessionStorage.removeItem(RELOCK);
                    window.location.assign(urls.exit);
                }
                if (what === 'settings') this.$wire.set('showSettings', true);
            },

            async byPasskey() {
                await this.open(async () => {
                    const answer = await fetch(urls.options, { headers: { Accept: 'application/json' } });
                    if (!answer.ok) throw new Error();

                    return { credential: JSON.stringify(await startAuthentication({ optionsJSON: await answer.json() })) };
                });
            },

            async open(proof) {
                if (this.checking) return;
                this.checking = true;
                this.lockError = '';
                try {
                    await this.post(urls.unlock, typeof proof === 'function' ? await proof() : proof);
                    const what = this.asking;
                    if (this.locked) window.sessionStorage.setItem(RELOCK, '1');
                    window.E11KioskLocked = this.locked = false;
                    Object.assign(this, { asking: '', pin: '', hinting: false });
                    this.touched();
                    await this.$wire.$refresh();
                    this.go(what);
                } catch (error) {
                    this.pin = '';
                    this.lockError = error?.shown ?? (['NotAllowedError', 'AbortError'].includes(error?.name) ? texts.cancelled : texts.lock);
                } finally {
                    this.checking = false;
                }
            },

            /**
             * Full screen hides the clock and the battery of the tablet. It needs a tap, and iPadOS ends it for the
             * keyboard and for a swipe down; the next tap brings it back.
             */
            fill(event) {
                const root = document.documentElement;
                if (!window.matchMedia('(pointer: coarse)').matches || document.fullscreenElement || document.webkitFullscreenElement) return;
                // The microphone needs the tap for itself, and whoever types or chooses photos is left alone.
                if (this.mode !== '' || this.$wire.showSettings || event.target.closest('a, input, select, textarea, label, [data-speaks]')) return;
                quietly(() => (root.requestFullscreen ?? root.webkitRequestFullscreen)?.call(root, { navigationUI: 'hide' })?.catch?.(() => {}));
            },

            /** A preview: the settings step aside for a moment. */
            peek(show) {
                this.peeking = true;
                skyUntil = Date.now() + 9000;
                show();
                window.setTimeout(() => { this.peeking = false; }, 8000);
            },

            /** The next view by itself, once this one had its time and long lists were seen to the end. */
            turnView() {
                const data = this.$root.dataset;
                const turns = JSON.parse(data.turns || '[]');
                const [from, until] = JSON.parse(data.hours || '[null,null]');
                const hour = new Date().getHours();
                // "22 to 6" goes over midnight.
                const start = from ?? 0;
                const end = until ?? 24;
                const isTime = start === end || (start < end ? hour >= start && hour < end : hour >= start || hour < end);
                const at = turns.findIndex((turn) => turn.key === this.$wire.view);
                const stayed = Date.now() - since;
                if (turns.length === 0 || isTurning || this.mode !== '' || this.$wire.showSettings || document.visibilityState !== 'visible' || Date.now() - used < Number(data.pause) * 1000) return;

                const next = isTime ? turns[(at + 1) % turns.length].key : 'home';
                if (next === this.$wire.view || stayed < (turns[at]?.seconds ?? 30) * 1000) return;
                // The day has the shopping list only in passing, so it keeps to its time; a view of its own is shown to the end.
                if (this.$wire.view !== 'home' && stayed < LONGEST && this.$root.querySelector('[data-rolls]:not([data-seen])')) return;

                isTurning = true;
                const go = () => this.$wire.set('view', next).catch(() => {}).finally(() => { this.arrive(); isTurning = false; });
                if (data.effect === 'none') return go();
                const away = data.effect === 'slide' && !Motion.reduced() ? { opacity: 0, transform: 'translateX(-4%)' } : { opacity: 0 };
                // Without a connection the view stays, and it comes back into sight.
                this.$refs.page.animate([{ opacity: 1, transform: 'none' }, away], { duration: 320, easing: 'ease-in', fill: 'forwards' }).onfinish = go;
            },

            arrive() {
                since = Date.now();
                const page = this.$refs.page;
                page.scrollTop = 0;
                page.removeAttribute('data-seen');
                page.getAnimations().forEach((animation) => animation.cancel());
                if (this.$root.dataset.effect === 'none') return;
                const slides = this.$root.dataset.effect === 'slide' && !Motion.reduced();
                page.animate([{ opacity: 0, transform: slides ? 'translateX(5%)' : 'none' }, { opacity: 1, transform: 'none' }], { duration: 480, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' });
            },

            party(kind) {
                if (kind === 'fireworks') void import('./fireworks').then((module) => module.default({ ambient: true })).catch(() => {});
                if (kind === 'birthday') void import('./birthday').then((module) => module.default()).catch(() => {});
            },

            turnPhoto() {
                const photos = JSON.parse(this.$root.dataset.photos || '[]');
                const isGone = shown.url !== '' && !photos.includes(shown.url);

                if (photos.length === 0) {
                    shown.layer && (shown.layer.style.opacity = '0');
                    shown = { url: '', layer: shown.layer, at: 0 };

                    return;
                }

                if (shown.url !== '' && !isGone && (photos.length === 1 || Date.now() - shown.at < Number(this.$root.dataset.seconds) * 1000)) return;

                const url = photos[(photos.indexOf(shown.url) + 1) % photos.length];
                const before = shown.layer;
                const layer = before === this.$refs.photoA ? this.$refs.photoB : this.$refs.photoA;
                shown = { url, layer, at: Date.now() };
                // Shown once it is loaded, so the wall never goes black in between.
                const picture = new Image();
                picture.onload = () => {
                    layer.style.backgroundImage = `url("${url}")`;
                    layer.style.opacity = '1';
                    if (before) before.style.opacity = '0';
                };
                picture.onerror = () => { shown = { url, layer: before, at: Date.now() }; };
                picture.src = url;
            },

            /** A tap brings the bar; it goes again, and other views return to the day after a while. */
            touched() {
                // Guests who tap a locked screen wake it at night, but they do not stop the change of views.
                if (!this.locked || this.dark) used = Date.now();
                this.dark = false;
                if (this.locked) return;
                window.clearTimeout(hide);
                window.clearTimeout(home);
                // After the tap itself, so the bar never appears right under the finger.
                window.setTimeout(() => { this.nav = this.mode === '' ? true : this.nav; }, 50);
                hide = window.setTimeout(() => this.hideBar(), BAR);
                home = window.setTimeout(() => this.$wire.view !== 'home' && !this.$wire.showSettings && JSON.parse(this.$root.dataset.turns || '[]').length === 0 && this.$wire.set('view', 'home'), HOME);
            },

            isPinned() {
                return this.$root.dataset.pinned === '1';
            },

            hideBar() {
                this.nav = this.isPinned();
            },

            dayFromNow(days) {
                const date = new Date();
                date.setDate(date.getDate() + days);

                return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
            },

            speak(mode) {
                Object.assign(this, { mode, text: '', date: '', heard: null, done: null, error: '', busy: false });
                if (!this.byKeyboard) return this.listen();
                // Within the tap itself, or iOS does not bring the keyboard.
                this.$refs.dialog.style.display = '';
                this.$refs.asking.style.display = '';
                this.$refs.spoken.focus();
            },

            listen() {
                const before = recognition;
                const own = new Recognition();
                recognition = own;
                quietly(() => before?.abort());
                this.byKeyboard = false;
                let hasBegun = false;
                let hearsSound = false;
                own.onstart = () => { hasBegun = true; };
                own.onaudiostart = own.onspeechstart = () => { hasBegun = hearsSound = true; };
                own.lang = 'de-DE';
                own.interimResults = true;
                own.continuous = false;
                this.error = '';
                this.heard = null;
                let isRefused = false;

                own.onresult = (event) => {
                    hasBegun = true;
                    misses = 0;
                    remember(false);
                    this.text = Array.from(event.results).map((result) => result[0].transcript).join('').trim();
                };
                own.onerror = (event) => {
                    isRefused = true;
                    if (event.error === 'aborted' || recognition !== own) return;
                    if (isAppleApp && event.error !== 'no-speech') {
                        remember(true);
                        return this.giveUp(texts.keyboard);
                    }
                    this.error = ['not-allowed', 'service-not-allowed'].includes(event.error) ? texts.blocked : texts.unheard;
                };
                own.onend = () => {
                    if (recognition !== own) return;
                    recognition = null;
                    this.listening = false;
                    if (this.mode === '' || isRefused) return;
                    if (this.text === '') this.error = texts.unheard;
                    // Shopping goes on the list at once and can be undone; an appointment is shown first.
                    else this.mode === 'shopping' ? this.confirm() : this.understand();
                };

                wasHeard = true;
                try {
                    own.start();
                    this.listening = true;
                    // Some browsers go on listening to a silent kitchen for ever.
                    window.setTimeout(() => recognition === own && quietly(() => own.stop()), 20000);
                    // Neither a sound nor an error: it will not come any more.
                    window.setTimeout(() => {
                        if (recognition !== own || (hasBegun && this.text !== '')) return;
                        if (hasBegun && !isAppleApp) return;
                        misses += 1;
                        if (isAppleApp && (!hearsSound || misses > 1)) remember(true);
                        this.giveUp(texts.keyboard);
                    }, SILENT);
                } catch {
                    this.error = texts.blocked;
                }
            },

            stop() {
                const own = recognition;
                quietly(() => own?.stop());
                // Some never say that they have stopped.
                window.setTimeout(() => recognition === own && own && this.giveUp(this.text === '' ? texts.keyboard : ''), 1500);
            },

            /** From here on by keyboard; what was understood so far stays. */
            giveUp(message) {
                const own = recognition;
                recognition = null;
                this.listening = false;
                this.byKeyboard = true;
                this.error = message;
                quietly(() => own?.abort());
                if (this.text !== '') this.understand();
                this.$refs.spoken?.focus();
            },

            async understand() {
                const text = this.text.trim();
                if (this.mode !== 'event' || this.listening || text === '') return;
                try {
                    const heard = await this.$wire.hear(text);
                    if (this.text.trim() === text) this.heard = heard;
                } catch {
                    this.error = texts.failed;
                }
            },

            async confirm() {
                const text = this.text.trim();
                if (this.busy || text === '') return;
                if (this.mode === 'event' && !this.heard) await this.understand();
                if (this.mode === 'event' && !(this.heard?.title && (this.heard.date || this.date))) return;
                const own = recognition;
                recognition = null;
                this.listening = false;
                quietly(() => own?.abort());
                this.busy = true;
                this.error = '';
                try {
                    this.done = this.mode === 'event' ? await this.$wire.addEvent(text, this.date || null) : await this.$wire.addShopping(text);
                    if (!this.done) this.error = texts.unheard;
                    else {
                        window.E11Haptic?.(12);
                        const shownResult = this.done;
                        window.setTimeout(() => this.done === shownResult && this.close(), 8000);
                    }
                } catch {
                    this.error = texts.failed;
                } finally {
                    this.busy = false;
                }
            },

            async takeBack() {
                try {
                    await this.$wire.takeBack(this.done.undo);
                    this.close();
                } catch {
                    this.done = null;
                    this.error = texts.failed;
                }
            },

            close() {
                // First the window, then the microphone: whatever that does, the screen is free again.
                const own = recognition;
                recognition = null;
                Object.assign(this, { mode: '', listening: false, done: null });
                this.$refs.spoken?.blur();
                quietly(() => own?.abort());
                if (wasHeard && isAppleTouch) window.setTimeout(() => window.location.reload(), 250);
            },
        };
    });

    /**
     * Turns push notifications on/off for this browser (profile page). The subscription
     * is registered with the app, which then wakes the device for reminders.
     */
    window.Alpine.data('pushSettings', (publicKey, subscribeUrl) => {
        const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
        const isAppleMobile = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const keyBytes = (base64) => {
            const raw = atob((base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
            return Uint8Array.from(raw, (char) => char.charCodeAt(0));
        };
        const send = (method, body) => fetch(subscribeUrl, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(body),
        });

        return {
            supported,
            needsHomeScreen: isAppleMobile && !standalone,
            permission: supported ? Notification.permission : 'default',
            subscribed: false,
            busy: false,
            failed: false,

            async init() {
                if (!supported) {
                    return;
                }

                const registration = await navigator.serviceWorker.ready;
                const subscription = await registration.pushManager.getSubscription();
                this.subscribed = !!subscription;

                // Keep the server in sync (e.g. after another person used this device).
                if (subscription) {
                    send('POST', subscription.toJSON());
                }
            },

            async enable() {
                this.busy = true;
                this.failed = false;

                try {
                    this.permission = await Notification.requestPermission();

                    if (this.permission !== 'granted') {
                        return;
                    }

                    const registration = await navigator.serviceWorker.ready;
                    const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) });
                    const response = await send('POST', subscription.toJSON());
                    this.subscribed = response.ok;
                    this.failed = !response.ok;
                    this.$wire.$refresh();
                } catch (error) {
                    console.error(error);
                    this.failed = true;
                } finally {
                    this.busy = false;
                }
            },

            async disable() {
                this.busy = true;

                try {
                    const registration = await navigator.serviceWorker.ready;
                    const subscription = await registration.pushManager.getSubscription();

                    if (subscription) {
                        await send('DELETE', { endpoint: subscription.endpoint });
                        await subscription.unsubscribe();
                    }

                    this.subscribed = false;
                    this.$wire.$refresh();
                } finally {
                    this.busy = false;
                }
            },
        };
    });
});

/**
 * Immediate feedback for every Livewire action: the clicked button (or the submit button of a
 * form) is marked busy until the server answered, and a thin bar appears at the top when a
 * request takes longer than a moment.
 */
const LivewireFeedback = {
    busy: new Set(),
    pending: 0,
    barTimer: null,

    bar() {
        let bar = document.getElementById('e11-progress');

        if (!bar) {
            bar = document.createElement('div');
            bar.id = 'e11-progress';
            bar.setAttribute('aria-hidden', 'true');
            document.body.appendChild(bar);
        }

        return bar;
    },

    mark(element) {
        if (!element || element.hasAttribute('data-busy')) {
            return;
        }

        element.setAttribute('data-busy', '');
        element.setAttribute('aria-busy', 'true');
        this.busy.add(element);
        // Never leave a button stuck if no request follows (e.g. client-only actions).
        setTimeout(() => this.pending === 0 && this.release(element), 400);
    },

    release(element) {
        element.removeAttribute('data-busy');
        element.removeAttribute('aria-busy');
        this.busy.delete(element);
    },

    start() {
        this.pending++;
        clearTimeout(this.barTimer);
        this.barTimer = setTimeout(() => this.bar().classList.add('is-active'), 250);
    },

    done() {
        this.pending = Math.max(0, this.pending - 1);

        if (this.pending === 0) {
            clearTimeout(this.barTimer);
            this.bar().classList.remove('is-active');
            [...this.busy].forEach((element) => this.release(element));
        }
    },
};

document.addEventListener('click', (event) => {
    const trigger = event.target.closest?.('[wire\\:click], [wire\\:click\\.prevent], [wire\\:click\\.stop]');

    if (trigger && !trigger.hasAttribute('wire:confirm')) {
        LivewireFeedback.mark(trigger);
    }
}, true);

document.addEventListener('submit', (event) => {
    const form = event.target;

    if (form?.matches?.('[wire\\:submit], [wire\\:submit\\.prevent]')) {
        LivewireFeedback.mark(event.submitter ?? form.querySelector('[type=submit], button:not([type])'));
    }
}, true);

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('request', ({ payload: sent, succeed, fail }) => {
        LivewireFeedback.start();
        succeed(() => LivewireFeedback.done());
        fail((payload) => {
            LivewireFeedback.done();
            handleClosedVault(payload, sent);
            handleExpiredSession(payload);
        });
    });

    // Any component can celebrate a small win with $this->dispatch('celebrate').
    window.Livewire.on('celebrate', () => window.E11Celebrate?.());
});

/*
 * Protected areas (HTTP 423): instead of Livewire's error window the lock covers the page; what was
 * typed stays, and the member taps again after Face ID.
 */
function handleClosedVault(payload, sent) {
    if (payload?.status !== 423 || typeof payload.preventDefault !== 'function') {
        return;
    }

    // The family screen is locked for guests: that has its own way to open.
    if (window.E11KioskLocked) {
        payload.preventDefault();

        return;
    }

    payload.preventDefault();

    if (isByItself(sent)) {
        return;
    }

    if (document.querySelector('[data-vault-sheet]')) {
        window.dispatchEvent(new CustomEvent('vault-needed'));
    } else {
        window.location.href = `${document.querySelector('meta[name="app-base-url"]')?.content ?? ''}/unlock`;
    }
}

/** Whether nobody tapped: a component only refreshed because something in the household changed. */
function isByItself(sent) {
    try {
        const components = (typeof sent === 'string' ? JSON.parse(sent) : sent).components;

        return components.length > 0 && components.every(({ calls, updates }) => calls.length > 0 && Object.keys(updates ?? {}).length === 0
            && calls.every(({ method, params }) => method === '$refresh' || (method === '__dispatch' && String(params?.[0]).startsWith('echo'))));
    } catch {
        return false;
    }
}

/*
 * Gracefully recover from an expired session (HTTP 419) instead of Livewire's default English
 * "This page has expired." confirm dialog. The app is used like a native app on the home screen,
 * so it is often reopened long after the session lifetime; the first action then fails with 419.
 * We reload the current page silently: the server issues a fresh session + CSRF token, and
 * "remember me" re-authenticates the user on the same URL. A short guard prevents a reload loop.
 */
function handleExpiredSession(payload) {
    if (!payload || payload.status !== 419 || typeof payload.preventDefault !== 'function') {
        return;
    }

    payload.preventDefault();

    let last = 0;
    try {
        last = Number(sessionStorage.getItem('e11-session-expired-reload') || 0);
    } catch {
        last = 0;
    }

    if (Date.now() - last < 8000) {
        return;
    }

    try {
        sessionStorage.setItem('e11-session-expired-reload', String(Date.now()));
    } catch {
        // Ignore storage failures (private mode); the reload still proceeds.
    }

    window.location.reload();
}

/*
 * Physical motion (Apple "Designing Fluid Interfaces"): springs described by damping ratio and
 * response, interruptible (they start from the current value and velocity), plus momentum
 * projection and rubber-banding for gestures.
 */
const Motion = {
    reduced: () => window.matchMedia('(prefers-reduced-motion: reduce)').matches,

    /**
     * Animates a number with a spring; returns a handle whose stop() freezes it where it is.
     */
    spring({ from, to, velocity = 0, damping = 1, response = 0.35, onUpdate, onComplete }) {
        const stiffness = (2 * Math.PI / response) ** 2;
        const friction = (4 * Math.PI * damping) / response;
        let value = from;
        let speed = velocity;
        let last = performance.now();
        let frame = null;

        const step = (now) => {
            const elapsed = Math.min(0.064, (now - last) / 1000);
            last = now;
            const substeps = Math.max(1, Math.ceil(elapsed / 0.004));
            const dt = elapsed / substeps;

            for (let i = 0; i < substeps; i++) {
                speed += (-stiffness * (value - to) - friction * speed) * dt;
                value += speed * dt;
            }

            if (Math.abs(value - to) < 0.5 && Math.abs(speed) < 10) {
                onUpdate(to, 0);
                onComplete?.();

                return;
            }

            onUpdate(value, speed);
            frame = requestAnimationFrame(step);
        };

        frame = requestAnimationFrame(step);

        return {
            stop: () => cancelAnimationFrame(frame),
            get value() { return value; },
            get velocity() { return speed; },
        };
    },

    /** Where a flick would come to rest (Apple's projection, like scroll deceleration). */
    project(velocity, decelerationRate = 0.998) {
        return ((velocity / 1000) * decelerationRate) / (1 - decelerationRate);
    },

    /** Progressive resistance past a boundary. */
    rubberband(overshoot, dimension, constant = 0.55) {
        return (overshoot * dimension * constant) / (dimension + constant * Math.abs(overshoot));
    },

    /** Velocity in px/s from the pointer samples of the last 100 ms. */
    velocity(samples) {
        const now = performance.now();
        const recent = samples.filter((sample) => now - sample.t < 100);

        if (recent.length < 2) {
            return 0;
        }

        const first = recent[0];
        const last = recent[recent.length - 1];

        return ((last.v - first.v) / Math.max(1, last.t - first.t)) * 1000;
    },
};

window.E11Motion = Motion;

document.addEventListener('alpine:init', () => {
    /**
     * The date of a collection column (components/date-value): "2026-12-28", with a time
     * "2026-12-28T14:30". Years and months keep the first day; what is not touched stays as it is.
     */
    window.Alpine.data('e11DateValue', (value, timed, ranged = false) => ({
        value,
        get from() { return (this.value || '').split('/')[0]; },
        get to() { return (this.value || '').split('/')[1] || ''; },
        get day() { return this.from.slice(0, 10); },
        get clock() { return this.from.split('T')[1] || ''; },
        get endDay() { return this.to.slice(0, 10); },
        get endClock() { return this.to.split('T')[1] || ''; },
        get year() { return this.from.slice(0, 4); },
        get month() { return this.from.slice(5, 7); },
        put(from, to = this.to) {
            this.value = from && ranged ? `${from}/${to}` : from;
            this.$dispatch('date-value', this.value);
        },
        today() {
            const now = new Date();
            return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
        },
        setDay(day) { this.put(day && timed ? `${day}T${this.clock}` : day); },
        setClock(clock) { this.put(`${this.day || this.today()}T${clock}`); },
        setEndDay(day) { this.put(this.from || day, day && timed && this.endClock ? `${day}T${this.endClock}` : day); },
        setEndClock(clock) {
            const day = this.endDay || this.day || this.today();
            this.put(this.from || day, clock ? `${day}T${clock}` : this.endDay);
        },
        setYear(year) {
            if (year === '') {
                this.put('');
            } else if (/^[1-9]\d{3}$/.test(year)) {
                this.put(`${year}-${this.month || '01'}-01`);
            }
        },
        setMonth(month) { this.put(month ? `${this.year || new Date().getFullYear()}-${month}-01` : ''); },
    }));

    /** Pulls the edge of a table column to make it wider or narrower. */
    window.Alpine.data('e11ColumnWidth', (save) => ({
        start(event) {
            const head = this.$el.closest('th');
            const from = event.clientX;
            const width = head.offsetWidth;
            let next = width;
            const move = (moved) => {
                next = Math.max(80, Math.min(800, Math.round(width + moved.clientX - from)));
                Object.assign(head.style, { width: `${next}px`, minWidth: `${next}px`, maxWidth: `${next}px` });
            };
            const stop = () => {
                window.removeEventListener('pointermove', move);
                window.removeEventListener('pointerup', stop);
                window.removeEventListener('pointercancel', stop);
                if (next !== width) {
                    save(next);
                }
            };
            window.addEventListener('pointermove', move);
            window.addEventListener('pointerup', stop);
            window.addEventListener('pointercancel', stop);
        },
    }));

    /**
     * Sheet (components/sheet): springs in from the bottom on phones, scales in on larger
     * screens, closes at once on tap (the server follows), and can be dragged down by its
     * grabber or header; a flick is projected to decide between closing and snapping back.
     */
    window.Alpine.data('e11TypedDate', (model, yearModel, future = false) => ({
        text: '',
        wrong: false,
        init() {
            const [year, month, day] = String(this.$wire.$get(model) || '').slice(0, 10).split('-');
            const yearless = yearModel && this.$wire.$get(yearModel) === false;
            this.text = day ? `${day}.${month}.${yearless ? '' : year}` : '';
        },
        typed() {
            this.wrong = false;
            this.text = dateText(this.text);
        },
        commit() {
            const found = typedDate(this.text, Boolean(yearModel), future);
            this.wrong = this.text.trim() !== '' && !found;
            if (found) this.text = dateText(found.iso.split('-').reverse().join('')).slice(0, found.year ? 10 : 6);
            // Something unreadable must not be saved as if the field were empty.
            this.$wire.$set(model, this.wrong ? 'invalid' : (found?.iso ?? ''), false);
            if (yearModel && found) this.$wire.$set(yearModel, found.year, false);
        },
    }));

    window.Alpine.data('e11Sheet', (closeMethod) => ({
        offset: 0,
        height: 0,
        animation: null,
        closing: false,
        drag: null,

        isPhone() {
            return window.matchMedia('(max-width: 639px)').matches;
        },

        init() {
            // Start position before the first paint, so the sheet never flashes in its final place.
            if (Motion.reduced()) {
                this.$refs.panel.style.opacity = '0';
                this.$refs.backdrop.style.opacity = '0';
            } else if (this.isPhone()) {
                this.render(window.innerHeight);
            } else {
                this.render(0, 'scale');
            }

            this.$nextTick(() => {
                this.height = this.$refs.panel.offsetHeight || window.innerHeight;

                if (Motion.reduced()) {
                    this.fade(0, 1);
                } else if (this.isPhone()) {
                    this.animateTo(0, 0, { from: this.height, damping: 1, response: 0.35 });
                } else {
                    this.animateTo(1, 0, { from: 0, damping: 1, response: 0.3, property: 'scale' });
                }
            });
        },

        render(value, property = 'offset') {
            const panel = this.$refs.panel;
            const backdrop = this.$refs.backdrop;

            if (property === 'scale') {
                panel.style.transform = `scale(${0.96 + 0.04 * value})`;
                panel.style.opacity = String(Math.max(0, Math.min(1, value)));
                backdrop.style.opacity = String(Math.max(0, Math.min(1, value)));

                return;
            }

            this.offset = value;
            panel.style.transform = `translate3d(0, ${value}px, 0)`;
            backdrop.style.opacity = String(Math.max(0, Math.min(1, 1 - value / Math.max(1, this.height))));
        },

        clear() {
            this.$refs.panel.style.transform = '';
            this.$refs.panel.style.opacity = '';
            this.$refs.backdrop.style.opacity = '';
        },

        animateTo(to, velocity, { from = null, damping = 1, response = 0.35, property = 'offset', onComplete = null } = {}) {
            const start = from ?? (this.animation ? this.animation.value : this.offset);
            this.animation?.stop();
            this.animation = Motion.spring({
                from: start,
                to,
                velocity,
                damping,
                response,
                onUpdate: (value) => this.render(value, property),
                onComplete: () => {
                    this.animation = null;
                    if (onComplete) {
                        onComplete();
                    } else if ((property === 'offset' && to === 0) || (property === 'scale' && to === 1)) {
                        this.clear();
                    }
                },
            });
        },

        fade(from, to, onComplete = null) {
            const panel = this.$refs.panel;
            const backdrop = this.$refs.backdrop;
            [panel, backdrop].forEach((element) => {
                element.style.transition = 'none';
                element.style.opacity = String(from);
            });
            requestAnimationFrame(() => {
                [panel, backdrop].forEach((element) => {
                    element.style.transition = 'opacity 180ms ease';
                    element.style.opacity = String(to);
                });
                setTimeout(() => onComplete?.(), 180);
            });
        },

        close(velocity = 0) {
            if (this.closing) {
                return;
            }

            this.closing = true;
            this.$root.style.pointerEvents = 'none';
            const done = () => this.$wire[closeMethod]();

            if (Motion.reduced()) {
                this.fade(1, 0, done);
            } else if (this.isPhone()) {
                this.animateTo(this.height + 40, velocity, { damping: 1, response: 0.3, onComplete: done });
            } else {
                this.animateTo(0, 0, { from: 1, damping: 1, response: 0.2, property: 'scale', onComplete: done });
            }
        },

        dragStart(event) {
            if (!this.isPhone() || this.closing || event.button > 0 || event.target.closest('button, a, input, select, textarea, [contenteditable]')) {
                return;
            }

            this.animation?.stop();
            this.animation = null;
            this.drag = { startY: event.clientY - this.offset, samples: [{ t: performance.now(), v: this.offset }] };
            event.currentTarget.setPointerCapture(event.pointerId);
        },

        dragMove(event) {
            if (!this.drag) {
                return;
            }

            const raw = event.clientY - this.drag.startY;
            // Down follows the finger 1:1; up resists like a real sheet at its top.
            const value = raw < 0 ? -Motion.rubberband(-raw, this.height) : raw;
            this.drag.samples.push({ t: performance.now(), v: raw });
            this.drag.samples = this.drag.samples.slice(-8);
            this.render(value);
        },

        dragEnd() {
            if (!this.drag) {
                return;
            }

            const velocity = Motion.velocity(this.drag.samples);
            this.drag = null;
            const projected = this.offset + Motion.project(velocity);

            if (projected > this.height * 0.4 || velocity > 900) {
                this.close(velocity);
            } else {
                // Back to the top; a little bounce only because a gesture carried momentum.
                this.animateTo(0, velocity, { damping: 0.8, response: 0.3 });
            }
        },
    }));

    /**
     * Mobile sidebar: follows the finger when swiped to the left and decides by projected
     * momentum whether to close or to spring back.
     */
    // A living part of a page inside a frame of the editor: tells the editor how high it is, and
    // hands over what belongs to the whole window (links, messages, the chosen view).
    window.Alpine.data('e11Frame', () => ({
        init() {
            const tell = (message) => window.parent.postMessage({ e11: 'embed', ...message }, window.location.origin);
            const measure = () => {
                // An open window needs room, whatever the list itself needs.
                const isOpen = [...document.querySelectorAll('[role=dialog]')].some((dialog) => dialog.offsetParent !== null || dialog.getClientRects().length > 0);
                tell({ height: Math.max(this.$refs.content.scrollHeight, isOpen ? 620 : 0) });
            };
            new ResizeObserver(measure).observe(this.$refs.content);
            new MutationObserver(measure).observe(document.body, { childList: true, subtree: true });
            window.addEventListener('toast', (event) => tell({ toast: JSON.parse(JSON.stringify(event.detail ?? {})) }));
            window.addEventListener('embed-view-chosen', (event) => tell({ view: event.detail.view ?? '', mode: event.detail.mode ?? '' }));
            // wire:navigate would change the frame only.
            document.addEventListener('click', (event) => {
                const link = event.target.closest('a[href]');

                if (link && link.target !== '_blank' && ! event.ctrlKey && ! event.metaKey && /^https?:/.test(link.href)) {
                    event.preventDefault();
                    event.stopPropagation();
                    tell({ open: link.href });
                }
            }, true);
            measure();
        },
    }));

    // Something folded open or closed stays that way in this browser; "force" opens it for now.
    window.Alpine.data('e11Remember', (key, standard = false, force = false) => ({
        open: standard,
        init() {
            let kept = null;
            try { kept = localStorage.getItem(key); } catch (e) { /* not available */ }
            this.open = force || (kept === null ? standard : kept === '1');
        },
        toggle() {
            this.open = ! this.open;
            try { localStorage.setItem(key, this.open ? '1' : '0'); } catch (e) { /* not available */ }
        },
    }));

    window.Alpine.data('e11Drawer', (inLibrary = false) => ({
        // The menu of the areas or the tree of pages and tables; on a page it starts with the tree.
        part: 'areas',
        init() {
            let kept = null;
            try { kept = localStorage.getItem('menu-part'); } catch (e) { /* not available */ }
            this.part = inLibrary || kept === 'library' ? 'library' : 'areas';
        },
        show(part) {
            this.part = part;
            try { localStorage.setItem('menu-part', part); } catch (e) { /* not available */ }
        },
        drawerDrag: null,

        backdrop() {
            return document.getElementById('e11-drawer-backdrop') ?? document.createElement('div');
        },

        drawerStart(event) {
            if (window.matchMedia('(min-width: 1024px)').matches || !this.sidebarOpen || event.button > 0) {
                return;
            }

            this.drawerDrag = { x: event.clientX, y: event.clientY, active: false, samples: [], width: this.$el.offsetWidth };
        },

        drawerMove(event) {
            const drag = this.drawerDrag;

            if (!drag) {
                return;
            }

            const dx = event.clientX - drag.x;
            const dy = event.clientY - drag.y;

            if (!drag.active) {
                // Commit to a horizontal swipe only after ~10px, so scrolling and taps still work.
                if (Math.abs(dx) < 10 || Math.abs(dx) < Math.abs(dy)) {
                    if (Math.abs(dy) > 10) {
                        this.drawerDrag = null;
                    }

                    return;
                }

                drag.active = true;
                this.$el.setPointerCapture(event.pointerId);
                this.$el.style.transition = 'none';
            }

            const offset = dx > 0 ? Motion.rubberband(dx, drag.width) : dx;
            drag.offset = offset;
            drag.samples.push({ t: performance.now(), v: dx });
            drag.samples = drag.samples.slice(-8);
            this.$el.style.transform = `translate3d(${offset}px, 0, 0)`;
            this.backdrop().style.opacity = String(Math.max(0, 1 + Math.min(0, offset) / drag.width));
        },

        drawerEnd() {
            const drag = this.drawerDrag;
            this.drawerDrag = null;

            if (!drag?.active) {
                return;
            }

            const velocity = Motion.velocity(drag.samples);
            const shouldClose = (drag.offset ?? 0) + Motion.project(velocity) < -drag.width / 2;
            const drawer = this.$el;
            const backdrop = this.backdrop();

            Motion.spring({
                from: drag.offset ?? 0,
                to: shouldClose ? -drag.width : 0,
                velocity,
                damping: 1,
                response: 0.3,
                onUpdate: (value) => {
                    drawer.style.transform = `translate3d(${value}px, 0, 0)`;
                    backdrop.style.opacity = String(Math.max(0, 1 + Math.min(0, value) / drag.width));
                },
                onComplete: () => {
                    if (shouldClose) {
                        this.sidebarOpen = false;
                    }

                    requestAnimationFrame(() => {
                        drawer.style.transform = '';
                        drawer.style.transition = '';
                        backdrop.style.opacity = '';
                    });
                },
            });
        },
    }));
});

/** A short tap of the vibration motor where the device supports it (Android; ignored elsewhere). */
/**
 * x-sort:config for rows that also swipe or open on tap: the mouse drags at once, a finger holds
 * the row for a moment until it lifts, so scrolling, tapping and swiping keep working.
 */
window.E11LongPressSort = {
    animation: 150,
    delay: 300,
    delayOnTouchOnly: true,
    touchStartThreshold: 6,
    chosenClass: 'e11-lifted',
    scroll: true,
    scrollSensitivity: 90,
    scrollSpeed: 14,
    bubbleScroll: true,
    onChoose(event) {
        if (window.matchMedia('(hover: hover)').matches) {
            return;
        }

        window.E11Haptic?.(15);
        event.item.dispatchEvent(new CustomEvent('row-picked-up'));
    },
};

/** The tree of pages in the side menu: a finger holds the row itself, the mouse pulls at its handle. */
window.E11TreeSort = {
    ...window.E11LongPressSort,
    ...(window.matchMedia('(hover: hover)').matches ? {} : { handle: null }),
    onChoose(event) {
        window.E11LongPressSort.onChoose(event);
        // The drawer around it would take the same finger for a swipe that closes it.
        document.getElementById('e11-sidebar')?.dispatchEvent(new CustomEvent('row-picked-up'));
    },
};

// Holding a row there is for moving it, not for the browser's menu of a link.
document.addEventListener('contextmenu', (event) => {
    if (event.target.closest?.('.e11-tree') && !window.matchMedia('(hover: hover)').matches) {
        event.preventDefault();
    }
});

// The node that is being moved stays in view, after the pages above it have opened.
window.addEventListener('tree-show', (event) => {
    setTimeout(() => document.querySelector(`[data-tree="${CSS.escape(event.detail.key)}"]`)?.firstElementChild?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 80);
});

window.E11Haptic = (duration = 8) => {
    try {
        navigator.vibrate?.(duration);
    } catch {
        // Not allowed here – feedback stays visual.
    }
};

/**
 * A brief, cheerful confetti burst for small wins (completing a task, capturing something). Gives a
 * haptic tap too. Honours prefers-reduced-motion: then only the haptic fires, no animation. No
 * dependency – a tiny canvas that removes itself after ~1 second.
 */
window.E11Celebrate = (options = {}) => {
    try {
        window.E11Haptic?.(12);
    } catch {
        // haptic is best-effort
    }

    if (typeof document === 'undefined' || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-hidden', 'true');
    Object.assign(canvas.style, { position: 'fixed', inset: '0', width: '100%', height: '100%', pointerEvents: 'none', zIndex: '60' });
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const width = window.innerWidth;
    const height = window.innerHeight;
    canvas.width = width * dpr;
    canvas.height = height * dpr;
    document.body.appendChild(canvas);
    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);

    const colors = ['#6366f1', '#10b981', '#f59e0b', '#ec4899', '#38bdf8'];
    const originX = (options.x ?? 0.5) * width;
    const originY = (options.y ?? 0.42) * height;
    const particles = Array.from({ length: 70 }, () => {
        const angle = Math.random() * Math.PI * 2;
        const speed = 4 + Math.random() * 6;
        return {
            x: originX,
            y: originY,
            vx: Math.cos(angle) * speed,
            vy: Math.sin(angle) * speed - 4,
            size: 5 + Math.random() * 5,
            color: colors[Math.floor(Math.random() * colors.length)],
            rot: Math.random() * Math.PI,
            vr: (Math.random() - 0.5) * 0.3,
            life: 1,
        };
    });

    const start = performance.now();
    const duration = 1100;
    const tick = (now) => {
        const elapsed = now - start;
        ctx.clearRect(0, 0, width, height);
        particles.forEach((p) => {
            p.vy += 0.25;
            p.x += p.vx;
            p.y += p.vy;
            p.rot += p.vr;
            p.life = Math.max(0, 1 - elapsed / duration);
            ctx.save();
            ctx.globalAlpha = p.life;
            ctx.translate(p.x, p.y);
            ctx.rotate(p.rot);
            ctx.fillStyle = p.color;
            ctx.fillRect(-p.size / 2, -p.size / 2, p.size, p.size * 0.6);
            ctx.restore();
        });
        if (elapsed < duration) {
            requestAnimationFrame(tick);
        } else {
            canvas.remove();
        }
    };
    requestAnimationFrame(tick);
};

/**
 * Makes a photo smaller before it is uploaded (longest side max. 2400 px, JPEG): phone photos
 * of several MB upload quickly and stay below the server limit. Other files stay as they are.
 */
window.e11ShrinkImage = async (file, maxSize = 2400) => {
    if (!file?.type?.startsWith('image/') || ['image/gif', 'image/svg+xml'].includes(file.type)) {
        return file;
    }

    try {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, maxSize / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close?.();
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));

        return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
};

document.addEventListener('alpine:init', () => {
    /**
     * One outside source of the search (paperless, drives, mails …). Only the latest request counts:
     * typing something else drops the running one, so hits of an earlier word never show up.
     */
    window.Alpine.data('e11SourceSearch', (url) => ({
        wanted: '',
        state: 'idle',
        html: '',
        count: 0,
        more: false,
        timer: null,
        request: null,

        look(params, wait = 450) {
            const wanted = new URLSearchParams(params).toString();

            if (wanted === this.wanted) {
                return;
            }

            this.stop();
            this.wanted = wanted;
            this.html = '';
            this.count = 0;
            this.more = false;

            if ((params.q ?? '').length < 2) {
                return;
            }

            this.state = 'loading';
            this.timer = setTimeout(() => this.load(), wait);
        },

        async load() {
            const request = new AbortController();
            this.request = request;

            try {
                const response = await fetch(`${url}?${this.wanted}`, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: request.signal });

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                const html = await response.text();

                if (this.request !== request) {
                    return;
                }

                const root = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-count]');
                this.count = Number(root?.dataset.count ?? 0);
                this.more = root?.hasAttribute('data-more') ?? false;
                this.html = html;
                this.state = 'done';
            } catch {
                // Dropped on purpose: the next request is already on its way.
                if (this.request === request) {
                    this.state = 'failed';
                }
            }
        },

        /** Forgets the running search, e.g. when the palette closes. */
        stop() {
            clearTimeout(this.timer);
            this.request?.abort();
            this.request = null;
            this.wanted = '';
            this.state = 'idle';
        },

        destroy() {
            this.stop();
        },
    }));

    /**
     * Swipe actions on list rows (touch): the row follows the finger 1:1; on release the
     * projected momentum decides between running the action (the row flies out) and springing
     * back. Crossing the threshold gives a short haptic tick.
     *
     * x-data="e11Swipe({ onRight: () => …, onLeft: () => …, leaveOnRight: true })", the moving
     * part has x-ref="content"; the template can show the actions behind it with `dx`.
     */
    window.Alpine.data('e11Swipe', ({ onRight = null, onLeft = null, leaveOnRight = false, leaveOnLeft = false, enterFromOpposite = false } = {}) => {
        // The position changes every frame: kept outside Alpine's reactivity, only its direction
        // (for the colored actions behind the row) is reactive and changes rarely.
        let offset = 0;
        let rowWidth = 320;

        return {
        dx: 0,
        swiping: false,
        leaving: false,
        gesture: null,
        animation: null,

        width() {
            return rowWidth;
        },

        render(value) {
            offset = value;
            const direction = Math.sign(Math.round(value));

            if (direction !== this.dx) {
                this.dx = direction;
            }

            this.$refs.content.style.transform = value === 0 ? '' : `translate3d(${value}px, 0, 0)`;
        },

        // A long press picked the row up for moving: from here on the finger drags, it does not swipe.
        pickedUp() {
            this.gesture = null;
            this.swiping = false;
            this.render(0);
        },

        start(event) {
            if (event.pointerType === 'mouse' || event.target.closest('.drag-handle, .task-handle, input, textarea, select, [x-sort\\:item]:not([x-data])')) {
                return;
            }

            this.animation?.stop();
            rowWidth = this.$el.offsetWidth || 320;
            this.gesture = { x: event.clientX - offset, y: event.clientY, active: false, samples: [], armed: false, id: event.pointerId, el: event.currentTarget };
        },

        move(event) {
            const gesture = this.gesture;

            if (!gesture) {
                return;
            }

            const dx = event.clientX - gesture.x;
            const dy = event.clientY - gesture.y;

            if (!gesture.active) {
                if (Math.abs(dx) < 10 || Math.abs(dx) < Math.abs(dy)) {
                    if (Math.abs(dy) > 10) {
                        this.gesture = null;
                    }

                    return;
                }

                gesture.active = true;
                this.swiping = true;
                // Capture on the element that listens, so the finger may leave the row.
                try { gesture.el.setPointerCapture(gesture.id); } catch { /* synthetic or already released pointer */ }
            }

            // Directions without an action resist instead of moving freely.
            const allowed = (dx > 0 && onRight) || (dx < 0 && onLeft);
            const value = allowed ? dx : E11Motion.rubberband(dx, this.width(), 0.15);
            gesture.samples.push({ t: performance.now(), v: dx });
            gesture.samples = gesture.samples.slice(-8);
            this.render(value);

            const armed = allowed && Math.abs(value) > this.width() * 0.35;

            if (armed !== gesture.armed) {
                gesture.armed = armed;
                armed && E11Haptic();
            }
        },

        end() {
            const gesture = this.gesture;
            this.gesture = null;

            if (!gesture?.active) {
                return;
            }

            this.swiping = false;

            // The tap that ends a swipe must not also open the row.
            const swallow = (event) => { event.stopPropagation(); event.preventDefault(); };
            gesture.el.addEventListener('click', swallow, { capture: true, once: true });
            setTimeout(() => gesture.el.removeEventListener('click', swallow, { capture: true }), 400);

            const velocity = E11Motion.velocity(gesture.samples);
            const projected = offset + E11Motion.project(velocity, 0.99);
            const limit = this.width() * 0.35;

            if (projected > limit && offset > 0 && onRight) {
                this.commit(1, velocity, onRight, leaveOnRight);
            } else if (projected < -limit && offset < 0 && onLeft) {
                this.commit(-1, velocity, onLeft, leaveOnLeft);
            } else {
                this.springTo(0, velocity, Math.abs(velocity) > 300 ? 0.8 : 1);
            }
        },

        springTo(target, velocity = 0, damping = 1, onComplete = null) {
            this.animation?.stop();
            this.animation = E11Motion.spring({ from: offset, to: target, velocity, damping, response: 0.3, onUpdate: (value) => this.render(value), onComplete });
        },

        commit(direction, velocity, action, leave) {
            E11Haptic(12);

            if (leave) {
                this.leaving = true;
            }

            // Fly out along the swipe, then act; rows that stay (e.g. moved to another group) come back.
            this.springTo(direction * this.width() * 1.05, velocity, 1, () => {
                Promise.resolve(action()).finally(() => {
                    if (this.$el.isConnected && !leave) {
                        // Paging (e.g. the next month) slides in from the other side.
                        if (enterFromOpposite) {
                            this.render(-direction * this.width() * 0.35);
                        }

                        this.springTo(0);
                    }
                });
            });
        },

        /** Completing by tapping the round checkbox: the row slides out, then the server is told. */
        complete() {
            if (!onRight) {
                return;
            }

            E11Haptic(12);

            if (!leaveOnRight) {
                onRight();

                return;
            }

            this.leaving = true;
            rowWidth = this.$el.offsetWidth || 320;
            this.springTo(this.width() * 1.05, 0, 1, () => onRight());
        },
        };
    });
});

document.addEventListener('alpine:init', () => {
    /**
     * Phone chrome: the page header is the large title; once it has scrolled under the top bar,
     * the bar shows the title small and gets its edge line (a scroll edge instead of a fixed divider).
     */
    window.Alpine.store('chrome', {
        compact: false,
        title: '',
        observer: null,

        watch(header) {
            this.observer?.disconnect();
            this.compact = false;
            this.title = (header.querySelector('h1, h2')?.textContent ?? '').replace(/\s+/g, ' ').trim();
            this.observer = new IntersectionObserver(([entry]) => {
                this.compact = !entry.isIntersecting;
            }, { rootMargin: '-56px 0px 0px 0px', threshold: 0 });
            this.observer.observe(header);
        },
    });
});

// Soft cross-fade after wire:navigate page changes (skipped with reduced motion).
document.addEventListener('livewire:navigated', () => {
    const main = document.getElementById('main-content');

    if (!main || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    main.animate([{ opacity: 0.35, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 220, easing: 'cubic-bezier(0.32, 0.72, 0, 1)' });
});

// Tab rows that scroll sideways fade out at the edge that has more to show (see app.css).
const markScrollableTabs = () => {
    document.querySelectorAll('[role="tablist"]:not(.flex-wrap), nav.overflow-x-auto').forEach((row) => {
        const update = () => {
            const more = row.scrollWidth - row.clientWidth - row.scrollLeft > 4;
            row.classList.toggle('e11-fade-end', more);
            row.classList.toggle('e11-fade-start', row.scrollLeft > 4);
        };

        if (!row.dataset.fadeBound) {
            row.dataset.fadeBound = '1';
            row.addEventListener('scroll', update, { passive: true });
        }

        update();
    });
};

document.addEventListener('livewire:navigated', markScrollableTabs);
window.addEventListener('resize', markScrollableTabs, { passive: true });

// Back links keep the place in a list: a link to the page just left goes back in the history, so
// the list comes back as it was (scroll position, loaded entries) instead of starting at the top.
// Only for links somebody pressed: after saving or deleting the list has changed and is loaded anew.
(() => {
    let stack = [location.href];
    let popped = false;
    let linkPressed = false;

    ['pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, (event) => {
        linkPressed = Boolean(event.target.closest?.('a[href]'));
    }, { capture: true, passive: true }));

    window.addEventListener('popstate', () => { popped = true; });
    document.addEventListener('livewire:navigated', () => {
        if (location.href === stack[stack.length - 1]) {
            popped = false;

            return;
        }

        if (popped) {
            stack = stack[stack.length - 2] === location.href ? stack.slice(0, -1) : [location.href];
        } else {
            stack.push(location.href);
        }

        popped = false;
    });
    document.addEventListener('livewire:navigate', (event) => {
        const target = event.detail?.url;
        const previous = stack.length > 1 ? new URL(stack[stack.length - 2]) : null;
        // A plain list link ("← All recipes") also returns to the list as it was filtered.
        const isPrevious = previous && target && (target.href === previous.href || (target.search === '' && target.origin + target.pathname === previous.origin + previous.pathname));

        if (linkPressed && !event.detail?.history && isPrevious) {
            event.preventDefault();
            history.back();
        }
    });
})();

// A page without a header must not keep the previous page's small title.
document.addEventListener('livewire:navigating', () => {
    const chrome = window.Alpine?.store('chrome');

    if (chrome) {
        chrome.observer?.disconnect();
        chrome.compact = false;
        chrome.title = '';
    }
});

// Signs the browser out after the idle time set on the #idle-logout form; activity in any tab
// counts (shared through localStorage). Lives here instead of an inline script so it also
// starts after signing in with wire:navigate under the Content-Security-Policy.
(() => {
    const key = 'e11-last-activity';
    let written = 0;
    let started = false;
    const form = () => document.getElementById('idle-logout');
    const touch = () => {
        const now = Date.now();
        if (now - written < 5000) return;
        written = now;
        try { localStorage.setItem(key, String(now)); } catch (e) {}
    };
    const last = () => { try { return Number(localStorage.getItem(key)) || written; } catch (e) { return written; } };
    const check = () => {
        const limit = Number(form()?.dataset.idleMinutes || 0) * 60000;
        if (limit > 0 && Date.now() - last() > limit) form().submit();
    };
    const start = () => {
        if (started || !form()) return;
        started = true;
        written = 0;
        touch();
        ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach((name) => window.addEventListener(name, touch, { passive: true }));
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') check(); });
        setInterval(check, 30000);
    };
    document.addEventListener('DOMContentLoaded', start);
    document.addEventListener('livewire:navigated', start);
})();

/**
 * Passkeys: registration in the profile (options and storage through the Livewire component)
 * and sign-in on the login / second-step page (options and check through JSON endpoints).
 * Texts come from data attributes of the element.
 */
document.addEventListener('alpine:init', () => {
    const passkeyError = (error, texts) => (error?.name === 'NotAllowedError' || error?.name === 'AbortError' ? texts.cancelled : texts.failed);

    window.Alpine.data('passkeyRegister', () => ({
        supported: browserSupportsWebAuthn(),
        busy: false,
        error: '',

        async register() {
            this.error = '';
            this.busy = true;

            try {
                const options = await this.$wire.prepare();

                if (!options) {
                    return;
                }

                const credential = await startRegistration({ optionsJSON: JSON.parse(options) });
                await this.$wire.store(JSON.stringify(credential));
            } catch (error) {
                this.error = passkeyError(error, this.$root.dataset);
            } finally {
                this.busy = false;
            }
        },
    }));

    /* A security key (YubiKey) confirms a protected action of an administrator (admin/seal). */
    window.Alpine.data('securityKey', () => ({
        busy: false,
        error: '',

        async check() {
            this.error = '';
            this.busy = true;

            try {
                const options = await this.$wire.keyOptions();

                if (options) {
                    const credential = await startAuthentication({ optionsJSON: JSON.parse(options) });
                    await this.$wire.checkKey(JSON.stringify(credential));
                }
            } catch (error) {
                this.error = passkeyError(error, this.$root.dataset);
            } finally {
                this.busy = false;
            }
        },
    }));

    window.Alpine.data('passkeyLogin', () => ({
        supported: browserSupportsWebAuthn(),
        busy: false,
        error: '',

        async signIn() {
            const texts = this.$root.dataset;
            this.error = '';
            this.busy = true;

            try {
                const optionsResponse = await fetch(texts.optionsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const credential = await startAuthentication({ optionsJSON: await optionsResponse.json() });
                const response = await fetch(texts.loginUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    body: JSON.stringify({ credential: JSON.stringify(credential), remember: !!document.getElementById('remember')?.checked }),
                });
                const data = await response.json().catch(() => ({}));

                if (!response.ok) {
                    this.error = data.message || texts.failed;

                    return;
                }

                window.location.href = data.redirect;
            } catch (error) {
                this.error = passkeyError(error, texts);
            } finally {
                this.busy = false;
            }
        },
    }));
});

document.addEventListener('alpine:init', () => {
    /* Face ID or password, then the approval of a new device (component x-vault-lock). */
    window.Alpine.data('vaultLock', (config) => ({
        ...config,
        mailed: false,
        /** In a sheet only while it is open (vaultSheet). */
        visible: config.next !== null,
        method: unlockMethod(window.navigator, window.screen),
        supported: browserSupportsWebAuthn(),
        typing: false,
        busy: false,
        error: '',
        name: '',
        timer: null,

        init() {
            this.watch();

            // In a sheet the page does it (vaultSheet).
            if (this.next && this.provable) {
                this.run(() => this.prove());
            }
        },

        destroy() {
            clearInterval(this.timer);
        },

        /** Challenge and signature of this browser, or nothing when it has no key. */
        async signature() {
            const { challenge } = await this.send(this.urls.challenge);
            const signature = await signWithDeviceKey(this.slot, challenge);

            return signature ? { challenge, signature } : {};
        },

        /** Shows the server that this is the approved browser. Without its key it counts as a new one. */
        async prove() {
            this.provable = false;
            const proof = await this.signature();

            if (proof.signature) {
                await this.take(await this.send(this.urls.prove, proof));
            }
        },

        /** A key for the approval; it replaces the old one only when the server took it. */
        async withNewKey(work) {
            const key = await createDeviceKey(this.slot).catch(() => {
                throw new Error(this.texts.noKey);
            });
            const state = await work(key.publicKey);
            await key.keep();

            return state;
        },

        async send(url, body = null) {
            const response = await fetch(url, {
                method: body ? 'POST' : 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' } : {}) },
                body: body ? JSON.stringify(body) : undefined,
            });

            // The session ended meanwhile: a fresh page asks to sign in again.
            if (response.status === 401 || response.status === 419) {
                window.location.reload();
            }

            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(data.message || this.texts.failed);
            }

            return data;
        },

        async run(work) {
            this.error = '';
            this.busy = true;

            try {
                await work();
            } catch (error) {
                this.error = ['NotAllowedError', 'AbortError'].includes(error?.name) ? this.texts.cancelled : (error?.message || this.texts.failed);
            } finally {
                this.busy = false;
            }
        },

        async take(state) {
            const waited = this.code;
            this.confirmed = state.confirmed;
            this.trusted = state.trusted;
            this.code = state.code;
            this.hasPasskey = state.hasPasskey;
            this.renewable = state.renewable;
            // Just allowed on the other device (or the session is new): now show the key.
            this.provable = state.provable && (this.provable || Boolean(waited));

            if (this.provable) {
                return this.prove();
            }

            if (state.trusted && this.deviceOnly && this.next) {
                window.location.href = this.next;

                return;
            }

            if (state.confirmed && state.trusted) {
                clearInterval(this.timer);

                if (this.next) {
                    window.location.href = this.next;
                } else {
                    window.dispatchEvent(new CustomEvent('vault-opened', { detail: state }));
                }

                return;
            }

            this.watch();
        },

        /** Waiting for the other device: look every three seconds while this page is in front. */
        watch() {
            clearInterval(this.timer);

            if (this.confirmed && !this.trusted && this.code) {
                this.timer = setInterval(async () => {
                    if (document.visibilityState === 'visible') {
                        await this.send(this.urls.state).then((state) => this.take(state)).catch(() => {});
                    }
                }, 3000);
            }
        },

        passkey() {
            return this.run(async () => {
                const credential = await startAuthentication({ optionsJSON: await this.send(this.urls.options) });
                await this.take(await this.send(this.urls.confirm, { credential: JSON.stringify(credential), ...(await this.signature()) }));
            });
        },

        password() {
            return this.run(async () => {
                const field = this.$refs.password;
                const state = await this.send(this.urls.confirm, { password: field.value, ...(await this.signature()) });
                field.value = '';
                await this.take(state);
            });
        },

        ask() {
            return this.run(async () => this.take(await this.withNewKey((key) => this.send(this.urls.device, { name: this.name, key }))));
        },

        /** Without the passkey: password and emergency code together. */
        rescue() {
            return this.run(async () => {
                const { rescuePassword, rescueCode } = this.$refs;
                const send = (key) => this.send(this.urls.code, { code: rescueCode.value, password: rescuePassword.value, key });
                const state = this.trusted ? await send() : await this.withNewKey(send);
                rescuePassword.value = rescueCode.value = '';
                await this.take(state);
            });
        },

        emergency() {
            return this.run(async () => this.take(await this.withNewKey((key) => this.send(this.urls.code, { code: this.$refs.emergency.value, name: this.name, key }))));
        },

        /** An approval from before browsers had keys: a code by mail renews the first device. */
        sendCode() {
            return this.run(async () => {
                const answer = await this.withNewKey((key) => this.send(this.urls.renew, { key }));
                this.mailed = Boolean(answer.mailed);

                if (!this.mailed) {
                    await this.take(answer);
                }
            });
        },

        renew() {
            return this.run(async () => this.take(await this.withNewKey((key) => this.send(this.urls.renew, { code: this.$refs.renewCode.value, key }))));
        },
    }));

    /*
     * The cover over an open page. `until` is a time of day, not a duration, so a page the browser
     * brings back from its history is covered as well once the time is up.
     */
    /* The first setup: this browser makes its key and becomes the first approved device. */
    window.Alpine.data('vaultSetup', ({ slot, failed }) => ({
        async activate() {
            try {
                const key = await createDeviceKey(slot);
                await key.keep();
                await this.$wire.activate(key.publicKey);
            } catch {
                window.dispatchEvent(new CustomEvent('toast', { detail: { message: failed } }));
            }
        },
    }));

    window.Alpine.data('vaultSheet', ({ until, armed, provable }) => ({
        until,
        shown: false,
        timer: null,

        init() {
            this.check = () => {
                // Also what an open page shows of a protected area.
                if ((armed || document.querySelector('[data-vault-content]')) && !this.shown && Date.now() / 1000 >= this.until) {
                    this.cover();
                }
            };
            this.check();
            this.timer = setInterval(this.check, 5000);

            if (provable && !this.shown) {
                this.$nextTick(async () => {
                    const lock = this.lock();
                    await lock.prove().catch(() => {});

                    if (lock.trusted) {
                        window.location.reload();
                    }
                });
            }
            document.addEventListener('visibilitychange', this.check);
            window.addEventListener('pageshow', this.check);
        },

        destroy() {
            clearInterval(this.timer);
            document.removeEventListener('visibilitychange', this.check);
            window.removeEventListener('pageshow', this.check);
        },

        /** Opened in another tab meanwhile? The lock asks the server first. */
        async cover() {
            this.shown = true;
            const lock = this.lock();
            lock.visible = true;
            let proving = false;
            await lock.send(lock.urls.state).then((state) => {
                lock.provable = state.provable;
                proving = state.provable;

                return lock.take(state);
            }).catch(() => {});

            // Only the key was missing (a new session): what was tapped works now or asks for Face ID.
            if (proving && lock.trusted && !armed) {
                window.dispatchEvent(new CustomEvent('vault-opened', { detail: { seconds: 0 } }));
            }
        },

        lock() {
            return window.Alpine.$data(this.$root.querySelector('[data-vault-lock]'));
        },

        /** What the page still shows of a protected area must not come back to light: the server leaves it out. */
        cancel() {
            if (document.querySelector('[data-vault-content]') && Date.now() / 1000 >= this.until) {
                window.location.reload();
            } else {
                this.shown = false;
                this.lock().visible = false;
            }
        },

        opened(state) {
            this.until = Date.now() / 1000 + (state?.seconds ?? 900);
            this.shown = false;
            this.lock().visible = false;
        },
    }));
});

/*
 * Safari on the iPhone sometimes leaves the fixed bars where the edge of the screen was before it was
 * turned: they then hang in the middle of the page and scroll along. Laid out anew once the turn is
 * over (its animation takes a moment), they are back at the edge.
 */
let turnTimers = [];

function settleFixedBars() {
    document.querySelectorAll('.e11-material.fixed').forEach((bar) => {
        const before = bar.style.display;
        bar.style.display = 'none';
        void bar.offsetHeight;
        bar.style.display = before;
    });

    // Without a movement Safari keeps the old position; never while something is typed.
    if (!document.activeElement?.matches?.('input, textarea, [contenteditable]')) {
        const top = window.scrollY;
        window.scrollTo({ top: top > 0 ? top - 1 : 1, behavior: 'instant' });
        window.scrollTo({ top, behavior: 'instant' });
    }
}

function settleSoon() {
    turnTimers.forEach(clearTimeout);
    turnTimers = [50, 400, 900].map((wait) => setTimeout(settleFixedBars, wait));
}

window.matchMedia('(orientation: landscape)').addEventListener('change', () => {
    settleSoon();
});

/*
 * The same happens with the keyboard: Safari pushes the page up for it and does not always take that
 * back when it closes, or when the page changes while it is open. The tab bar then hangs in the middle.
 * While somebody types it is hidden (it would only float above the keyboard), afterwards the bars are
 * laid out anew, and also when the app comes back from the background.
 */
(() => {
    const view = window.visualViewport;

    if (!view || !window.matchMedia('(pointer: coarse)').matches) {
        return;
    }

    let typing = false;
    let quiet = null;

    // Zooming in makes the visible part smaller as well, so it is counted out.
    const keyboardIsOpen = () => window.innerHeight - view.height * view.scale > 120;
    const isLeftBehind = () => !typing && Math.abs(view.scale - 1) < 0.01 && view.offsetTop > 1;

    const check = () => {
        const open = keyboardIsOpen();

        if (open !== typing) {
            typing = open;
            document.documentElement.classList.toggle('e11-typing', typing);

            if (!typing) {
                settleSoon();
            }
        }

        clearTimeout(quiet);
        quiet = setTimeout(() => isLeftBehind() && settleFixedBars(), 250);
    };

    view.addEventListener('resize', check);
    view.addEventListener('scroll', check);
    document.addEventListener('livewire:navigated', check);
    window.addEventListener('pageshow', (event) => event.persisted && settleSoon());
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && (check(), settleSoon()));
})();

/*
 * Fireworks: by themselves all day on 1 January when the page is opened (at midnight too, when it is open), or once
 * in the two weeks after for those who missed it; otherwise a small secret: Alt + Shift + F, or a long press on the logo. Only where the member is signed in.
 */
(() => {
    /** When it was last shown (milliseconds). */
    const SEEN = 'e11-new-year';
    const PAUSE = 5 * 60 * 1000;
    const nav = () => document.querySelector('[data-fireworks-year]');
    const launch = async (text = '') => (await import('./fireworks')).default({ text });
    const seen = () => {
        try {
            return Number(window.localStorage.getItem(SEEN)) || 0;
        } catch {
            return 0;
        }
    };

    const greeting = (now = new Date()) => {
        if (now.getMonth() === 0 && now.getDate() <= 14) return nav()?.dataset.fireworksYear.replace(':year', now.getFullYear()) ?? '';
        return now.getMonth() === 11 && now.getDate() === 31 ? (nav()?.dataset.fireworksEve ?? '') : '';
    };

    // On 1 January every time the page is opened or come back to (a short look elsewhere does not count), after
    // that once for those who were not there on the day.
    const newYear = (isOpened) => {
        const now = new Date();
        const last = seen();
        const isDue = isOpened && now.getDate() === 1 ? now - last > PAUSE : last < new Date(now.getFullYear(), 0, 1).getTime();
        const isBusy = document.activeElement?.matches?.('input, textarea, select, [contenteditable=true]');
        if (now.getMonth() !== 0 || now.getDate() > 14 || !isDue || document.visibilityState !== 'visible' || isBusy || !nav()) return;
        try {
            window.localStorage.setItem(SEEN, String(now.getTime()));
        } catch {
            // Without storage it would come on every page.
            return;
        }
        void launch(greeting(now)).catch(() => {});
    };

    // Not over a page that is still building up.
    const soon = (isOpened) => window.setTimeout(() => newYear(isOpened), 900);
    document.addEventListener('livewire:navigated', () => soon(false));
    document.addEventListener('visibilitychange', () => soon(true));
    soon(true);

    const today = new Date();
    if (today.getMonth() === 11 && today.getDate() === 31) {
        window.setTimeout(() => newYear(true), new Date(today.getFullYear() + 1, 0, 1) - today + 300);
    }

    document.addEventListener('keydown', (event) => {
        if (event.code !== 'KeyF' || !event.altKey || !event.shiftKey || event.ctrlKey || event.metaKey || !nav()) return;
        event.preventDefault();
        void launch(greeting()).catch(() => {});
    });

    let timer = null;
    let from = null;
    let isHeld = false;
    const release = () => {
        window.clearTimeout(timer);
        timer = null;
    };
    document.addEventListener('pointerdown', (event) => {
        release();
        isHeld = false;
        if (event.button !== 0 || !event.target.closest?.('[data-fireworks]')) return;
        from = [event.clientX, event.clientY];
        timer = window.setTimeout(() => {
            isHeld = true;
            window.E11Haptic?.(20);
            void launch(greeting()).catch(() => {});
        }, 900);
    });
    document.addEventListener('pointermove', (event) => timer && Math.hypot(event.clientX - from[0], event.clientY - from[1]) > 10 && release());
    ['pointerup', 'pointercancel'].forEach((name) => document.addEventListener(name, release));
    // After a long press the logo is no link (wire:navigate follows on mouseup), and iOS shows no preview of it.
    ['mouseup', 'click', 'contextmenu'].forEach((name) => document.addEventListener(name, (event) => {
        if (!event.target.closest?.('[data-fireworks]') || (name === 'contextmenu' ? !timer && !isHeld : !isHeld)) return;
        event.preventDefault();
        event.stopPropagation();
    }, true));
})();

// Ctrl/⌘ + Enter in a text field sends its form (like in mail apps).
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || !(event.metaKey || event.ctrlKey) || !event.target.matches?.('textarea, input')) {
        return;
    }

    const form = event.target.closest('form');

    if (form) {
        event.preventDefault();
        form.requestSubmit();
    }
});

/**
 * "05011990" becomes "05.01.1990" while typing; who types the dots may leave out zeros ("5.1.90"). A dot of
 * its own comes only together with the next digit, so that deleting works.
 */
function dateText(text) {
    if (/[^\d]/.test(text.replace(/^(\d\d)\.(?=\d|$)(\d\d)?\.?/, '$1$2'))) return text.replace(/[,\/\s-]/g, '.').replace(/[^\d.]/g, '').slice(0, 10);
    const digits = text.replace(/\D/g, '').slice(0, 8);
    return [digits.slice(0, 2), digits.slice(2, 4), digits.slice(4)].filter(Boolean).join('.');
}

/**
 * The date in a typed text: { iso, year: whether it is known }, null when there is none. With `future` (use-by
 * dates) "28" is always 2028, and month and year are enough as on a can: "062028" is its last day.
 */
function typedDate(text, yearless = false, future = false) {
    const parts = text.includes('.') ? text.split('.').filter(Boolean) : [text.slice(0, 2), text.slice(2, 4), text.slice(4)].filter(Boolean);
    const only = future ? /^(\d{1,2})\.?(?:20)?\.?(\d\d)$/.exec(text) : null;
    // No month is above 12, so "06.28" and "06.20.28" can only mean June 2028.
    if (only && (parts.length === 3 ? parts[1] === '20' : parts[1]?.length === 4 || Number(parts[1]) > 12)) {
        const last = new Date(2000 + Number(only[2]), Number(only[1]), 0);
        return Number(only[1]) >= 1 && Number(only[1]) <= 12 ? { iso: `${last.getFullYear()}-${only[1].padStart(2, '0')}-${last.getDate()}`, year: true } : null;
    }
    const [day, month, typed] = parts.map(Number);
    if (parts.length < 2 || parts.length > 3 || (!yearless && parts.length === 2) || (parts[2] && ![2, 4].includes(parts[2].length))) return null;
    // Without a year in a leap year, so that 29 February stays one. "90" is 1990, "05" is 2005.
    const now = new Date().getFullYear() % 100;
    const year = parts.length === 2 ? 2000 : parts[2].length === 4 ? typed : typed > now && !future ? 1900 + typed : 2000 + typed;
    const date = new Date(year, month - 1, day);
    if (year < 1000 || date.getMonth() !== month - 1 || date.getDate() !== day) return null;
    return { iso: `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`, year: parts.length === 3 };
}

/*
 * Drafts: forms with data-draft="key" keep what was typed in the browser (localStorage) until
 * they are sent, so a closed tab, a crash or a lost connection does not cost the text. Only
 * text fields bound with wire:model are kept; nothing leaves the device.
 */
const E11Drafts = (() => {
    const prefix = 'e11-draft:';
    const fields = (form) => Array.from(form.querySelectorAll('input[wire\\:model]:not([type=password]):not([type=file]):not([type=checkbox]):not([type=radio]):not([type=hidden]), textarea[wire\\:model]'));
    const storage = () => {
        try {
            return window.localStorage;
        } catch (error) {
            return null;
        }
    };

    const bind = (form) => {
        if (form.dataset.draftBound) {
            return;
        }

        form.dataset.draftBound = '1';
        const key = prefix + form.dataset.draft;
        const store = storage();

        if (!store) {
            return;
        }

        // Restore only into empty fields, then tell Livewire about the values.
        const saved = JSON.parse(store.getItem(key) || 'null');

        if (saved && Date.now() - saved.at < 7 * 24 * 3600 * 1000) {
            let restored = false;

            fields(form).forEach((field) => {
                const name = field.getAttribute('wire:model');

                if (saved.values[name] && !field.value) {
                    field.value = saved.values[name];
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                    restored = true;
                }
            });

            if (restored) {
                window.dispatchEvent(new CustomEvent('toast', { detail: { message: form.dataset.draftRestored || 'Draft restored' } }));
            }
        }

        form.addEventListener('input', () => {
            const values = {};
            fields(form).forEach((field) => {
                if (field.value.trim() !== '') {
                    values[field.getAttribute('wire:model')] = field.value;
                }
            });
            Object.keys(values).length ? store.setItem(key, JSON.stringify({ at: Date.now(), values })) : store.removeItem(key);
        });

        form.addEventListener('submit', () => store.removeItem(key));
    };

    const scan = () => document.querySelectorAll('form[data-draft]').forEach(bind);

    return { scan };
})();

document.addEventListener('livewire:navigated', E11Drafts.scan);
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morph.updated', () => E11Drafts.scan());
});

// Installed app on a phone (no browser reload button): pull down at the top to refresh.
(() => {
    const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

    if (!standalone || !('ontouchstart' in window)) {
        return;
    }

    let start = null;
    let direction = null;
    let indicator = null;

    // Inside something that scrolls sideways (sub-menus, tables, carousels) a swipe is never a pull.
    const scrollsSideways = (element) => {
        for (let node = element; node && node !== document.body; node = node.parentElement) {
            const style = window.getComputedStyle(node);

            if (/(auto|scroll)/.test(style.overflowX) && node.scrollWidth > node.clientWidth) {
                return true;
            }
        }

        return false;
    };

    document.addEventListener('touchstart', (event) => {
        const target = event.target;
        start = window.scrollY <= 0 && event.touches.length === 1 && !target.closest('[role=dialog], .ProseMirror, textarea, [data-no-pull]') && !scrollsSideways(target)
            ? { x: event.touches[0].clientX, y: event.touches[0].clientY }
            : null;
        direction = null;
    }, { passive: true });

    document.addEventListener('touchmove', (event) => {
        if (start === null) {
            return;
        }

        const dx = event.touches[0].clientX - start.x;
        const dy = event.touches[0].clientY - start.y;

        // Decide once after a few pixels: only a clearly downward swipe is a pull, a sideways or
        // diagonal one is left alone for the rest of the gesture.
        if (direction === null && Math.hypot(dx, dy) > 10) {
            direction = dy > 0 && Math.abs(dy) > Math.abs(dx) * 2 ? 'pull' : 'other';
        }

        if (direction !== 'pull') {
            indicator?.remove();
            indicator = null;

            return;
        }

        const distance = dy;

        if (distance > 10) {
            indicator ??= Object.assign(document.body.appendChild(document.createElement('div')), { className: 'e11-pull' });
            indicator.style.setProperty('--pull', Math.min(distance, 120) / 120);
            indicator.classList.toggle('is-ready', distance > 80 && Math.abs(dx) < distance / 2);
        }
    }, { passive: true });

    document.addEventListener('touchend', () => {
        if (indicator?.classList.contains('is-ready')) {
            window.location.reload();
        }

        indicator?.remove();
        indicator = null;
        start = null;
        direction = null;
    });
})();

// Recently opened pages for the search palette (this browser only, max. 8).
window.E11Recent = (() => {
    const key = 'e11-recent';
    const read = () => {
        try {
            return JSON.parse(window.localStorage.getItem(key) || '[]');
        } catch (error) {
            return [];
        }
    };

    return {
        list: () => read().filter((item) => item.url !== window.location.pathname + window.location.search).slice(0, 6),
        remember() {
            const title = document.querySelector('header[data-page-header] h2')?.textContent.replace(/\s+/g, ' ').trim();

            if (!title || window.location.pathname === '/dashboard') {
                return;
            }

            const url = window.location.pathname + window.location.search;

            try {
                window.localStorage.setItem(key, JSON.stringify([{ url, title }, ...read().filter((item) => item.url !== url)].slice(0, 8)));
            } catch (error) {
                // Private mode or full storage: no recent list.
            }
        },
    };
})();

document.addEventListener('livewire:navigated', () => window.E11Recent.remember());

// After signing out (login page): forget recent pages and drafts kept in this browser.
if (window.location.pathname === '/login') {
    try {
        Object.keys(window.localStorage).filter((name) => name === 'e11-recent' || name.startsWith('e11-draft:')).forEach((name) => window.localStorage.removeItem(name));
    } catch (error) {
        // Storage not available.
    }
}

// Task and inbox links (data-open-task / data-open-inbox="id") open their window in place. If the
// window does not confirm within two seconds (slow connection, error), the link is followed instead.
document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[data-open-task], a[data-open-inbox]');

    if (! link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }

    event.preventDefault();
    const kind = link.dataset.openTask !== undefined ? 'task' : 'inbox';
    const id = Number(kind === 'task' ? link.dataset.openTask : link.dataset.openInbox);
    let shown = false;
    const confirm = (e) => { if (Number(e.detail?.id) === id) { shown = true; } };
    window.addEventListener(`${kind}-sheet-shown`, confirm);
    window.dispatchEvent(new CustomEvent(`open-${kind}`, { detail: { id } }));

    setTimeout(() => {
        window.removeEventListener(`${kind}-sheet-shown`, confirm);
        if (! shown) {
            window.Livewire?.navigate ? window.Livewire.navigate(link.href) : (window.location.href = link.href);
        }
    }, 2000);
});
