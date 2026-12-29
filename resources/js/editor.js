import { createAtomBlockMarkdownSpec, createBlockMarkdownSpec, Editor, Extension, InputRule, Mark, markInputRule, mergeAttributes, Node } from '@tiptap/core';
import { BubbleMenu } from '@tiptap/extension-bubble-menu';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import { TableKit } from '@tiptap/extension-table';
import { Placeholder } from '@tiptap/extensions';
import { Markdown } from '@tiptap/markdown';
import { NodeSelection, Plugin, PluginKey, TextSelection } from '@tiptap/pm/state';
import StarterKit from '@tiptap/starter-kit';
import { Suggestion } from '@tiptap/suggestion';

/**
 * Rich-text editor for pages. Content is stored as Markdown (the server renders,
 * searches and resolves [[wiki links]] from it), so the editor reads and writes
 * Markdown only; [[wiki links]] get their own inline node (see WikiLink).
 */

const WIKI_LINK_SOURCE = String.raw`\[\[([^\[\]|]+)(?:\|([^\[\]]+))?\]\]`;

/**
 * [[Title]] / [[Title|Label]] as an inline chip. It is written back to Markdown
 * verbatim (plain text would get its brackets escaped as \[\[ by the serializer).
 */
const WikiLink = Node.create({
    name: 'wikiLink',
    group: 'inline',
    inline: true,
    atom: true,
    selectable: true,

    addAttributes() {
        return {
            // Rendered via data-* attributes in renderHTML, not as raw attributes.
            target: { default: '', rendered: false },
            label: { default: null, rendered: false },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'span[data-wiki-link]',
                getAttrs: (element) => ({
                    target: element.getAttribute('data-wiki-link'),
                    label: element.getAttribute('data-label'),
                }),
            },
        ];
    },

    renderHTML({ node, HTMLAttributes }) {
        return [
            'span',
            mergeAttributes(HTMLAttributes, {
                'data-wiki-link': node.attrs.target,
                'data-label': node.attrs.label,
                class: 'wiki-link',
            }),
            node.attrs.label || node.attrs.target,
        ];
    },

    renderText({ node }) {
        return node.attrs.label ? `[[${node.attrs.target}|${node.attrs.label}]]` : `[[${node.attrs.target}]]`;
    },

    markdownTokenizer: {
        name: 'wikiLink',
        level: 'inline',
        start: (src) => src.indexOf('[['),
        tokenize(src) {
            const match = new RegExp(`^${WIKI_LINK_SOURCE}`).exec(src);

            if (!match) {
                return undefined;
            }

            return { type: 'wikiLink', raw: match[0], target: match[1].trim(), label: match[2]?.trim() || null };
        },
    },

    parseMarkdown: (token, helpers) => helpers.createNode('wikiLink', { target: token.target, label: token.label }),

    renderMarkdown: (node) => (node.attrs?.label ? `[[${node.attrs.target}|${node.attrs.label}]]` : `[[${node.attrs?.target}]]`),

    addInputRules() {
        // Typing the closing "]]" of [[Title]] turns the text into a link chip.
        // (nodeInputRule would only replace the first capture group and leave the brackets.)
        return [
            new InputRule({
                find: new RegExp(`${WIKI_LINK_SOURCE}$`),
                handler: ({ state, range, match }) => {
                    state.tr.replaceWith(
                        range.from,
                        range.to,
                        this.type.create({ target: match[1].trim(), label: match[2]?.trim() || null }),
                    );
                },
            }),
        ];
    },
});

/**
 * ![alt](src) as an inline image (e.g. uploaded page attachments), written back as Markdown.
 */
const MarkdownImage = Node.create({
    name: 'image',
    group: 'inline',
    inline: true,
    atom: true,
    draggable: true,

    addAttributes() {
        return {
            src: { default: '' },
            alt: { default: '' },
            title: { default: null },
        };
    },

    parseHTML() {
        return [{ tag: 'img[src]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['img', mergeAttributes(HTMLAttributes, { class: 'editor-image', loading: 'lazy' })];
    },

    markdownTokenName: 'image',

    parseMarkdown: (token, helpers) => helpers.createNode('image', { src: token.href, alt: token.text || '', title: token.title || null }),

    renderMarkdown: (node) => {
        const alt = (node.attrs?.alt ?? '').replace(/[\[\]]/g, '');
        const title = node.attrs?.title ? ` "${node.attrs.title}"` : '';

        return `![${alt}](${node.attrs?.src ?? ''}${title})`;
    },
});

const CALLOUT_ICONS = { info: 'ℹ️', tip: '💡', warning: '⚠️', danger: '⛔' };
const CALLOUT_TYPES = Object.keys(CALLOUT_ICONS);

/**
 * ==text== as highlighted text (rendered as <mark> on the server).
 */
const Highlight = Mark.create({
    name: 'highlight',

    parseHTML() {
        return [{ tag: 'mark' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['mark', HTMLAttributes, 0];
    },

    markdownTokenizer: {
        name: 'highlight',
        level: 'inline',
        start: (src) => src.indexOf('=='),
        tokenize(src, _tokens, lexer) {
            const match = /^==(?=\S)([\s\S]*?\S)==/.exec(src);

            if (!match) {
                return undefined;
            }

            return { type: 'highlight', raw: match[0], text: match[1], tokens: lexer.inlineTokens(match[1]) };
        },
    },

    parseMarkdown: (token, helpers) => helpers.applyMark('highlight', helpers.parseInline(token.tokens || [])),

    renderMarkdown: (node, h) => `==${h.renderChildren(node)}==`,

    addInputRules() {
        return [markInputRule({ find: /(?:^|\s)(==(?!\s)([^=]+)(?<!\s)==)$/, type: this.type })];
    },

    addKeyboardShortcuts() {
        return { 'Mod-Shift-h': () => this.editor.commands.toggleMark(this.name) };
    },
});

const TEXT_COLORS = ['gray', 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink'];

/**
 * Coloured text ("{color=green}text{/color}"), rendered as <span class="tc-green"> on the server.
 * The colour is a named palette entry so the Markdown stays short and the server can map it to a
 * theme-aware CSS class (see NoteMarkdown::colours()).
 */
const TextColor = Mark.create({
    name: 'textColor',

    addAttributes() {
        return { color: { default: 'gray' } };
    },

    parseHTML() {
        return TEXT_COLORS.map((color) => ({ tag: `span.tc-${color}`, attrs: { color } }));
    },

    renderHTML({ mark, HTMLAttributes }) {
        return ['span', mergeAttributes(HTMLAttributes, { class: `tc-${mark.attrs.color}` }), 0];
    },

    markdownTokenizer: {
        name: 'textColor',
        level: 'inline',
        start: (src) => src.indexOf('{color='),
        tokenize(src, _tokens, lexer) {
            const match = /^\{color=([a-z]+)\}([\s\S]*?)\{\/color\}/.exec(src);

            if (!match || !TEXT_COLORS.includes(match[1])) {
                return undefined;
            }

            return { type: 'textColor', raw: match[0], color: match[1], text: match[2], tokens: lexer.inlineTokens(match[2]) };
        },
    },

    parseMarkdown: (token, helpers) => helpers.applyMark('textColor', helpers.parseInline(token.tokens || []), { color: token.color }),

    renderMarkdown: (node, h) => `{color=${node.attrs?.color ?? 'gray'}}${h.renderChildren(node)}{/color}`,
});

const TEXT_SIZES = ['small', 'large', 'xl'];

/**
 * Sized text ("{size=large}text{/size}"), rendered as <span class="ts-large"> on the server.
 * The size is a named step (not a free pixel value) so the Markdown stays short and the server
 * maps it to a theme-aware CSS class (see NoteMarkdown::sizes()).
 */
const TextSize = Mark.create({
    name: 'textSize',

    addAttributes() {
        return { size: { default: 'large' } };
    },

    parseHTML() {
        return TEXT_SIZES.map((size) => ({ tag: `span.ts-${size}`, attrs: { size } }));
    },

    renderHTML({ mark, HTMLAttributes }) {
        return ['span', mergeAttributes(HTMLAttributes, { class: `ts-${mark.attrs.size}` }), 0];
    },

    markdownTokenizer: {
        name: 'textSize',
        level: 'inline',
        start: (src) => src.indexOf('{size='),
        tokenize(src, _tokens, lexer) {
            const match = /^\{size=([a-z]+)\}([\s\S]*?)\{\/size\}/.exec(src);

            if (!match || !TEXT_SIZES.includes(match[1])) {
                return undefined;
            }

            return { type: 'textSize', raw: match[0], size: match[1], text: match[2], tokens: lexer.inlineTokens(match[2]) };
        },
    },

    parseMarkdown: (token, helpers) => helpers.applyMark('textSize', helpers.parseInline(token.tokens || []), { size: token.size }),

    renderMarkdown: (node, h) => `{size=${node.attrs?.size ?? 'large'}}${h.renderChildren(node)}{/size}`,
});

/**
 * An @-mention of a household member, stored as "@[id:Name]" in Markdown and rendered as a chip
 * (<span class="mention" data-user="id">@Name</span>) by NoteMarkdown::mentions() on the server.
 * The id keeps the link stable if the display name changes.
 */
const Mention = Node.create({
    name: 'mention',
    group: 'inline',
    inline: true,
    atom: true,
    selectable: true,

    addAttributes() {
        return {
            id: { default: null, rendered: false },
            label: { default: '', rendered: false },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'span[data-user]',
                getAttrs: (element) => ({
                    id: element.getAttribute('data-user'),
                    label: (element.textContent || '').replace(/^@/, ''),
                }),
            },
        ];
    },

    renderHTML({ node, HTMLAttributes }) {
        return ['span', mergeAttributes(HTMLAttributes, { 'data-user': node.attrs.id, class: 'mention' }), `@${node.attrs.label}`];
    },

    renderText: ({ node }) => `@${node.attrs.label}`,

    markdownTokenizer: {
        name: 'mention',
        level: 'inline',
        start: (src) => src.indexOf('@['),
        tokenize(src) {
            const match = /^@\[(\d+):([^\]]+)\]/.exec(src);

            if (!match) {
                return undefined;
            }

            return { type: 'mention', raw: match[0], id: match[1], label: match[2].trim() };
        },
    },

    parseMarkdown: (token, helpers) => helpers.createNode('mention', { id: token.id, label: token.label }),

    renderMarkdown: (node) => `@[${node.attrs?.id}:${node.attrs?.label}]`,
});

/**
 * Coloured box (":::callout {type="tip"}" … ":::"); the symbol switches the colour.
 */
const Callout = Node.create({
    name: 'callout',
    group: 'block',
    content: 'block+',
    defining: true,

    addOptions() {
        return { translations: {} };
    },

    addAttributes() {
        return { type: { default: 'info' } };
    },

    parseHTML() {
        return [{ tag: 'div[data-callout]', getAttrs: (element) => ({ type: element.getAttribute('data-callout') || 'info' }) }];
    },

    renderHTML({ node, HTMLAttributes }) {
        return ['div', mergeAttributes(HTMLAttributes, { 'data-callout': node.attrs.type, class: `callout callout-${node.attrs.type}` }), 0];
    },

    ...createBlockMarkdownSpec({ nodeName: 'callout', defaultAttributes: { type: 'info' }, allowedAttributes: ['type'] }),

    addNodeView() {
        return ({ node, getPos, editor }) => {
            const dom = document.createElement('div');
            const icon = document.createElement('button');
            const content = document.createElement('div');
            icon.type = 'button';
            icon.contentEditable = 'false';
            icon.className = 'callout-icon';
            icon.title = this.options.translations.calloutTypeHint ?? '';
            content.className = 'callout-body';
            dom.append(icon, content);

            const paint = (current) => {
                dom.className = `callout callout-${current.attrs.type}`;
                icon.textContent = CALLOUT_ICONS[current.attrs.type] ?? CALLOUT_ICONS.info;
            };

            icon.addEventListener('mousedown', (event) => event.preventDefault());
            icon.addEventListener('click', () => {
                const position = getPos();
                const current = typeof position === 'number' ? editor.state.doc.nodeAt(position) : null;

                if (current) {
                    const next = CALLOUT_TYPES[(CALLOUT_TYPES.indexOf(current.attrs.type) + 1) % CALLOUT_TYPES.length];
                    editor.view.dispatch(editor.state.tr.setNodeMarkup(position, undefined, { ...current.attrs, type: next }));
                }
            });
            paint(node);

            return {
                dom,
                contentDOM: content,
                update: (updated) => {
                    if (updated.type.name !== 'callout') {
                        return false;
                    }

                    paint(updated);

                    return true;
                },
                ignoreMutation: (mutation) => !content.contains(mutation.target),
            };
        };
    },
});

/**
 * Section that opens on click (":::toggle {title="…"}" … ":::").
 */
const Toggle = Node.create({
    name: 'toggle',
    group: 'block',
    content: 'block+',
    defining: true,

    addOptions() {
        return { translations: {} };
    },

    addAttributes() {
        return { title: { default: '' } };
    },

    parseHTML() {
        return [{ tag: 'details', getAttrs: (element) => ({ title: element.querySelector('summary')?.textContent ?? '' }) }];
    },

    renderHTML({ node }) {
        return ['details', { class: 'page-toggle', open: 'open' }, ['summary', {}, node.attrs.title], ['div', { class: 'page-toggle-body' }, 0]];
    },

    ...createBlockMarkdownSpec({ nodeName: 'toggle', allowedAttributes: ['title'] }),

    addNodeView() {
        return ({ node, getPos, editor }) => {
            const dom = document.createElement('div');
            const header = document.createElement('div');
            const input = document.createElement('input');
            const content = document.createElement('div');
            dom.className = 'page-toggle';
            header.contentEditable = 'false';
            header.className = 'flex items-center gap-2';
            header.append(Object.assign(document.createElement('span'), { textContent: '▾', ariaHidden: 'true' }), input);
            input.className = 'page-toggle-title';
            input.placeholder = this.options.translations.toggleTitle ?? '';
            input.setAttribute('aria-label', this.options.translations.toggleTitle ?? '');
            input.value = node.attrs.title ?? '';
            content.className = 'page-toggle-body';
            dom.append(header, content);

            input.addEventListener('change', () => {
                const position = getPos();
                const current = typeof position === 'number' ? editor.state.doc.nodeAt(position) : null;

                if (current) {
                    editor.view.dispatch(editor.state.tr.setNodeMarkup(position, undefined, { ...current.attrs, title: input.value.replace(/"/g, '“') }));
                }
            });

            return {
                dom,
                contentDOM: content,
                update: (updated) => {
                    if (updated.type.name !== 'toggle') {
                        return false;
                    }

                    if (document.activeElement !== input) {
                        input.value = updated.attrs.title ?? '';
                    }

                    return true;
                },
                stopEvent: (event) => event.target === input,
                ignoreMutation: (mutation) => !content.contains(mutation.target),
            };
        };
    },
});

/**
 * Multi-column layout (":::columns" with nested ":::column" blocks). Columns sit side by side on
 * wide screens and stack on phones (see .page-columns in the stylesheet). The server renders the
 * same block structure.
 */
const Column = Node.create({
    name: 'column',
    content: 'block+',
    isolating: true,

    parseHTML() {
        return [{ tag: 'div[data-column]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', mergeAttributes(HTMLAttributes, { 'data-column': '', class: 'page-column' }), 0];
    },

    ...createBlockMarkdownSpec({ nodeName: 'column', content: 'block' }),
});

const Columns = Node.create({
    name: 'columns',
    group: 'block',
    content: 'column+',
    defining: true,

    parseHTML() {
        return [{ tag: 'div[data-columns]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', mergeAttributes(HTMLAttributes, { 'data-columns': '', class: 'page-columns' }), 0];
    },

    ...createBlockMarkdownSpec({ nodeName: 'columns', content: 'block' }),
});

/** A columns node with the given number of empty columns, for the slash menu. */
function makeColumns(count) {
    return {
        type: 'columns',
        content: Array.from({ length: count }, () => ({ type: 'column', content: [{ type: 'paragraph' }] })),
    };
}

/**
 * Live block (":::embed {type="tasks"} :::"): the server fills in the page's tasks, the next
 * 14 days of the calendar or the list of subpages; the editor shows a placeholder.
 */
const embedLabel = (attrs, t) => {
    const labels = { tasks: `✅ ${t.embedTasks}`, calendar: `📅 ${t.embedCalendar}`, subpages: `📄 ${t.embedSubpages}`, shopping: `🛒 ${t.embedShopping}`, collection: `🗂️ ${t.embedCollection}`, page: `📄 ${t.embedPage}`, protected: `🔒 ${t.embedProtected}`, card: `🪪 ${t.embedCard}`, meals: `🍽️ ${t.embedMeals}`, device: `💡 ${t.embedDevice}`, link: `🔗 ${attrs.title || attrs.url}` };

    return attrs.type === 'tasks' && attrs.scope ? t.embedTaskList : labels[attrs.type] ?? attrs.type;
};

/**
 * A living part of the page while writing: the very same list or table as while reading, in a frame
 * of its own (PageEmbedController). The line above it is where it can be taken hold of.
 */
function liveEmbed({ node, getPos, editor }, { translations: t, embedUrl, leave }) {
    const dom = document.createElement('div');
    const head = document.createElement('div');
    let current = node;
    let frame = null;
    dom.className = 'editor-live';
    dom.contentEditable = 'false';
    head.className = 'editor-live-head';
    head.textContent = embedLabel(node.attrs, t);
    head.addEventListener('mousedown', (event) => {
        event.preventDefault();
        editor.chain().focus().setNodeSelection(getPos()).run();
    });
    dom.append(head);

    const listen = (event) => {
        if (! frame || event.source !== frame.contentWindow || event.origin !== window.location.origin || event.data?.e11 !== 'embed') {
            return;
        }

        const { height, toast, open, view, mode } = event.data;

        if (typeof height === 'number') {
            frame.style.height = `${Math.min(4000, Math.max(40, Math.ceil(height)))}px`;
        }

        if (toast) {
            window.dispatchEvent(new CustomEvent('toast', { detail: toast }));
        }

        if (typeof open === 'string' && new URL(open).origin === window.location.origin) {
            leave(open);
        } else if (typeof open === 'string') {
            window.open(open, '_blank', 'noopener');
        }

        // Another view was chosen in it: the page keeps that.
        if (typeof view === 'string' && current.attrs.type === 'collection') {
            const pos = getPos();
            const attrs = { ...current.attrs, view: view || null, mode: mode || null };

            if (attrs.view !== current.attrs.view || attrs.mode !== current.attrs.mode) {
                editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, undefined, attrs));
            }
        }
    };
    window.addEventListener('message', listen);

    // A new page gets its address with the first words.
    const show = () => {
        const base = embedUrl();

        if (! base) {
            head.textContent = `${embedLabel(current.attrs, t)} – ${t.embedHint}`;

            return false;
        }

        head.textContent = embedLabel(current.attrs, t);
        frame = document.createElement('iframe');
        frame.loading = 'lazy';
        frame.title = embedLabel(current.attrs, t);
        frame.className = 'editor-live-frame';
        frame.src = `${base}?${new URLSearchParams(Object.entries(current.attrs).filter(([, value]) => value))}`;
        dom.append(frame);

        return true;
    };
    const waiting = show() ? null : setInterval(() => show() && clearInterval(waiting), 1500);

    return {
        dom,
        update(next) {
            if (next.type !== current.type) {
                return false;
            }

            // Another list needs another frame; another view was chosen inside of it.
            const { view, mode, ...before } = current.attrs;
            const { view: nextView, mode: nextMode, ...after } = next.attrs;

            if (JSON.stringify(before) !== JSON.stringify(after)) {
                return false;
            }

            current = next;

            return true;
        },
        selectNode: () => dom.classList.add('is-selected'),
        deselectNode: () => dom.classList.remove('is-selected'),
        stopEvent: (event) => ! head.contains(event.target) && ! /^drag|^drop/.test(event.type),
        ignoreMutation: () => true,
        destroy() {
            clearInterval(waiting);
            window.removeEventListener('message', listen);
        },
    };
}

const Embed = Node.create({
    name: 'embed',
    group: 'block',
    atom: true,
    draggable: true,
    selectable: true,

    addOptions() {
        return { translations: {}, embedUrl: null, leave: null };
    },

    addNodeView() {
        return this.options.embedUrl ? (props) => liveEmbed(props, this.options) : null;
    },

    addAttributes() {
        return { type: { default: 'tasks' }, list: { default: null }, collection: { default: null }, view: { default: null }, node: { default: null }, mode: { default: null }, scope: { default: null }, page: { default: null }, show: { default: null }, url: { default: null }, title: { default: null }, text: { default: null }, image: { default: null } };
    },

    parseHTML() {
        return [{
            tag: 'div[data-embed]',
            getAttrs: (element) => ({
                type: element.getAttribute('data-embed') || 'tasks',
                list: element.getAttribute('data-list'),
                collection: element.getAttribute('data-collection'),
                view: element.getAttribute('data-view'),
                mode: element.getAttribute('data-mode'),
                scope: element.getAttribute('data-scope'),
                page: element.getAttribute('data-page'),
                show: element.getAttribute('data-show'),
                node: element.getAttribute('data-node'),
                url: element.getAttribute('data-url'),
                title: element.getAttribute('data-title'),
                text: element.getAttribute('data-text'),
                image: element.getAttribute('data-image'),
            }),
        }];
    },

    renderHTML({ node }) {
        const t = this.options.translations;

        if (node.attrs.type === 'link') {
            const { url, title, text, image } = node.attrs;

            return ['div', { 'data-embed': 'link', 'data-url': url, 'data-title': title, 'data-text': text, 'data-image': image, class: 'editor-embed' }, `🔗 ${title || url}`];
        }

        return ['div', { 'data-embed': node.attrs.type, 'data-list': node.attrs.list, 'data-collection': node.attrs.collection, 'data-view': node.attrs.view, 'data-mode': node.attrs.mode, 'data-scope': node.attrs.scope, 'data-page': node.attrs.page, 'data-show': node.attrs.show, 'data-node': node.attrs.node, class: 'editor-embed' }, `${embedLabel(node.attrs, t)} – ${t.embedHint}`];
    },

    ...createAtomBlockMarkdownSpec({ nodeName: 'embed', defaultAttributes: { type: 'tasks' }, allowedAttributes: ['type', 'list', 'collection', 'view', 'mode', 'scope', 'page', 'show', 'node', 'url', 'title', 'text', 'image'] }),
});

/**
 * Minimal popup list for suggestions (slash menu, [[ autocomplete):
 * positioned under the cursor, arrow keys + Enter, click to pick.
 */
function suggestionPopup(renderItem) {
    let element;
    let items = [];
    let selected = 0;
    let command;

    const choose = (index) => {
        if (items[index]) {
            command(items[index]);
        }
    };

    const draw = () => {
        element.replaceChildren(
            ...(items.length
                ? items.map((item, index) => {
                      const button = document.createElement('button');
                      button.type = 'button';
                      button.className = 'editor-popup-item' + (index === selected ? ' is-selected' : '');
                      button.setAttribute('role', 'option');
                      button.setAttribute('aria-selected', index === selected ? 'true' : 'false');
                      renderItem(button, item);
                      button.addEventListener('mousedown', (event) => {
                          event.preventDefault();
                          choose(index);
                      });
                      return button;
                  })
                : []),
        );
        element.hidden = items.length === 0;
        element.querySelector('.is-selected')?.scrollIntoView({ block: 'nearest' });
    };

    const place = (clientRect) => {
        const rect = clientRect?.();

        if (!rect) {
            return;
        }

        const top = Math.min(rect.bottom + 6, window.innerHeight - element.offsetHeight - 8);
        const left = Math.min(rect.left, window.innerWidth - element.offsetWidth - 8);
        element.style.top = `${Math.max(8, top)}px`;
        element.style.left = `${Math.max(8, left)}px`;
    };

    return {
        onStart(props) {
            element = document.createElement('div');
            element.className = 'editor-popup';
            element.setAttribute('role', 'listbox');
            document.body.appendChild(element);
            items = props.items;
            command = props.command;
            selected = 0;
            draw();
            place(props.clientRect);
        },
        onUpdate(props) {
            items = props.items;
            command = props.command;
            selected = Math.min(selected, Math.max(0, items.length - 1));
            draw();
            place(props.clientRect);
        },
        onKeyDown({ event }) {
            if (items.length === 0) {
                return false;
            }

            if (event.key === 'ArrowDown') {
                selected = (selected + 1) % items.length;
                draw();
                return true;
            }

            if (event.key === 'ArrowUp') {
                selected = (selected + items.length - 1) % items.length;
                draw();
                return true;
            }

            if (event.key === 'Enter' || event.key === 'Tab') {
                choose(selected);
                return true;
            }

            if (event.key === 'Escape') {
                element.hidden = true;
                return true;
            }

            return false;
        },
        onExit() {
            element?.remove();
            element = null;
        },
    };
}

function slashCommands(t, onPickFile, onPickList, onLinkCard, newSubpage) {
    return [
        { title: t.text, hint: '¶', run: (c) => c.setParagraph() },
        { title: t.heading1, hint: 'H1', run: (c) => c.setHeading({ level: 1 }) },
        { title: t.heading2, hint: 'H2', run: (c) => c.setHeading({ level: 2 }) },
        { title: t.heading3, hint: 'H3', run: (c) => c.setHeading({ level: 3 }) },
        { title: t.bulletList, hint: '•', run: (c) => c.toggleBulletList() },
        { title: t.orderedList, hint: '1.', run: (c) => c.toggleOrderedList() },
        { title: t.taskList, hint: '☐', run: (c) => c.toggleTaskList() },
        { title: t.quote, hint: '❝', run: (c) => c.toggleBlockquote() },
        { title: t.codeBlock, hint: '</>', run: (c) => c.toggleCodeBlock() },
        { title: t.divider, hint: '—', run: (c) => c.setHorizontalRule() },
        { title: t.tableOfContents, hint: '≡', run: (c) => c.insertContent({ type: 'paragraph', content: [{ type: 'text', text: '[toc]' }] }) },
        { title: t.table, hint: '▦', run: (c) => c.insertTable({ rows: 3, cols: 3, withHeaderRow: true }) },
        ...['info', 'tip', 'warning', 'danger'].map((type) => ({
            title: t[`callout${type[0].toUpperCase()}${type.slice(1)}`],
            hint: CALLOUT_ICONS[type],
            run: (c) => c.insertContent({ type: 'callout', attrs: { type }, content: [{ type: 'paragraph' }] }),
        })),
        { title: t.toggle, hint: '▾', run: (c) => c.insertContent({ type: 'toggle', attrs: { title: '' }, content: [{ type: 'paragraph' }] }) },
        { title: t.columns2, hint: '▥', run: (c) => c.insertContent(makeColumns(2)) },
        { title: t.columns3, hint: '◫', run: (c) => c.insertContent(makeColumns(3)) },
        { title: t.embedTasks, hint: '✅', run: (c) => c.insertContent({ type: 'embed', attrs: { type: 'tasks' } }) },
        { title: t.embedCalendar, hint: '📅', run: (c) => c.insertContent({ type: 'embed', attrs: { type: 'calendar' } }) },
        { title: t.embedSubpages, hint: '📄', run: (c) => c.insertContent({ type: 'embed', attrs: { type: 'subpages' } }) },
        { title: t.pageLink, hint: '[[ ]]', run: (c) => c.insertContent('[[') },
        ...(newSubpage ? [{ title: t.newSubpage, hint: '📄', run: (c) => { newSubpage(); return c; } }] : []),
        ...(onLinkCard ? [{ title: t.linkPreview, hint: '🔗', run: (c) => { onLinkCard(); return c; } }] : []),
        ...(onPickList ? [{ title: t.database, hint: '🗂️', run: (c) => { onPickList(); return c; } }] : []),
        ...(onPickList ? [{ title: t.insertList, hint: '📋', run: (c) => { onPickList(); return c; } }] : []),
        ...(onPickFile ? [{ title: t.attachment, hint: '📎', run: (c) => { onPickFile(); return c; } }] : []),
    ];
}

/**
 * Move the current top-level block up or down with Alt+↑ / Alt+↓ (Notion-style "arrange blocks").
 * Dependency-free: the official drag-handle extension pulls in the whole collaboration/Yjs stack,
 * which is far too heavy just for reordering.
 */
const BlockMove = Extension.create({
    name: 'blockMove',

    addCommands() {
        return {
            moveBlock:
                (direction) =>
                ({ state, dispatch }) => {
                    const { $from } = state.selection;

                    if ($from.depth < 1) {
                        return false;
                    }

                    const doc = state.doc;
                    const index = $from.index(0);

                    if (direction < 0 ? index === 0 : index >= doc.childCount - 1) {
                        return false;
                    }

                    if (!dispatch) {
                        return true;
                    }

                    const node = doc.child(index);
                    const sibling = doc.child(index + direction);
                    const nodeStart = $from.before(1);
                    const tr = state.tr.delete(nodeStart, nodeStart + node.nodeSize);
                    const insertPos = direction < 0 ? nodeStart - sibling.nodeSize : nodeStart + sibling.nodeSize;

                    tr.insert(insertPos, node);
                    tr.setSelection(TextSelection.near(tr.doc.resolve(insertPos + 1)));
                    dispatch(tr.scrollIntoView());

                    return true;
                },
        };
    },

    addKeyboardShortcuts() {
        return {
            'Alt-ArrowUp': () => this.editor.commands.moveBlock(-1),
            'Alt-ArrowDown': () => this.editor.commands.moveBlock(1),
        };
    },
});

/**
 * The handle next to a block (⠿): drag it to another place, or tap it to turn the block into
 * something else, copy, move or delete it, or to make a page of its own from it. Only for writing
 * right on a page; on phones the same menu opens from the toolbar.
 */
const BlockHandle = Extension.create({
    name: 'blockHandle',

    addOptions() {
        return { translations: {}, addPage: null };
    },

    addStorage() {
        return { openAtCursor: () => {} };
    },

    addProseMirrorPlugins() {
        const { editor, storage } = this;
        const { translations: t, addPage } = this.options;
        let menu = null;

        const close = () => {
            menu?.remove();
            menu = null;
            document.removeEventListener('mousedown', outside, true);
            document.removeEventListener('keydown', escape, true);
        };
        const outside = (event) => { if (! menu?.contains(event.target)) close(); };
        const escape = (event) => {
            if (event.key === 'Escape') {
                event.stopPropagation();
                close();
            }
        };

        /** The outermost block at a position of the document. */
        const blockAt = (pos) => {
            const $pos = editor.state.doc.resolve(Math.max(0, Math.min(pos, editor.state.doc.content.size)));
            const start = $pos.depth > 0 ? $pos.before(1) : pos;
            const node = editor.state.doc.nodeAt(start);

            return node ? { start, node } : null;
        };

        const act = (start, change) => {
            const node = editor.state.doc.nodeAt(start);
            close();

            if (node) {
                change(node);
            }
        };

        /** The cursor stands in the block, then it is turned into something else. */
        const turn = (start, command) => act(start, (node) => {
            if (node.isAtom) {
                return;
            }

            command(editor.chain().focus().setTextSelection(start + 1).clearNodes()).run();
        });

        const wrap = (start, type, attrs) => act(start, (node) => {
            const inner = ['callout', 'toggle', 'blockquote'].includes(node.type.name) ? node.content.toJSON() : [node.type.name === 'heading' ? { type: 'paragraph', content: node.content.toJSON() ?? undefined } : node.toJSON()];
            editor.chain().focus().insertContentAt({ from: start, to: start + node.nodeSize }, { type, attrs, content: inner }).run();
        });

        /** A heading takes everything along up to the next heading of its kind. */
        const toPage = async (start) => {
            const doc = editor.state.doc;
            const first = doc.nodeAt(start);
            close();

            if (! first) {
                return;
            }

            let end = start + first.nodeSize;
            const parts = [];
            const isHeading = first.type.name === 'heading';

            if (isHeading) {
                for (let node = doc.nodeAt(end); node && ! (node.type.name === 'heading' && node.attrs.level <= first.attrs.level); node = doc.nodeAt(end)) {
                    parts.push(node.toJSON());
                    end += node.nodeSize;
                }
            } else {
                parts.push(first.toJSON());
            }

            const suggested = (first.textContent.split('\n')[0] ?? '').trim().slice(0, 80);
            const title = isHeading && suggested ? suggested : window.prompt(t.newSubpageAsk, suggested);

            if (! title?.trim()) {
                return;
            }

            const body = parts.length ? editor.storage.markdown.manager.serialize({ type: 'doc', content: parts }) : '';
            const before = editor.state.doc;
            const page = await addPage(title.trim(), body);

            // Nothing is taken out of the page unless it stands in the new one and is still where it was.
            if (page?.title && editor.state.doc.eq(before)) {
                editor.chain().focus().insertContentAt({ from: start, to: end }, { type: 'paragraph', content: [{ type: 'wikiLink', attrs: { target: page.title } }] }).run();
            }
        };

        const open = (start, rect) => {
            close();
            const button = (label, hint, run) => {
                const element = document.createElement('button');
                element.type = 'button';
                element.className = 'editor-popup-item';
                const sign = document.createElement('span');
                sign.className = 'editor-popup-hint';
                sign.textContent = hint;
                element.append(sign, document.createTextNode(label));
                element.addEventListener('mousedown', (event) => event.preventDefault());
                element.addEventListener('click', run);

                return element;
            };
            const heading = document.createElement('p');
            heading.className = 'editor-popup-title';
            heading.textContent = t.turnInto;
            const line = document.createElement('hr');
            line.className = 'my-1 border-gray-200 dark:border-gray-700';
            const isAtom = editor.state.doc.nodeAt(start)?.isAtom;

            menu = document.createElement('div');
            menu.className = 'editor-popup';
            menu.setAttribute('role', 'menu');
            menu.append(
                ...(isAtom ? [] : [
                    heading,
                    button(t.text, '¶', () => turn(start, (c) => c.setParagraph())),
                    ...[1, 2, 3].map((level) => button(t[`heading${level}`], `H${level}`, () => turn(start, (c) => c.setHeading({ level })))),
                    button(t.bulletList, '•', () => turn(start, (c) => c.toggleBulletList())),
                    button(t.orderedList, '1.', () => turn(start, (c) => c.toggleOrderedList())),
                    button(t.taskList, '☐', () => turn(start, (c) => c.toggleTaskList())),
                    button(t.quote, '❝', () => turn(start, (c) => c.toggleBlockquote())),
                    button(t.codeBlock, '</>', () => turn(start, (c) => c.toggleCodeBlock())),
                    button(t.calloutTip, '💡', () => wrap(start, 'callout', { type: 'tip' })),
                    button(t.toggle, '▾', () => wrap(start, 'toggle', { title: '' })),
                    line,
                ]),
                ...(addPage && ! isAtom ? [button(t.toSubpage, '📄', () => toPage(start))] : []),
                button(t.duplicate, '⧉', () => act(start, (node) => editor.chain().focus().insertContentAt(start + node.nodeSize, node.toJSON()).run())),
                button(t.moveUp, '↑', () => act(start, () => editor.chain().focus().setTextSelection(start + 1).moveBlock(-1).run())),
                button(t.moveDown, '↓', () => act(start, () => editor.chain().focus().setTextSelection(start + 1).moveBlock(1).run())),
                button(t.delete, '🗑', () => act(start, (node) => editor.chain().focus().deleteRange({ from: start, to: start + node.nodeSize }).run())),
            );
            document.body.appendChild(menu);
            menu.style.top = `${Math.max(8, Math.min(rect.bottom + 4, window.innerHeight - menu.offsetHeight - 8))}px`;
            menu.style.left = `${Math.max(8, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8))}px`;
            document.addEventListener('mousedown', outside, true);
            document.addEventListener('keydown', escape, true);
        };

        storage.openAtCursor = (rect) => {
            const block = blockAt(editor.state.selection.from);

            if (block) {
                open(block.start, rect);
            }
        };

        return [
            new Plugin({
                key: new PluginKey('blockHandle'),
                view: (view) => {
                    const handle = document.createElement('div');
                    let start = null;
                    handle.className = 'editor-handle';
                    handle.draggable = true;
                    handle.hidden = true;
                    handle.textContent = '⠿';
                    handle.title = t.handle;
                    handle.setAttribute('aria-hidden', 'true');
                    document.body.appendChild(handle);

                    const hide = () => { handle.hidden = true; };
                    // Without a mouse the handle stands next to the block the cursor is in.
                    const isTouch = window.matchMedia('(pointer: coarse)').matches;
                    const stand = () => {
                        const block = isTouch && view.hasFocus() && ! menu ? blockAt(view.state.selection.from) : null;
                        const dom = block ? view.nodeDOM(block.start) : null;

                        if (! (dom instanceof HTMLElement)) {
                            return hide();
                        }

                        const box = dom.getBoundingClientRect();
                        start = block.start;
                        handle.hidden = false;
                        handle.style.top = `${box.top + Math.min(2, Math.max(0, (box.height - 28) / 2))}px`;
                        handle.style.left = `${Math.max(0, view.dom.getBoundingClientRect().left - 28)}px`;
                    };

                    // Pulling with the finger: a line shows where the block will stand, the page rolls along at its edges.
                    let pull = null;
                    const line = document.createElement('div');
                    line.className = 'editor-drop-line';
                    line.hidden = true;
                    document.body.appendChild(line);
                    const aim = (y) => {
                        const frame = view.dom.getBoundingClientRect();
                        const blocks = [...view.dom.children].filter((child) => child.getBoundingClientRect().height > 0);
                        const next = blocks.find((child) => { const box = child.getBoundingClientRect(); return y < box.top + box.height / 2; });
                        const edge = next ? next.getBoundingClientRect().top - 3 : (blocks.at(-1)?.getBoundingClientRect().bottom ?? frame.top) + 3;
                        pull.to = next ? blockAt(view.posAtDOM(next, 0))?.start ?? null : view.state.doc.content.size;
                        line.hidden = false;
                        line.style.top = `${edge}px`;
                        line.style.left = `${frame.left}px`;
                        line.style.width = `${frame.width}px`;
                        handle.style.top = `${y - 14}px`;
                    };
                    const letGo = () => {
                        clearInterval(pull?.roll);
                        pull = null;
                        line.hidden = true;
                    };
                    handle.addEventListener('touchstart', (event) => {
                        const y = event.touches[0].clientY;
                        pull = { from: start, to: null, y, at: y, moved: false, roll: null };
                    }, { passive: true });
                    handle.addEventListener('touchmove', (event) => {
                        if (! pull) {
                            return;
                        }

                        event.preventDefault();
                        pull.y = event.touches[0].clientY;

                        if (! pull.moved && Math.abs(pull.y - pull.at) < 6) {
                            return;
                        }

                        if (! pull.moved) {
                            pull.moved = true;
                            pull.roll = setInterval(() => {
                                const by = pull.y < 120 ? -10 : (pull.y > window.innerHeight - 110 ? 10 : 0);

                                if (by) {
                                    window.scrollBy(0, by);
                                    aim(pull.y);
                                }
                            }, 16);
                        }

                        aim(pull.y);
                    }, { passive: false });
                    handle.addEventListener('touchend', (event) => {
                        const { from, to, moved } = pull ?? {};
                        letGo();
                        // No click afterwards, so the keyboard stays.
                        event.preventDefault();

                        if (! moved) {
                            open(start, handle.getBoundingClientRect());
                            return;
                        }

                        const node = view.state.doc.nodeAt(from);

                        if (node && to !== null && (to < from || to > from + node.nodeSize)) {
                            const target = to > from ? to - node.nodeSize : to;
                            const tr = view.state.tr.delete(from, from + node.nodeSize).insert(target, node);
                            view.dispatch(tr.setSelection(TextSelection.near(tr.doc.resolve(target + 1))));
                        }

                        stand();
                    }, { passive: false });
                    handle.addEventListener('touchcancel', () => { letGo(); stand(); });

                    const moved = () => { if (! pull) (isTouch ? stand : hide)(); };
                    const follow = (event) => {
                        if (isTouch) {
                            return;
                        }

                        if (menu || event.buttons !== 0 || handle.contains(event.target)) {
                            return;
                        }

                        const frame = view.dom.getBoundingClientRect();

                        if (event.clientX < frame.left - 48 || event.clientX > frame.right || event.clientY < frame.top || event.clientY > frame.bottom) {
                            hide();
                            return;
                        }

                        const element = [...view.dom.children].find((child) => { const box = child.getBoundingClientRect(); return event.clientY >= box.top - 4 && event.clientY <= box.bottom + 4; });

                        if (! element) {
                            hide();
                            return;
                        }

                        const block = blockAt(view.posAtDOM(element, 0));

                        if (! block) {
                            hide();
                            return;
                        }

                        const box = element.getBoundingClientRect();
                        start = block.start;
                        handle.hidden = false;
                        handle.style.top = `${box.top + Math.min(4, Math.max(0, (box.height - 28) / 2))}px`;
                        handle.style.left = `${Math.max(2, frame.left - 28)}px`;
                    };

                    handle.addEventListener('click', () => open(start, handle.getBoundingClientRect()));
                    handle.addEventListener('dragstart', (event) => {
                        const node = view.state.doc.nodeAt(start);

                        if (! node) {
                            return;
                        }

                        view.dispatch(view.state.tr.setSelection(NodeSelection.create(view.state.doc, start)));
                        const dom = view.nodeDOM(start);
                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', node.textContent);

                        if (dom instanceof HTMLElement) {
                            event.dataTransfer.setDragImage(dom, 0, 0);
                        }

                        // ProseMirror takes it from here, as with anything dragged inside the text.
                        view.dragging = { slice: view.state.selection.content(), move: true };
                    });
                    handle.addEventListener('dragend', () => { hide(); view.dragging = null; });
                    document.addEventListener('mousemove', follow);
                    window.addEventListener('scroll', moved, true);
                    view.dom.addEventListener('focus', () => setTimeout(stand, 50));
                    view.dom.addEventListener('blur', () => { if (isTouch && ! pull) setTimeout(() => { if (! view.hasFocus() && ! menu) hide(); }, 200); });

                    return {
                        update: (current, previous) => {
                            if (isTouch) {
                                if (! pull) stand();
                            } else if (! previous.doc.eq(current.state.doc)) {
                                hide();
                            }
                        },
                        destroy: () => {
                            close();
                            letGo();
                            line.remove();
                            handle.remove();
                            document.removeEventListener('mousemove', follow);
                            window.removeEventListener('scroll', moved, true);
                        },
                    };
                },
            }),
        ];
    },
});

/**
 * Puts the cursor where the text was tapped before the editor opened; otherwise to the end, or
 * nowhere when the title comes first.
 */
export function placeCursor(editor, place, titleFirst) {
    if (titleFirst) {
        return;
    }

    let found = null;

    if (place?.text) {
        editor.state.doc.descendants((node, pos) => {
            if (found === null && node.isTextblock && node.textContent.trim() !== '' && place.text.includes(node.textContent.trim())) {
                found = pos + 1 + Math.min(place.offset, node.content.size);
            }

            return found === null;
        });
    }

    // Without scrolling: the text stands where it stood before.
    editor.commands.focus(found ?? 'end', { scrollIntoView: found === null && editor.state.doc.textContent !== '' });
}

const SlashMenu = Extension.create({
    name: 'slashMenu',

    addOptions() {
        return { translations: {}, onPickFile: null, onPickList: null, onLinkCard: null, addPage: null };
    },

    addProseMirrorPlugins() {
        const { translations, addPage } = this.options;
        // After the menu has closed and taken its text away.
        const newSubpage = addPage ? () => setTimeout(async () => {
            const title = window.prompt(translations.newSubpageAsk, '');
            const page = title?.trim() ? await addPage(title.trim()) : null;

            if (page?.title) {
                this.editor.chain().focus().insertContent([{ type: 'wikiLink', attrs: { target: page.title } }, { type: 'text', text: ' ' }]).run();
            }
        }, 50) : null;
        const commands = slashCommands(translations, this.options.onPickFile, this.options.onPickList, this.options.onLinkCard, newSubpage);

        return [
            Suggestion({
                editor: this.editor,
                pluginKey: new PluginKey('slashMenu'),
                char: '/',
                allowedPrefixes: [' ', ' '],
                items: ({ query }) => commands.filter((item) => (item.title ?? '').toLowerCase().includes(query.toLowerCase())),
                command: ({ editor, range, props }) => props.run(editor.chain().focus().deleteRange(range)).run(),
                render: () =>
                    suggestionPopup((button, item) => {
                        const hint = document.createElement('span');
                        hint.className = 'editor-popup-hint';
                        hint.textContent = item.hint;
                        button.append(hint, document.createTextNode(item.title));
                    }),
            }),
        ];
    },
});

const PageLinkAutocomplete = Extension.create({
    name: 'pageLinkAutocomplete',

    addOptions() {
        return { pageTitles: [], translations: {}, searchLinks: null, addPage: null };
    },

    addProseMirrorPlugins() {
        const { pageTitles, translations, searchLinks, addPage } = this.options;

        return [
            Suggestion({
                editor: this.editor,
                pluginKey: new PluginKey('pageLinkAutocomplete'),
                char: '[[',
                allowSpaces: true,
                allowedPrefixes: null,
                // Pages become [[wiki links]]; tasks, entries and recipes (found on the server)
                // become regular links to their stable URL.
                items: async ({ query }) => {
                    const term = query.replace(/\]+$/, '').trim();
                    const matches = pageTitles.filter((title) => title.toLowerCase().includes(term.toLowerCase())).slice(0, 6);
                    const exists = pageTitles.some((title) => title.toLowerCase() === term.toLowerCase());
                    let others = [];

                    if (searchLinks && term !== '') {
                        try {
                            others = (await searchLinks(term)).filter((node) => !node.page).slice(0, 6);
                        } catch (error) {
                            others = [];
                        }
                    }

                    return [
                        ...matches.map((title) => ({ title })),
                        ...others.map((node) => ({ title: node.title, url: node.url, icon: node.icon, kind: node.kind })),
                        ...(term !== '' && !exists ? [{ title: term, isNew: true }] : []),
                    ];
                },
                command: ({ editor, range, props }) => {
                    // Swallow a "]]" that may already follow the cursor.
                    const after = editor.state.doc.textBetween(range.to, Math.min(range.to + 2, editor.state.doc.content.size), '');
                    const to = after === ']]' ? range.to + 2 : range.to;

                    const link = props.url
                        ? { type: 'text', text: `${props.icon} ${props.title}`, marks: [{ type: 'link', attrs: { href: props.url } }] }
                        : { type: 'wikiLink', attrs: { target: props.title } };

                    editor
                        .chain()
                        .focus()
                        .insertContentAt({ from: range.from, to }, [link, { type: 'text', text: ' ' }])
                        .run();

                    // A link to a page that does not exist yet makes it, below this one.
                    if (props.isNew && addPage) {
                        addPage(props.title).then((page) => page?.title && pageTitles.push(page.title)).catch(() => {});
                    }
                },
                render: () =>
                    suggestionPopup((button, item) => {
                        const hint = document.createElement('span');
                        hint.className = 'editor-popup-hint';
                        hint.textContent = item.isNew ? '+' : (item.icon ?? '📄');
                        button.append(hint, document.createTextNode(item.isNew ? `${translations.newPage}: ${item.title}` : item.title));

                        if (item.kind) {
                            const kind = document.createElement('span');
                            kind.className = 'editor-popup-kind';
                            kind.textContent = item.kind;
                            button.append(kind);
                        }
                    }),
            }),
        ];
    },
});

/**
 * "@" finds everything: members (mentioned), pages, tasks, people, trips, mails … (linked) and a day
 * ("@morgen": a task that leads back here). Members are fetched on the server
 * (searchMentions), and the chosen one is inserted as a Mention node ("@[id:Name]" in Markdown).
 */
const MentionAutocomplete = Extension.create({
    name: 'mentionAutocomplete',

    addOptions() {
        return { translations: {}, searchMentions: null, remind: null };
    },

    addProseMirrorPlugins() {
        const { searchMentions, remind } = this.options;

        return [
            Suggestion({
                editor: this.editor,
                pluginKey: new PluginKey('mentionAutocomplete'),
                char: '@',
                // Titles have several words; without a hit the list closes by itself.
                allowSpaces: true,
                items: async ({ query }) => {
                    if (!searchMentions || query.length > 40) {
                        return [];
                    }

                    try {
                        return (await searchMentions(query.trim())).slice(0, 14);
                    } catch (error) {
                        return [];
                    }
                },
                command: async ({ editor, range, props }) => {
                    const put = (node, at) => editor.chain().focus().insertContentAt(at, [node, { type: 'text', text: ' ' }]).run();
                    const link = (text, href) => ({ type: 'text', text, marks: [{ type: 'link', attrs: { href } }] });

                    if (props.remind) {
                        // The words go at once; the link follows when the task exists.
                        editor.chain().focus().deleteRange(range).run();
                        const task = await remind(props.remind);
                        put(link(`⏰ ${task.title}`, task.url), editor.state.selection.from);
                    } else if (props.member) {
                        put({ type: 'mention', attrs: { id: String(props.id), label: props.name } }, range);
                    } else if (props.page) {
                        put({ type: 'wikiLink', attrs: { target: props.title } }, range);
                    } else {
                        put(link(`${props.icon} ${props.title}`, props.url), range);
                    }
                },
                render: () =>
                    suggestionPopup((button, item) => {
                        const hint = document.createElement('span');
                        hint.className = 'editor-popup-hint';
                        hint.textContent = item.member ? '@' : item.icon;
                        button.append(hint, document.createTextNode(item.member ? item.name : item.title));

                        if (item.kind) {
                            const kind = document.createElement('span');
                            kind.className = 'editor-popup-kind';
                            kind.textContent = item.kind;
                            button.append(kind);
                        }
                    }),
            }),
        ];
    },
});

/**
 * Column widths of resizable tables: GFM/CommonMark tables have no syntax for a column's width,
 * so a plain pipe table round-tripped through Markdown would always lose a resize. Each table's
 * widths (one per column, 0 for "not resized") are instead carried in an HTML comment right
 * after it — inert in both CommonMark (a raw HTML comment) and in this editor's own renderer
 * (NoteMarkdown strips the same pattern before turning the page into HTML).
 */
const COLWIDTHS_COMMENT = /\n?<!--colwidths:([\d,]*)-->/g;

/**
 * Pulls every "<!--colwidths:…-->" comment out of the raw Markdown (in document order) before
 * it reaches the parser — otherwise it would show up as a literal HTML comment node in the
 * editor. Returns the cleaned Markdown and one width-array per table, in the same order the
 * tables themselves appear.
 *
 * @returns {{ markdown: string, widthsByTable: number[][] }}
 */
/**
 * True when the Markdown has raw HTML the rich editor cannot represent (it would be silently
 * dropped on save) — outside fenced code blocks and inline code spans, where angle brackets are
 * literal text, not real HTML, and round-trip through the editor's own code-block node untouched.
 * A false positive here is not cosmetic: it permanently kicks a page into the plain-textarea
 * fallback, which has no slash menu, no table, no formatting — just raw Markdown.
 */
export function hasUnsupportedHtml(markdown) {
    const withoutColwidthHints = extractColwidthHints(markdown).markdown;
    const withoutCode = withoutColwidthHints.replace(/^```.*$[\s\S]*?^```$/gm, '').replace(/`[^`\n]+`/g, '');

    return /<[a-z!/]/i.test(withoutCode);
}

export function extractColwidthHints(markdown) {
    const widthsByTable = [];
    const cleaned = markdown.replace(COLWIDTHS_COMMENT, (_match, list) => {
        widthsByTable.push(list.length ? list.split(',').map(Number) : []);

        return '';
    });

    return { markdown: cleaned, widthsByTable };
}

/**
 * Column index of a cell within its row (relative to its table), accounting for the colspan of
 * cells before it — one cell spanning 2 columns pushes every following column index up by 1.
 */
function columnIndexAt(table, relativePos) {
    const row = table.resolve(relativePos).parent;
    const cell = table.nodeAt(relativePos);
    let column = 0;

    for (let i = 0; i < row.childCount && row.child(i) !== cell; i++) {
        column += row.child(i).attrs.colspan ?? 1;
    }

    return column;
}

/**
 * Applies previously extracted column widths to the tables now in the document, in order. Cells
 * are addressed by column index (accounting for colspan), not by position, since every cell in a
 * column carries the same colwidth once resized.
 */
function applyColwidthHints(editor, widthsByTable) {
    if (!widthsByTable.length) {
        return;
    }

    const { tr } = editor.state;
    let tableIndex = 0;

    editor.state.doc.descendants((table, tablePos) => {
        if (table.type.name !== 'table') {
            return true;
        }

        const widths = widthsByTable[tableIndex++] ?? [];

        if (widths.length) {
            table.descendants((cell, relativePos) => {
                if (cell.type.name !== 'tableCell' && cell.type.name !== 'tableHeader') {
                    return true;
                }

                const width = widths[columnIndexAt(table, relativePos)];

                if (width) {
                    tr.setNodeAttribute(tablePos + 1 + relativePos, 'colwidth', [width]);
                }

                return false;
            });
        }

        return false;
    });

    if (tr.docChanged) {
        editor.view.dispatch(tr);
    }
}

/** Which table of the text the cursor is in (from the top, -1 = none), and how many there are. */
export function tablePlace(editor) {
    const { from } = editor.state.selection;
    let [index, count] = [-1, 0];

    editor.state.doc.descendants((node, position) => {
        if (node.type.name !== 'table') {
            return true;
        }

        index = from > position && from < position + node.nodeSize ? count : index;
        count++;

        return false;
    });

    return { index, count };
}

/**
 * Widens or narrows the column the cursor is currently in by a fixed step (every cell of that
 * column together, like a resize-handle drag) — a tap-friendly alternative to the drag handle for
 * touch screens, where dragging a 4px column border reliably is impractical.
 */
export function nudgeColumnWidth(editor, delta) {
    const { state, view } = editor;
    const { $from } = state.selection;
    let tablePos = null;
    let cellPos = null;

    for (let d = $from.depth; d > 0; d--) {
        const name = $from.node(d).type.name;

        if (name === 'tableCell' || name === 'tableHeader') {
            cellPos = $from.before(d);
        }

        if (name === 'table') {
            tablePos = $from.before(d);
            break;
        }
    }

    if (tablePos === null || cellPos === null) {
        return;
    }

    const table = state.doc.nodeAt(tablePos);
    const column = columnIndexAt(table, cellPos - tablePos - 1);
    const [currentWidth] = table.nodeAt(cellPos - tablePos - 1).attrs.colwidth ?? [];
    const width = Math.max(60, (currentWidth || 150) + delta);
    const tr = state.tr;

    table.descendants((cell, relativePos) => {
        if (cell.type.name !== 'tableCell' && cell.type.name !== 'tableHeader') {
            return true;
        }

        if (columnIndexAt(table, relativePos) === column) {
            tr.setNodeAttribute(tablePos + 1 + relativePos, 'colwidth', [width]);
        }

        return false;
    });

    if (tr.docChanged) {
        view.dispatch(tr);
    }
}

/**
 * Reads the column widths of every resized table in the current document, in order — null for a
 * table nobody has resized (so it keeps auto-sizing instead of being pinned to its last render).
 *
 * @returns {number[][]}
 */
function readColwidthHints(editor) {
    const widthsByTable = [];

    editor.state.doc.descendants((table) => {
        if (table.type.name !== 'table') {
            return true;
        }

        const columns = [];
        const firstRow = table.firstChild;

        firstRow?.forEach((cell) => {
            const [width] = cell.attrs.colwidth ?? [];
            columns.push(width || 0, ...Array((cell.attrs.colspan ?? 1) - 1).fill(0));
        });

        widthsByTable.push(columns.some(Boolean) ? columns : []);

        return false;
    });

    return widthsByTable;
}

/**
 * Re-inserts a "<!--colwidths:…-->" comment after each table in freshly serialised Markdown, in
 * the same order extractColwidthHints() reads them back out.
 */
function injectColwidthHints(markdown, widthsByTable) {
    if (!widthsByTable.some((widths) => widths.length)) {
        return markdown;
    }

    let tableIndex = 0;

    // A pipe-table block: a header row, its "|---|---|" separator, then zero or more data rows.
    return markdown.replace(/^(\|.*\|\n\|[-:| ]+\|\n(?:\|.*\|\n?)*)/gm, (block) => {
        const widths = widthsByTable[tableIndex++] ?? [];

        return widths.length ? `${block.replace(/\n$/, '')}\n<!--colwidths:${widths.join(',')}-->\n` : block;
    });
}

/**
 * @param {HTMLElement} element     Mount point for the editable area.
 * @param {HTMLElement} bubbleMenu  Toolbar shown above selected text.
 * @param {object} options          { markdown, pageTitles, translations, onChange(markdown), onFiles(files), onPickFile(), onPickList(), onLinkCard(), searchLinks(term) }
 */
/**
 * Shows a text that was joined with someone else's changes; the cursor stays at the words it was at,
 * and "Undo" does not take back what the other person wrote.
 */
export function showJoinedText(editor, markdown) {
    const { markdown: cleaned, widthsByTable } = extractColwidthHints(markdown);
    const before = editor.state.doc;
    const { from, to } = editor.state.selection;
    const focused = editor.isFocused;

    editor.chain().setMeta('addToHistory', false).setContent(cleaned, { contentType: 'markdown', emitUpdate: false }).run();
    applyColwidthHints(editor, widthsByTable);

    const after = editor.state.doc;
    const start = before.content.findDiffStart(after.content);
    const moved = (position) => {
        const target = start !== null && position > start ? position + after.content.size - before.content.size : position;

        return Math.max(1, Math.min(target, after.content.size - 1));
    };

    if (focused && after.content.size > 1) {
        editor.view.dispatch(editor.state.tr.setSelection(TextSelection.between(after.resolve(moved(from)), after.resolve(moved(to)))).setMeta('addToHistory', false));
    }
}

export function createPageEditor(element, bubbleMenu, { markdown, pageTitles, translations, onChange, onFiles, onPickFile, onPickList, onLinkCard, searchLinks, searchMentions, remind, addPage = null, handles = false, embedUrl = null, leave = null }) {
    const { markdown: cleanedMarkdown, widthsByTable } = extractColwidthHints(markdown);
    // The bubble menu plugin attaches the toolbar itself when text is selected
    // (and only ever hides it after having shown it), so start detached.
    bubbleMenu.remove();

    const editor = new Editor({
        element,
        extensions: [
            StarterKit.configure({
                // "++underline++" is not CommonMark: the server would show the plus signs.
                underline: false,
                link: { openOnClick: false, autolink: true, protocols: ['http', 'https', 'mailto'] },
            }),
            TaskList,
            TaskItem.configure({ nested: true }),
            TableKit.configure({ table: { resizable: true, lastColumnResizable: true } }),
            Placeholder.configure({ placeholder: translations.placeholder }),
            Markdown,
            // Stays inside the Alpine component (moving it to <body> would detach its
            // bindings) but is positioned against the viewport, so nothing covers it.
            BubbleMenu.configure({ element: bubbleMenu, options: { strategy: 'fixed', placement: 'top' } }),
            WikiLink,
            MarkdownImage,
            Highlight,
            TextColor,
            TextSize,
            Column,
            Columns,
            Callout.configure({ translations }),
            Toggle.configure({ translations }),
            Embed.configure({ translations, embedUrl, leave }),
            BlockMove,
            SlashMenu.configure({ translations, onPickFile, onPickList, onLinkCard, addPage }),
            ...(handles ? [BlockHandle.configure({ translations, addPage })] : []),
            PageLinkAutocomplete.configure({ pageTitles, translations, searchLinks, addPage }),
            Mention,
            MentionAutocomplete.configure({ translations, searchMentions, remind }),
        ],
        content: cleanedMarkdown,
        contentType: 'markdown',
        editorProps: {
            attributes: { class: 'note-content note-editor', 'aria-label': translations.editorLabel },
            // Files dropped or pasted into the text are uploaded as page attachments.
            handleDrop: (view, event) => {
                const files = event.dataTransfer?.files;

                if (!files?.length) {
                    return false;
                }

                event.preventDefault();
                const position = view.posAtCoords({ left: event.clientX, top: event.clientY });

                if (position) {
                    view.dispatch(view.state.tr.setSelection(TextSelection.near(view.state.doc.resolve(position.pos))));
                }

                onFiles?.(files);

                return true;
            },
            handlePaste: (view, event) => {
                const files = event.clipboardData?.files;

                if (!files?.length) {
                    return false;
                }

                onFiles?.(files);

                return true;
            },
        },
        onUpdate: ({ editor }) => onChange(injectColwidthHints(editor.getMarkdown(), readColwidthHints(editor))),
    });

    applyColwidthHints(editor, widthsByTable);

    return editor;
}
