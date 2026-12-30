@props(['model', 'yearKnown' => null, 'future' => false])

{{--
    A date that is long ago, typed instead of looked up: "05011990" becomes 05.01.1990, "5.1.90" as well.
    With $future (use-by dates) month and year are enough: "062028" is the last day of June 2028.
    With $yearKnown (a model) day and month are enough. Logic: e11TypedDate in resources/js/app.js.
--}}
<input
    type="text" inputmode="numeric" autocomplete="off" maxlength="10" placeholder="{{ $future ? __('DD.MM.YYYY or MM.YYYY') : __('DD.MM.YYYY') }}"
    x-data="e11TypedDate(@js($model), @js($yearKnown), @js($future))" x-model="text" x-on:input="typed()" x-on:change="commit()"
    x-bind:aria-invalid="wrong" x-bind:class="wrong && 'border-red-500! text-red-700! dark:text-red-300!'"
    {{ $attributes }}
>
