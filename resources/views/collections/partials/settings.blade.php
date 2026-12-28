{{-- Collection settings: details, properties and form builder (variables from collections/show). --}}
            {{-- Settings: collection details + properties --}}
            @if ($showSettings)
                <section class="bg-white dark:bg-gray-800 shadow-xs rounded-2xl p-5 space-y-5">
                    <form wire:submit="saveCollectionDetails" class="flex flex-wrap items-end gap-3">
                        <div class="w-20">
                            <x-input-label for="collectionIcon" :value="__('Icon')" />
                            <x-text-input wire:model="collectionIcon" id="collectionIcon" class="mt-1 block w-full text-center" maxlength="16" placeholder="{{ \App\Models\Collection::DEFAULT_ICON }}" />
                        </div>
                        <div class="flex-1 min-w-[12rem]">
                            <x-input-label for="collectionName" :value="__('Name')" />
                            <x-text-input wire:model="collectionName" id="collectionName" class="mt-1 block w-full" required />
                        </div>
                        <div class="w-44">
                            <x-input-label for="collectionDefaultView" :value="__('Default view')" />
                            <select wire:model="collectionDefaultView" id="collectionDefaultView" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 shadow-xs">
                                <option value="">{{ __('Automatic') }}</option>
                                @foreach (['cards' => __('Cards'), 'list' => __('List'), 'table' => __('Table'), 'board' => __('Board'), 'calendar' => __('Calendar'), 'map' => __('Map')] as $viewKey => $viewLabel)
                                    <option value="{{ $viewKey }}">{{ $viewLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" x-data x-on:click="const name = window.prompt({{ \Illuminate\Support\Js::from(__('Name of the template:')) }}, {{ \Illuminate\Support\Js::from($collection->name) }}); if (name && name.trim()) { $wire.saveAsTemplate(name.trim()) }">⧉ {{ __('Save as template') }}</x-secondary-button>
                        @if ($collection->system_key === null)
                            <x-danger-button type="button" wire:click="deleteCollection" wire:confirm="{{ __('Delete this collection and all its entries?') }}">{{ __('Delete collection') }}</x-danger-button>
                        @endif
                    </form>
                    <x-input-error :messages="$errors->get('collectionName')" />

                    @if ($collection->system_key === null)
                        <details class="rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                            <summary class="cursor-pointer text-sm font-medium text-gray-800 dark:text-gray-100">👥 {{ __('Who sees this collection?') }}</summary>
                            <div class="mt-3"><livewire:sharing.panel type="collection" :id="$collection->id" :wire:key="'share-collection-'.$collection->id" /></div>
                        </details>
                    @endif

                    @if ($collection->system_key === null && \App\Support\Security\Vault::on(auth()->user()))
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                            <div class="min-w-0 flex-1 basis-64">
                                <p class="text-sm font-medium text-gray-800 dark:text-gray-100">🔒 {{ __('Protected area') }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $collection->protected ? __('The entries open only after Face ID or the password, for everybody who sees this collection.') : __('Open the entries only after Face ID or the password, for everybody who sees this collection.') }}</p>
                            </div>
                            <x-secondary-button type="button" wire:click="toggleProtection">{{ $collection->protected ? __('Remove protection') : __('Protect') }}</x-secondary-button>
                        </div>
                    @endif

                    @if ($collection->system_key === null)
                        <livewire:collections.form-link :collection-id="$collection->id" :wire:key="'form-link-'.$collection->id" />
                    @endif

                    @unless ($collection->isTasks())
                        <div class="rounded-md bg-emerald-50 p-3 text-sm dark:bg-emerald-900/30">
                            @if ($collection->public_token)
                                <p class="text-gray-700 dark:text-gray-300">🔗 {{ __('Anyone with this link can view the entries (read-only, without private entries, comments and files).') }}</p>
                                <div class="mt-2 flex flex-wrap items-center gap-2" x-data="{ copied: false }">
                                    <x-text-input readonly value="{{ route('collections.public', $collection->public_token) }}" class="block min-w-0 flex-1 text-sm" aria-label="{{ __('Public link') }}" x-on:focus="$el.select()" />
                                    <x-secondary-button type="button" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from(route('collections.public', $collection->public_token)) }}).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"><span x-text="copied ? @js(__('Copied!')) : @js(__('Copy'))"></span></x-secondary-button>
                                    <button type="button" wire:click="revokeCollectionLink" wire:confirm="{{ __('Turn off the public link?') }}" class="text-red-600 underline dark:text-red-400">{{ __('Turn off link') }}</button>
                                </div>
                                <x-share-expiry :expires="$collection->public_expires_at" action="setCollectionLinkExpiry" class="mt-2" />
                            @else
                                <button type="button" wire:click="createCollectionLink" class="text-emerald-700 underline dark:text-emerald-300">🔗 {{ __('Share read-only via link') }}</button>
                            @endif
                        </div>
                    @endunless

                    <div>
                        <h3 class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Columns') }}</h3>
                        <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                            <li>
                                <button type="button" wire:click="openColumn('title')" class="flex w-full items-center gap-3 rounded-lg px-2 py-2.5 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                                    <span class="w-5 text-center text-gray-500 dark:text-gray-400">{!! \App\Support\Symbols::html($typeIcons[$titleColumn->type] ?? '🔤') !!}</span>
                                    <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100">{{ $collection->titleName() }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('First column') }}</span>
                                    <x-icon name="chevron-right" class="h-4 w-4 text-gray-400" />
                                </button>
                            </li>
                            @foreach ($properties as $property)
                                <li wire:key="property-{{ $property->id }}">
                                    <button type="button" wire:click="openColumn('{{ $property->id }}')" class="flex w-full items-center gap-3 rounded-lg px-2 py-2.5 text-start text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                                        <span class="w-5 text-center text-gray-500 dark:text-gray-400">{!! \App\Support\Symbols::html($typeIcons[$property->type] ?? '') !!}</span>
                                        <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100">{{ $property->name }}@if ($property->required)<span class="text-red-600" title="{{ __('Required field') }}"> *</span>@endif</span>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $propertyTypes[$property->type] ?? $property->type }}</span>
                                        <x-icon name="chevron-right" class="h-4 w-4 text-gray-400" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        <button type="button" wire:click="openColumn('new')" class="mt-2 rounded-lg px-2 py-2 text-sm font-medium text-indigo-600 hover:bg-gray-50 dark:text-indigo-400 dark:hover:bg-gray-700">＋ {{ __('New column') }}</button>
                    </div>
                </section>
            @endif
