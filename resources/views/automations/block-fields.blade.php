{{-- Fields of one trigger, condition or action in the automation editor ($path = wire:model prefix). --}}
@php
    $type = $block['type'] ?? '';
    $operators = \App\Support\Automation\AutomationCatalog::OPERATORS;
    $entityList = 'automation-entities';
@endphp

@if ($kind !== 'action' && $type === 'calendar')
    @foreach (\App\Support\Automation\AutomationCatalog::calendarSources() as $source => $label)
        <label class="flex items-center gap-1"><input type="checkbox" value="{{ $source }}" wire:model="{{ $path }}.sources" class="rounded-sm border-gray-300 text-indigo-600"> {{ $label }}</label>
    @endforeach
    <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" placeholder="{{ __('Holiday') }}" aria-label="{{ __('Word in the title') }}">
    @if ($kind === 'trigger')
        <select wire:model="{{ $path }}.edge" class="{{ $small }}" aria-label="{{ __('When') }}">
            <option value="start">{{ __('begins') }}</option>
            <option value="end">{{ __('ends') }}</option>
        </select>
    @else
        <select wire:model="{{ $path }}.active" class="{{ $small }}" aria-label="{{ __('Condition') }}">
            <option value="1">{{ __('is entered today') }}</option>
            <option value="0">{{ __('is not entered today') }}</option>
        </select>
    @endif
@elseif ($type === 'mode')
    <select wire:model="{{ $path }}.key" class="{{ $small }}" aria-label="{{ __('Mode') }}">
        @foreach ($modes as $mode)
            <option value="{{ $mode->key }}">{{ $mode->icon }} {{ $mode->name }}</option>
        @endforeach
    </select>
    @if ($kind === 'trigger')
        <select wire:model="{{ $path }}.edge" class="{{ $small }}"><option value="on">{{ __('is switched on') }}</option><option value="off">{{ __('is switched off') }}</option></select>
    @else
        <select wire:model="{{ $path }}.active" class="{{ $small }}"><option value="1">{{ $kind === 'action' ? __('switch on') : __('is on') }}</option><option value="0">{{ $kind === 'action' ? __('switch off') : __('is off') }}</option></select>
    @endif
@elseif ($type === 'time')
    <input type="time" wire:model="{{ $path }}.at" class="{{ $small }}" aria-label="{{ __('Time') }}">
    @foreach ($weekdays as $day => $label)
        <label class="flex items-center gap-0.5"><input type="checkbox" value="{{ $day }}" wire:model="{{ $path }}.days" class="rounded-sm border-gray-300 text-indigo-600"> {{ $label }}</label>
    @endforeach
    <span class="text-xs text-gray-500">{{ __('no day = every day') }}</span>
@elseif ($type === 'time_window' || $type === 'presence_start')
    @if ($type === 'presence_start')
        <div class="flex w-full flex-wrap gap-2">
            @forelse ($entities->filter(fn ($entity) => in_array($entity->domain(), ['light', 'switch'], true)) as $entity)
                <label class="flex items-center gap-1"><input type="checkbox" value="{{ $entity->entity_id }}" wire:model="{{ $path }}.entities" class="rounded-sm border-gray-300 text-indigo-600"> {{ $entity->icon() }} {{ $entity->name }}</label>
            @empty
                <span class="text-xs text-amber-700 dark:text-amber-300">{{ __('Add lights under Smart home › Connections & devices first.') }}</span>
            @endforelse
        </div>
    @endif
    {{ __('from') }} <input type="time" wire:model="{{ $path }}.from" class="{{ $small }}"> {{ __('to') }} <input type="time" wire:model="{{ $path }}.until" class="{{ $small }}">
@elseif ($type === 'weekdays')
    @foreach ($weekdays as $day => $label)
        <label class="flex items-center gap-0.5"><input type="checkbox" value="{{ $day }}" wire:model="{{ $path }}.days" class="rounded-sm border-gray-300 text-indigo-600"> {{ $label }}</label>
    @endforeach
@elseif ($type === 'entity')
    <input type="text" list="{{ $entityList }}" wire:model="{{ $path }}.entity_id" class="w-56 {{ $small }}" placeholder="binary_sensor.fenster" aria-label="{{ __('Entity') }}">
    <select wire:model="{{ $path }}.operator" class="{{ $small }}">@foreach ($operators as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <input type="text" wire:model="{{ $path }}.value" class="w-24 {{ $small }}" placeholder="on" aria-label="{{ __('Value') }}">
@elseif ($type === 'sun')
    @if ($kind === 'trigger')
        <select wire:model="{{ $path }}.event" class="{{ $small }}"><option value="sunset">{{ __('Sunset') }}</option><option value="sunrise">{{ __('Sunrise') }}</option></select>
        <input type="number" min="-180" max="180" step="5" wire:model="{{ $path }}.offset" class="w-20 {{ $small }}" aria-label="{{ __('Offset in minutes') }}"> {{ __('min (e.g. -30 = half an hour before)') }}
        <span class="w-full text-xs text-gray-500">{{ __('Uses the weather place from your profile.') }}</span>
    @else
        <select wire:model="{{ $path }}.state" class="{{ $small }}"><option value="dark">{{ __('dark outside') }}</option><option value="light">{{ __('light outside') }}</option></select>
    @endif
@elseif ($type === 'appointment')
    <input type="number" min="0" max="1440" step="5" wire:model="{{ $path }}.minutes" class="w-20 {{ $small }}"> {{ __('minutes before appointments with') }}
    <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" placeholder="{{ __('any title') }}" aria-label="{{ __('Word in the title') }}">
@elseif ($type === 'entry_created' || $type === 'entry')
    <select wire:model="{{ $path }}.collection" class="max-w-full {{ $small }}" aria-label="{{ __('Collection') }}">
        @foreach (\App\Support\Automation\EntryEvents::collectionChoices(auth()->user(), (int) auth()->user()->currentHousehold()?->id) as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
    </select>
    @if ($type === 'entry')<input type="text" wire:model="{{ $path }}.title" class="min-w-[12rem] flex-1 {{ $small }}" placeholder="{{ __('Title') }}" aria-label="{{ __('Title') }}">@endif
@elseif ($type === 'entry_changed' || $type === 'entry_set')
    <select wire:model="{{ $path }}.field" class="max-w-full {{ $small }}" aria-label="{{ __('Field') }}">
        @foreach (\App\Support\Automation\EntryEvents::fieldChoices(auth()->user(), (int) auth()->user()->currentHousehold()?->id, $type === 'entry_set') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
    </select>
    {{ $type === 'entry_set' ? '→' : __('to') }}
    <input type="text" wire:model="{{ $path }}.value" class="w-40 {{ $small }}" placeholder="{{ $type === 'entry_set' ? __('empty') : __('any value') }}" aria-label="{{ __('Value') }}">
    @if ($type === 'entry_set')<span class="w-full text-xs text-gray-500">{{ __('Works when an entry of this collection starts the automation. Dates may say “today”, numbers “+1”.') }}</span>@endif
@elseif ($type === 'task_due')
    {{ __('Tasks with a time, title contains') }} <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" placeholder="{{ __('any title') }}" aria-label="{{ __('Word in the title') }}">
@elseif ($type === 'budget')
    {{ __('A budget of this month reaches') }} <input type="number" min="10" max="300" step="5" wire:model="{{ $path }}.percent" class="w-20 {{ $small }}"> %
@elseif ($type === 'presence')
    <select wire:model="{{ $path }}.state" class="{{ $small }}">@foreach (\App\Support\Automation\AutomationCatalog::presenceStates() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <span class="w-full text-xs text-gray-500">{{ __('Uses the people (person.…) picked under Smart home.') }}</span>
@elseif ($type === 'delay')
    <input type="number" min="1" max="1440" wire:model="{{ $path }}.minutes" class="w-20 {{ $small }}"> {{ __('minutes, then the next actions') }}
@elseif ($type === 'evcc_plan')
    <input type="text" wire:model="{{ $path }}.vehicle" class="w-32 {{ $small }}" placeholder="{{ __('vehicle name in evcc') }}" aria-label="{{ __('Vehicle') }}">
    {{ __('to') }} <input type="number" min="20" max="100" step="5" wire:model="{{ $path }}.soc" class="w-20 {{ $small }}"> % {{ __('by') }} <input type="time" wire:model="{{ $path }}.time" class="{{ $small }}">
@elseif ($type === 'evcc')
    @if (in_array($block['metric'] ?? '', ['vehicleSoc', 'connected', 'charging'], true))
        {{ __('Charging point') }} <input type="number" min="1" max="9" wire:model="{{ $path }}.loadpoint" class="w-16 {{ $small }}">
    @endif
    <select wire:model.live="{{ $path }}.metric" class="{{ $small }}">@foreach (\App\Support\Automation\AutomationCatalog::evccMetrics() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <select wire:model="{{ $path }}.operator" class="{{ $small }}">@foreach ($operators as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <input type="text" wire:model="{{ $path }}.value" class="w-24 {{ $small }}" aria-label="{{ __('Value') }}">
@elseif ($type === 'ha_service')
    <input type="text" wire:model="{{ $path }}.service" class="w-44 {{ $small }}" placeholder="light.turn_on" aria-label="{{ __('Home Assistant service') }}">
    <input type="text" list="{{ $entityList }}" wire:model="{{ $path }}.entity_id" class="w-52 {{ $small }}" placeholder="light.wohnzimmer" aria-label="{{ __('Entity') }}">
    <input type="text" wire:model="{{ $path }}.data" class="w-56 {{ $small }}" placeholder='{"brightness_pct": 40}' aria-label="{{ __('Extra data (JSON)') }}">
@elseif ($type === 'evcc_mode')
    {{ __('Charging point') }} <input type="number" min="1" max="9" wire:model="{{ $path }}.loadpoint" class="w-16 {{ $small }}">
    <select wire:model="{{ $path }}.mode" class="{{ $small }}">@foreach (\App\Support\Automation\AutomationCatalog::evccModes() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
@elseif ($type === 'evcc_limit')
    {{ __('Charging point') }} <input type="number" min="1" max="9" wire:model="{{ $path }}.loadpoint" class="w-16 {{ $small }}">
    <input type="number" min="20" max="100" step="5" wire:model="{{ $path }}.soc" class="w-20 {{ $small }}"> %
@elseif ($type === 'push')
    <select wire:model="{{ $path }}.to" class="{{ $small }}"><option value="me">{{ __('to me') }}</option><option value="household">{{ __('to the whole household') }}</option></select>
    <input type="text" wire:model="{{ $path }}.title" class="w-48 {{ $small }}" placeholder="{{ __('Title') }}">
    <input type="text" wire:model="{{ $path }}.body" class="w-56 {{ $small }}" placeholder="{{ __('Text') }}">
    <label class="flex items-center gap-1"><input type="checkbox" wire:model="{{ $path }}.urgent" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('urgent') }}</label>
@elseif ($type === 'ask')
    <select wire:model="{{ $path }}.to" class="{{ $small }}"><option value="me">{{ __('to me') }}</option><option value="household">{{ __('to the whole household') }}</option></select>
    <input type="text" wire:model="{{ $path }}.title" class="w-48 {{ $small }}" placeholder="{{ __('e.g. Everybody is out – switch off the lights?') }}" aria-label="{{ __('Question') }}">
    <input type="text" wire:model="{{ $path }}.body" class="w-48 {{ $small }}" placeholder="{{ __('Text') }}">
    <input type="text" wire:model="{{ $path }}.yes" class="w-28 {{ $small }}" aria-label="{{ __('Button “yes”') }}">
    <input type="text" wire:model="{{ $path }}.no" class="w-28 {{ $small }}" aria-label="{{ __('Button “no”') }}">
    {{ __('answer within') }} <input type="number" min="1" max="48" wire:model="{{ $path }}.hours" class="w-16 {{ $small }}"> {{ __('h') }}
    <span class="w-full text-xs text-gray-500">{{ __('The following actions run only after “yes”.') }}</span>
@elseif ($type === 'task')
    <input type="text" wire:model="{{ $path }}.title" class="w-56 {{ $small }}" placeholder="{{ __('e.g. Water the plants') }}">
    <select wire:model="{{ $path }}.due" class="{{ $small }}"><option value="today">{{ __('due today') }}</option><option value="tomorrow">{{ __('due tomorrow') }}</option><option value="">{{ __('no date') }}</option></select>
@elseif ($type === 'entity_for')
    <input type="text" list="{{ $entityList }}" wire:model="{{ $path }}.entity_id" class="w-56 {{ $small }}" placeholder="binary_sensor.haustuer" aria-label="{{ __('Entity') }}">
    {{ __('is') }} <input type="text" wire:model="{{ $path }}.value" class="w-20 {{ $small }}" placeholder="on" aria-label="{{ __('Value') }}">
    {{ __('for') }} <input type="number" min="1" max="1440" wire:model="{{ $path }}.minutes" class="w-20 {{ $small }}" aria-label="{{ __('Minutes') }}"> {{ __('min') }}
@elseif ($type === 'weather')
    <select wire:model="{{ $path }}.metric" class="{{ $small }}">@foreach (\App\Support\Automation\AutomationCatalog::weatherMetrics() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <select wire:model="{{ $path }}.operator" class="{{ $small }}">@foreach (['gt' => '>', 'lt' => '<'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <input type="number" wire:model="{{ $path }}.value" class="w-20 {{ $small }}" aria-label="{{ __('Value') }}">
    <span class="w-full text-xs text-gray-500">{{ __('Uses the weather place from your profile.') }}</span>
@elseif ($type === 'waste')
    {{ __('At') }} <input type="time" wire:model="{{ $path }}.at" class="{{ $small }}" aria-label="{{ __('Time') }}">
    {{ __('when tomorrow has an entry with') }} <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" aria-label="{{ __('Word in the title') }}">
    <span class="w-full text-xs text-gray-500">{{ __('Enter the collection dates in the calendar or subscribe to the waste calendar of your town.') }}</span>
@elseif ($type === 'mail')
    {{ __('Subject or sender contains') }} <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" placeholder="{{ __('any mail') }}" aria-label="{{ __('Word in the subject') }}">
    <span class="w-full text-xs text-gray-500">{{ __('Mails to the household address (Settings › Mail).') }}</span>
@elseif (in_array($type, ['deadline', 'birthday', 'expiry'], true))
    <input type="number" min="0" max="{{ $type === 'deadline' ? 30 : 365 }}" wire:model="{{ $path }}.days" class="w-20 {{ $small }}" aria-label="{{ __('Days before') }}"> {{ __('days before, at') }}
    <input type="time" wire:model="{{ $path }}.at" class="{{ $small }}" aria-label="{{ __('Time') }}">
    @if ($type === 'deadline')
        <input type="text" wire:model="{{ $path }}.keyword" class="w-36 {{ $small }}" placeholder="{{ __('any entry') }}" aria-label="{{ __('Word in the entry or collection') }}">
        <span class="w-full text-xs text-gray-500">{{ __('Date fields with a reminder in collections, e.g. the cancellation deadline of contracts (up to 30 days ahead).') }}</span>
    @endif
@elseif ($type === 'balance')
    <input type="text" wire:model="{{ $path }}.account" class="w-36 {{ $small }}" placeholder="{{ __('any of my accounts') }}" aria-label="{{ __('Account') }}">
    <select wire:model="{{ $path }}.operator" class="{{ $small }}">@foreach (['lt' => '<', 'gt' => '>'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
    <input type="number" step="0.01" wire:model="{{ $path }}.value" class="w-24 {{ $small }}" aria-label="{{ __('Amount') }}"> €
@elseif ($type === 'event')
    <input type="text" wire:model="{{ $path }}.title" class="w-56 {{ $small }}" placeholder="{{ __('e.g. Take out the bins') }}" aria-label="{{ __('Title') }}">
    <select wire:model="{{ $path }}.day" class="{{ $small }}"><option value="today">{{ __('today') }}</option><option value="tomorrow">{{ __('tomorrow') }}</option><option value="week">{{ __('in a week') }}</option></select>
    <input type="time" wire:model="{{ $path }}.time" class="{{ $small }}" aria-label="{{ __('Time') }}">
@elseif ($type === 'shopping')
    <input type="text" wire:model="{{ $path }}.items" class="w-64 {{ $small }}" placeholder="{{ __('e.g. Milk, bread') }}" aria-label="{{ __('Items, separated by commas') }}">
@elseif ($type === 'email')
    <select wire:model="{{ $path }}.to" class="{{ $small }}"><option value="me">{{ __('to me') }}</option><option value="household">{{ __('to the whole household') }}</option></select>
    <input type="text" wire:model="{{ $path }}.subject" class="w-48 {{ $small }}" placeholder="{{ __('Subject') }}" aria-label="{{ __('Subject') }}">
    <input type="text" wire:model="{{ $path }}.body" class="w-64 {{ $small }}" placeholder="{{ __('Text') }}" aria-label="{{ __('Text') }}">
@elseif ($type === 'tts')
    <input type="text" list="{{ $entityList }}" wire:model="{{ $path }}.media_player" class="w-48 {{ $small }}" placeholder="media_player.kueche" aria-label="{{ __('Speaker') }}">
    <input type="text" wire:model="{{ $path }}.message" class="w-64 {{ $small }}" placeholder="{{ __('e.g. The washing machine is done') }}" aria-label="{{ __('Text') }}">
    <input type="text" wire:model="{{ $path }}.engine" class="w-48 {{ $small }}" aria-label="{{ __('Speech service (tts.…)') }}">
@elseif ($type === 'scene_snapshot')
    <select wire:model.live="{{ $path }}.mode" class="{{ $small }}"><option value="save">{{ __('remember') }}</option><option value="restore">{{ __('restore') }}</option></select>
    <input type="text" wire:model="{{ $path }}.scene" class="w-36 {{ $small }}" aria-label="{{ __('Name of the snapshot') }}">
    @if (($block['mode'] ?? 'save') === 'save')
        <input type="text" wire:model="{{ $path }}.entities" class="w-64 {{ $small }}" placeholder="light.wohnzimmer, light.flur" aria-label="{{ __('Devices, separated by commas') }}">
    @endif
    <span class="w-full text-xs text-gray-500">{{ __('Remember the lights before a change and restore them afterwards.') }}</span>
@elseif ($type === 'webhook')
    <input type="url" wire:model="{{ $path }}.url" class="w-72 {{ $small }}" placeholder="https://…" aria-label="{{ __('Address') }}">
    <input type="text" wire:model="{{ $path }}.body" class="w-56 {{ $small }}" placeholder="{{ __('Message') }}" aria-label="{{ __('Message') }}">
    <span class="w-full text-xs text-gray-500">{{ __('Sends a POST with JSON (automation, reason, message, time) – public addresses or the home network via VPN.') }}</span>
@elseif ($type === 'manual')
    <span class="text-xs text-gray-500">{{ __('Runs only with “Run now”.') }}</span>
@endif

@once
    <datalist id="automation-entities">
        @foreach ($entities as $entity)
            <option value="{{ $entity->entity_id }}">{{ $entity->name }}</option>
        @endforeach
    </datalist>
@endonce
