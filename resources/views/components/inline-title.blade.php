@props(['value', 'save', 'max' => 255, 'label' => null])

{{--
    A heading that is renamed where it stands: tap it, type, Enter or tap elsewhere saves, Escape
    takes it back. $save is the JavaScript that stores it and sees the new text as `name`.
--}}
<span
    class="flex min-w-0"
    x-data="{
        editing: false,
        name: '',
        start() { this.name = $refs.text.innerText.trim(); this.editing = true; $nextTick(() => { $refs.field.focus(); $refs.field.select() }) },
        finish() {
            if (! this.editing) return;
            this.editing = false;
            const name = this.name.trim();
            if (name && name !== $refs.text.innerText.trim()) { $refs.text.innerText = name; {{ $save }} }
        },
    }"
>
    <button type="button" x-show="! editing" x-on:click="start()" title="{{ __('Tap to rename') }}" class="group -ms-1.5 flex min-w-0 items-center gap-2 rounded-lg px-1.5 text-start hover:bg-gray-100 dark:hover:bg-gray-700"><span x-ref="text" class="min-w-0 break-words">{{ $value }}</span> <x-icon name="pencil" class="h-4 w-4 shrink-0 text-gray-400 group-hover:text-gray-600 dark:group-hover:text-gray-200" /></button>
    <input x-show="editing" x-cloak x-ref="field" x-model="name" type="text" maxlength="{{ $max }}" aria-label="{{ $label ?? __('Name') }}" x-on:blur="finish()" x-on:keydown.enter.prevent="finish()" x-on:keydown.escape.stop="editing = false" class="block w-full min-w-[12rem] max-w-full rounded-lg border-gray-300 bg-white px-2 py-1 text-[length:inherit] font-[inherit] focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
</span>
