{{-- A page as read: its text with the embedded lists in between, which work in place (NoteMarkdown::parts()). --}}
<div class="note-content">
    @foreach ($parts as $part)
        @if (is_string($part))
            {!! $part !!}
        @elseif ($part['type'] === 'collection')
            <livewire:collections.show :collection="$part['id']" :embed="['index' => $part['index'], 'view' => $part['view'], 'mode' => $part['mode']]" lazy :key="'embed-'.$pageId.'-'.$part['index'].'-collection-'.$part['id']" />
        @elseif ($part['type'] === 'device')
            <livewire:embeds.device :device-id="$part['id']" :key="'embed-'.$pageId.'-'.$part['index'].'-device-'.$part['id']" />
        @elseif ($part['type'] === 'shopping')
            <livewire:embeds.shopping :list-id="$part['id']" :key="'embed-'.$pageId.'-'.$part['index'].'-shopping-'.$part['id']" />
        @elseif ($part['type'] === 'calendar')
            <livewire:embeds.calendar :days="$part['id']" :key="'embed-'.$pageId.'-'.$part['index'].'-calendar-'.$part['id']" />
        @elseif ($part['type'] === 'tasks')
            <livewire:embeds.tasks :page-id="$pageId" :scope="$part['scope']" :key="'embed-'.$pageId.'-'.$part['index'].'-tasks-'.$part['scope']" />
        @elseif ($part['type'] === 'page')
            <livewire:embeds.page :source-id="$part['id']" :key="'embed-'.$pageId.'-'.$part['index'].'-page-'.$part['id']" />
        @endif
    @endforeach
</div>
