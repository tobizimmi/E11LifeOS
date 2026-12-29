@use('App\Models\CollectionProperty')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta name="referrer" content="no-referrer">
        <title>{{ $form->title ?? __('Form') }} · {{ config('app.name') }}</title>
        <link rel="icon" href="{{ asset('icons/icon.svg') }}" type="image/svg+xml">
        @vite(['resources/css/app.css'])
    </head>
    <body class="min-h-screen bg-gray-100 font-sans text-gray-900 antialiased dark:bg-gray-900 dark:text-gray-100">
        @php $input = 'mt-1 block w-full rounded-xl border-gray-300 text-base shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100'; @endphp
        <main class="mx-auto max-w-xl px-4 py-6 sm:py-12">
            @if ($sent)
                <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800" role="status">
                    <p class="text-4xl" aria-hidden="true">✓</p>
                    <h1 class="mt-3 text-xl font-semibold">{{ __('Thank you, your entry has arrived.') }}</h1>
                    @if ($form)
                        <a href="{{ url()->current() }}" class="mt-4 inline-flex min-h-11 items-center text-indigo-600 underline dark:text-indigo-400">{{ __('Send another entry') }}</a>
                    @endif
                </div>
            @elseif (! $form)
                <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800">
                    <h1 class="text-xl font-semibold">{{ __('This form is closed.') }}</h1>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('The link has expired, was switched off or no more entries are accepted. Please ask the person who sent it to you.') }}</p>
                </div>
            @else
                <form method="POST" action="{{ route('collections.form.store', request()->route('token')) }}" class="space-y-5 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800 sm:p-8">
                    @csrf
                    <header>
                        <h1 class="text-2xl font-bold">{{ $form->title }}</h1>
                        @if ($form->intro)
                            <p class="mt-2 whitespace-pre-line text-sm text-gray-600 dark:text-gray-300">{{ $form->intro }}</p>
                        @endif
                    </header>

                    @if ($errors->any())
                        <p role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300">{{ __('Something is missing or does not fit. Please check the marked fields.') }}</p>
                    @endif

                    <div>
                        <label for="title" class="text-sm font-medium">{{ $form->collection->titleName() }} <span class="text-red-600" aria-hidden="true">*</span></label>
                        <input id="title" name="title" {{ \App\Support\Collections\TitleColumn::inputAttributes(\App\Support\Collections\TitleColumn::type($form->collection)) }} required maxlength="255" value="{{ old('title') }}" class="{{ $input }}">
                        @error('title')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    @foreach ($fields as $field)
                        @php
                            $id = 'field-'.$field->id;
                            $name = 'values['.$field->id.']';
                            $old = old('values.'.$field->id);
                            $required = $field->required && $field->type !== CollectionProperty::TYPE_CHECKBOX;
                        @endphp
                        <div>
                            @if ($field->type === CollectionProperty::TYPE_CHECKBOX)
                                <label class="flex min-h-11 items-center gap-3 text-sm font-medium"><input type="checkbox" name="{{ $name }}" value="1" @checked($old) class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600">{{ $field->name }}</label>
                            @elseif ($field->type === CollectionProperty::TYPE_MULTI_SELECT)
                                <fieldset>
                                    <legend class="text-sm font-medium">{{ $field->name }}@if ($required) <span class="text-red-600" aria-hidden="true">*</span>@endif</legend>
                                    @foreach ($field->selectOptions() as $option)
                                        <label class="flex min-h-11 items-center gap-3 text-sm"><input type="checkbox" name="{{ $name }}[]" value="{{ $option['id'] }}" @checked(in_array($option['id'], (array) $old, true)) class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600">{{ $option['name'] }}</label>
                                    @endforeach
                                </fieldset>
                            @else
                                <label for="{{ $id }}" class="text-sm font-medium">{{ $field->name }}@if ($required) <span class="text-red-600" aria-hidden="true">*</span>@endif</label>
                                @if ($field->type === CollectionProperty::TYPE_LONG_TEXT)
                                    <textarea id="{{ $id }}" name="{{ $name }}" rows="4" maxlength="5000" @required($required) class="{{ $input }}">{{ is_string($old) ? $old : '' }}</textarea>
                                @elseif (in_array($field->type, [CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_RATING], true))
                                    <select id="{{ $id }}" name="{{ $name }}" @required($required) class="{{ $input }}">
                                        <option value="">—</option>
                                        @foreach ($field->type === CollectionProperty::TYPE_RATING ? array_map(fn ($stars) => ['id' => (string) $stars, 'name' => str_repeat('★', $stars)], [5, 4, 3, 2, 1]) : $field->selectOptions() as $option)
                                            <option value="{{ $option['id'] }}" @selected($old === $option['id'])>{{ $option['name'] }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input id="{{ $id }}" name="{{ $name }}" value="{{ is_string($old) ? $old : '' }}" @required($required)
                                        type="{{ [CollectionProperty::TYPE_NUMBER => 'number', CollectionProperty::TYPE_DATE => 'date', CollectionProperty::TYPE_EMAIL => 'email', CollectionProperty::TYPE_PHONE => 'tel', CollectionProperty::TYPE_URL => 'url'][$field->type] ?? 'text' }}"
                                        @if ($field->type === CollectionProperty::TYPE_NUMBER) step="any" inputmode="decimal" @endif class="{{ $input }}">
                                @endif
                            @endif
                            @if ($field->help)<p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $field->help }}</p>@endif
                            @error('values.'.$field->id)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                        </div>
                    @endforeach

                    {{-- Invisible to people; programs that fill it are ignored. --}}
                    <div class="hidden" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                    <button type="submit" class="min-h-11 w-full rounded-full bg-indigo-600 px-5 font-semibold text-white hover:bg-indigo-700">{{ __('Send') }}</button>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Your details go only to the person who sent you this link.') }}</p>
                </form>
            @endif
        </main>
    </body>
</html>
