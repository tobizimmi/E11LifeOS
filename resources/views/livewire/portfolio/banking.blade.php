<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Livewire\Concerns\InteractsWithPortfolio;
use App\Models\BankConnection;
use App\Models\BankLink;
use App\Support\Banking\BankAlerts;
use App\Support\Banking\BankLinkSync;
use App\Support\Banking\BankSync;
use App\Support\Security\UrlGuard;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;
    use InteractsWithPortfolio;

    public bool $showForm = false;

    public ?int $editingId = null;

    /**
     * @var array<string, mixed>
     */
    public array $form = [];

    /** Connection and operation waiting for the PIN. */
    public ?int $pinFor = null;

    public string $pinOperation = '';

    public string $pin = '';

    /** Connection waiting for a TAN or app confirmation. */
    public ?int $tanFor = null;

    public string $tan = '';

    public bool $decoupled = false;

    public string $challenge = '';

    /**
     * Push settings after a sync (see BankAlerts).
     *
     * @var array{salary: bool, large_debit: string, low_balance: string, forecast: bool}
     */
    public array $alerts = [];

    /** PSD2 connect panel (Enable Banking) */
    public bool $showConnect = false;

    public string $bankSearch = '';

    public function mount(): void
    {
        $this->resolveHousehold();
        $settings = BankAlerts::settings(Auth::user());
        $this->alerts = [
            'salary' => $settings['salary'],
            'large_debit' => $settings['large_debit'] !== null ? (string) (float) $settings['large_debit'] : '',
            'low_balance' => $settings['low_balance'] !== null ? (string) (float) $settings['low_balance'] : '',
            'forecast' => $settings['forecast'],
        ];
    }

    public function saveAlerts(): void
    {
        $this->alerts['large_debit'] = str_replace(',', '.', trim((string) $this->alerts['large_debit']));
        $this->alerts['low_balance'] = str_replace(',', '.', trim((string) $this->alerts['low_balance']));
        $data = $this->validate([
            'alerts.salary' => ['boolean'],
            'alerts.forecast' => ['boolean'],
            'alerts.large_debit' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'alerts.low_balance' => ['nullable', 'numeric', 'min:-1000000', 'max:1000000'],
        ], attributes: ['alerts.large_debit' => __('Large debit from'), 'alerts.low_balance' => __('Balance below')])['alerts'];

        $user = Auth::user();
        $user->update(['bank_alerts' => [
            'salary' => (bool) $data['salary'],
            'forecast' => (bool) $data['forecast'],
            'large_debit' => $data['large_debit'] !== '' && $data['large_debit'] !== null ? (float) $data['large_debit'] : null,
            'low_balance' => $data['low_balance'] !== '' && $data['low_balance'] !== null ? (float) $data['low_balance'] : null,
        ] + array_diff_key($user->bank_alerts ?? [], BankAlerts::DEFAULTS)]);
        $this->dispatch('toast', message: __('Saved.'));
    }

    private function connections()
    {
        return BankConnection::where('user_id', $this->currentUser()->id);
    }

    private function findConnection(int $connectionId): BankConnection
    {
        return $this->connections()->find($connectionId) ?? abort(404);
    }

    public function newConnection(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->form = ['bank' => 'dkb', 'bank_name' => 'DKB', 'blz' => BankSync::BANKS['dkb']['blz'], 'fints_url' => BankSync::BANKS['dkb']['url'], 'login_name' => '', 'pin' => '', 'save_pin' => false, 'portfolio_id' => '', 'auto_sync' => false];
        $this->showForm = true;
    }

    public function editConnection(int $connectionId): void
    {
        $connection = $this->findConnection($connectionId);
        $this->resetValidation();
        $this->editingId = $connection->id;
        $this->form = ['bank' => $connection->bank, 'bank_name' => $connection->bank_name, 'blz' => $connection->blz, 'fints_url' => $connection->fints_url, 'login_name' => $connection->login_name, 'pin' => '', 'save_pin' => $connection->pin !== null, 'portfolio_id' => (string) $connection->portfolio_id, 'auto_sync' => $connection->auto_sync];
        $this->showForm = true;
    }

    public function updatedFormBank(string $bank): void
    {
        $preset = BankSync::BANKS[$bank] ?? BankSync::BANKS['custom'];
        $this->form['bank_name'] = $preset['name'];
        $this->form['blz'] = $preset['blz'];
        $this->form['fints_url'] = $preset['url'];
    }

    public function closeForm(): void
    {
        $this->form['pin'] = '';
        $this->showForm = false;
    }

    public function saveConnection(): void
    {
        try {
            $data = $this->validate([
                'form.bank' => ['required', 'in:'.implode(',', array_keys(BankSync::BANKS))],
                'form.bank_name' => ['required', 'string', 'max:100'],
                'form.blz' => ['required', 'digits:8'],
                'form.fints_url' => ['required', 'url:https', 'max:255', fn ($attribute, $value, $fail) => UrlGuard::isPublicHost((string) parse_url((string) $value, PHP_URL_HOST)) ? null : $fail(__('This FinTS address is not allowed.'))],
                'form.login_name' => ['required', 'string', 'max:150'],
                'form.pin' => ['nullable', 'string', 'max:64'],
                'form.save_pin' => ['boolean'],
                'form.portfolio_id' => ['nullable', 'integer'],
                'form.auto_sync' => ['boolean'],
            ], attributes: ['form.blz' => __('Bank code (BLZ)'), 'form.fints_url' => __('FinTS URL'), 'form.login_name' => __('Access ID')])['form'];

            $connection = $this->editingId ? $this->findConnection($this->editingId) : new BankConnection(['user_id' => $this->currentUser()->id, 'household_id' => $this->householdId]);
            $portfolioId = $data['portfolio_id'] && $this->portfolios()->whereKey($data['portfolio_id'])->exists() ? (int) $data['portfolio_id'] : null;

            $connection->fill([
                'bank' => $data['bank'],
                'bank_name' => $data['bank_name'],
                'blz' => $data['blz'],
                'fints_url' => $data['fints_url'],
                'login_name' => $data['login_name'],
                'tan_mode' => BankSync::BANKS[$data['bank']]['tan_mode'],
                'portfolio_id' => $portfolioId,
            ]);

            // The PIN is only kept when the user allows it; automatic sync needs it.
            if (! $data['save_pin']) {
                $connection->pin = null;
            } elseif (filled($data['pin'])) {
                $connection->pin = $data['pin'];
            }

            $connection->auto_sync = $data['auto_sync'] && $connection->pin !== null;
            $connection->save();
            $this->showForm = false;
        } finally {
            // Runs on a validation failure too (e.g. a FinTS URL the new SSRF guard rejects):
            // the plain-text PIN must not linger in the Livewire snapshot either way.
            $this->form['pin'] = '';
        }
    }

    public function deleteConnection(int $connectionId): void
    {
        $this->findConnection($connectionId)->delete();
        $this->form['pin'] = '';
        $this->showForm = false;
    }

    /**
     * "depot", "statement", "accounts" or "test"; asks for the PIN when it is not saved.
     */
    public function sync(int $connectionId, string $operation, BankSync $sync): void
    {
        abort_unless(in_array($operation, ['depot', 'statement', 'accounts', 'test'], true), 422);
        $connection = $this->findConnection($connectionId);

        if (! $connection->pin && $this->pinFor !== $connection->id) {
            $this->pinFor = $connection->id;
            $this->pinOperation = $operation;
            $this->reset('pin');

            return;
        }

        $this->handle($connection, fn () => $sync->run($connection, $operation, $this->pin ?: null));
        $this->reset('pinFor', 'pinOperation', 'pin');
    }

    /**
     * Switches fetching bookings ("use_bookings") or holdings ("use_holdings") of one account on or off.
     */
    public function toggleAccount(int $connectionId, string $number, string $field): void
    {
        abort_unless(in_array($field, ['use_bookings', 'use_holdings'], true), 422);
        $connection = $this->findConnection($connectionId);
        $accounts = $connection->accounts ?? [];
        $index = collect($accounts)->search(fn (array $account) => (string) $account['number'] === $number);
        abort_if($index === false, 404);

        $accounts[$index][$field] = ! ($accounts[$index][$field] ?? true);
        $connection->update(['accounts' => $accounts]);
    }

    /**
     * Links a depot account to its own portfolio; empty uses the connection's portfolio.
     */
    public function setAccountPortfolio(int $connectionId, string $number, string $portfolioId): void
    {
        $connection = $this->findConnection($connectionId);
        $accounts = $connection->accounts ?? [];
        $index = collect($accounts)->search(fn (array $account) => (string) $account['number'] === $number);
        abort_if($index === false, 404);

        $accounts[$index]['portfolio_id'] = $portfolioId !== '' && $this->portfolios()->whereKey($portfolioId)->exists() ? (int) $portfolioId : null;
        $connection->update(['accounts' => $accounts]);
    }

    public function submitPin(BankSync $sync): void
    {
        $this->validate(['pin' => ['required', 'string', 'max:64']], attributes: ['pin' => __('PIN')]);
        $this->sync((int) $this->pinFor, $this->pinOperation, $sync);
    }

    public function cancelPrompt(): void
    {
        $this->reset('pinFor', 'pinOperation', 'pin', 'tanFor', 'tan', 'decoupled', 'challenge');
    }

    public function submitTan(BankSync $sync): void
    {
        $this->validate(['tan' => ['required', 'string', 'max:32']], attributes: ['tan' => __('TAN')]);
        $connection = $this->findConnection((int) $this->tanFor);
        $this->handle($connection, fn () => $sync->submitTan($connection, trim($this->tan)));
    }

    public function checkDecoupled(BankSync $sync): void
    {
        if (! $this->tanFor || ! $this->decoupled) {
            return;
        }

        $connection = $this->findConnection($this->tanFor);
        $this->handle($connection, fn () => $sync->checkDecoupled($connection) ?? ['status' => 'waiting']);
    }

    public function applyToPortfolio(int $connectionId, string $mode, BankSync $sync): void
    {
        $mode = $mode === 'replace' ? 'replace' : 'add';
        $connection = $this->findConnection($connectionId);

        try {
            $count = $sync->applyToPortfolio($connection, $mode);
        } catch (RuntimeException $exception) {
            $this->addError('sync', $exception->getMessage());

            return;
        }

        // Jump straight into the portfolio so the member can check the holdings (and any that are
        // marked ⚠ for a missing or to-be-checked purchase price) right away.
        session()->flash('portfolioReconciled', trans_choice(
            ':count position adopted from the bank. Check the holdings marked with ⚠ and enter their purchase price.|:count positions adopted from the bank. Check the holdings marked with ⚠ and enter their purchase price.',
            $count,
        ));
        $this->redirect(route('portfolio.index', ['depot' => $connection->portfolio_id ?: 0]), navigate: true);
    }

    /**
     * @param  callable(): array<string, mixed>  $call
     */
    private function handle(BankConnection $connection, callable $call): void
    {
        $this->resetErrorBag('sync');

        try {
            $result = $call();
        } catch (RuntimeException $exception) {
            $this->reset('tanFor', 'tan', 'decoupled', 'challenge');
            $this->addError('sync', $exception->getMessage());

            return;
        }

        if ($result['status'] === 'waiting') {
            return;
        }

        if ($result['status'] === 'tan_required') {
            $this->tanFor = $connection->id;
            $this->decoupled = (bool) $result['decoupled'];
            $this->challenge = (string) $result['challenge'];
            $this->reset('tan');

            return;
        }

        $this->reset('tanFor', 'tan', 'decoupled', 'challenge');
        $this->dispatch('toast', message: $result['message']);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<BankLink>
     */
    private function bankLinks()
    {
        return BankLink::where('user_id', $this->currentUser()->id);
    }

    public function syncBankLink(int $linkId, BankLinkSync $sync): void
    {
        $link = $this->bankLinks()->findOrFail($linkId);

        try {
            $result = $sync->sync($link);
            $this->dispatch('toast', message: trim(
                trans_choice(':count new booking imported into Finances.|:count new bookings imported into Finances.', $result['imported'])
            ));
        } catch (\Throwable $exception) {
            // Log it so the real reason shows under Admin › System instead of being swallowed.
            report($exception);

            // PSD2 lets a bank be queried only a few times per day without a fresh login (429).
            $rateLimited = $exception instanceof \Illuminate\Http\Client\RequestException
                && $exception->response->status() === 429;

            $this->dispatch('toast', message: $rateLimited
                ? __('The bank\'s daily access limit is reached. Please try again tomorrow (the bank limits how often it can be queried without a new login).')
                : __('The bank sync failed: :reason', ['reason' => $this->syncFailureReason($exception)]));
        }
    }

    /**
     * A short, human-readable reason for a failed bank-link sync – the provider's error body when
     * there is one (e.g. an expired consent or a 401), so the user sees why instead of a generic hint.
     */
    private function syncFailureReason(\Throwable $exception): string
    {
        if ($exception instanceof \Illuminate\Http\Client\RequestException) {
            $body = $exception->response->json();
            $detail = is_array($body) ? ($body['message'] ?? $body['error'] ?? $body['detail'] ?? null) : null;
            $reason = is_string($detail) && $detail !== '' ? $detail : \Illuminate\Support\Str::limit($exception->response->body(), 160);

            return trim($reason) !== '' ? trim($reason) : __('the bank could not be reached. Please try again later or reconnect.');
        }

        return \Illuminate\Support\Str::limit($exception->getMessage(), 160) ?: __('the bank could not be reached. Please try again later or reconnect.');
    }

    public function toggleBankLinkAutoSync(int $linkId): void
    {
        $link = $this->bankLinks()->findOrFail($linkId);
        $link->update(['auto_sync' => ! $link->auto_sync]);
    }

    public function deleteBankLink(int $linkId): void
    {
        $this->bankLinks()->findOrFail($linkId)->delete();
    }

    public function with(BankSync $sync, \App\Support\Banking\EnableBankingClient $enableBanking): array
    {
        $connections = $this->connections()->with(['portfolio', 'depotPositions'])->orderBy('bank_name')->get();

        $enablebankingInstitutions = [];
        $enablebankingError = null;
        $enablebankingCount = 0;
        $search = trim(mb_strtolower($this->bankSearch));
        $needle = (string) preg_replace('/[^a-z0-9]/', '', $search);

        if ($this->showConnect && $enableBanking->configured()) {
            try {
                $allInstitutions = collect($enableBanking->institutions('DE'));
                $enablebankingCount = $allInstitutions->count();

                // Match the typed text against the name and the BIC, ignoring punctuation/spacing, so
                // "ing", "ING-DiBa" and "ingdiba" all find the same bank.
                $enablebankingInstitutions = $allInstitutions
                    ->when($search !== '', fn ($banks) => $banks->filter(function (array $bank) use ($search, $needle) {
                        $normalised = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($bank['name'].' '.($bank['bic'] ?? '')));

                        return str_contains(mb_strtolower($bank['name']), $search) || ($needle !== '' && str_contains($normalised, $needle));
                    }))
                    ->take(60)
                    ->values()
                    ->all();
            } catch (\Throwable $exception) {
                report($exception);
                $enablebankingError = __('The bank list could not be loaded. Please check the Enable Banking access data in the server settings and try again.');
            }
        }

        return [
            'connections' => $connections,
            'enablebankingError' => $enablebankingError,
            'comparisons' => $connections->filter(fn (BankConnection $connection) => $connection->depotPositions->isNotEmpty())
                ->mapWithKeys(fn (BankConnection $connection) => [$connection->id => $sync->compare($connection)]),
            'portfolioList' => $this->portfolios()->orderBy('id')->get(),
            'banks' => BankSync::BANKS,
            'productConfigured' => filled(config('services.fints.product_id')),
            'bankLinks' => $this->bankLinks()->orderBy('institution_name')->get(),
            'enablebankingConfigured' => $enableBanking->configured(),
            'enablebankingInstitutions' => $enablebankingInstitutions,
            'enablebankingCount' => $enablebankingCount,
        ];
    }
}; ?>

@php
    $quantity = fn ($value) => rtrim(rtrim(number_format((float) $value, 6, ',', '.'), '0'), ',');
    $accountTypes = ['giro' => ['💳', __('Current account')], 'savings' => ['🐷', __('Savings account')], 'depot' => ['📈', __('Securities account')], 'loan' => ['🏠', __('Loan')], 'credit_card' => ['💳', __('Credit card')], 'building_savings' => ['🧱', __('Building savings')], 'insurance' => ['🛡️', __('Insurance')], 'other' => ['🏦', __('Account')]];
    $maskedIban = fn (?string $iban) => $iban ? substr($iban, 0, 4).' •••• '.substr($iban, -4) : null;
    $statusClasses = ['success' => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200', 'error' => 'bg-red-50 text-red-800 dark:bg-red-900/40 dark:text-red-200', 'tan_required' => 'bg-amber-50 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'];
@endphp

<div>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Portfolio') }}</h2>
            <span class="text-xs text-gray-500 dark:text-gray-400">🔒 {{ __('Only you can see your portfolios.') }}</span>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
            @include('portfolio.partials.nav', ['active' => 'portfolio.banking'])

            @if (session('bankLinkStatus'))
                <div class="rounded-2xl px-4 py-3 text-sm {{ session('bankLinkStatusType') === 'error' ? 'bg-red-50 text-red-800 dark:bg-red-900/40 dark:text-red-200' : 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' }}">{{ session('bankLinkStatus') }}</div>
            @endif

            @if ($enablebankingConfigured || $bankLinks->isNotEmpty())
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">🔗 {{ __('Connect bank (without FinTS)') }}</h3>
                            <p class="mt-1 max-w-2xl text-sm text-gray-600 dark:text-gray-400">{{ __('Connect your bank securely via the official PSD2 interface – also for banks that dropped FinTS. You confirm once at your bank; balances and bookings then land in Finances. Note: this covers payment accounts, not securities depots.') }}</p>
                        </div>
                        @if ($enablebankingConfigured)
                            <x-primary-button type="button" wire:click="$toggle('showConnect')">＋ {{ __('Connect bank') }}</x-primary-button>
                        @endif
                    </div>

                    @if ($showConnect)
                        <div class="mt-4 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
                            <input type="text" wire:model.live.debounce.400ms="bankSearch" class="block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" placeholder="{{ __('Search your bank (e.g. Sparkasse Köln, N26, DKB) …') }}" aria-label="{{ __('Search bank') }}">

                            @if ($enablebankingConfigured && ! $enablebankingError)
                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                    {{ trans_choice(':count bank available via Enable Banking.|:count banks available via Enable Banking.', $enablebankingCount) }}
                                    @if ($enablebankingCount > 0 && $enablebankingCount < 20)
                                        — {{ __('That looks like the test list. If real banks (e.g. ING) are missing, the Enable Banking application is probably not yet activated for production in the Enable Banking control panel.') }}
                                    @endif
                                </p>
                            @endif

                            @if ($enablebankingConfigured)
                                @if ($enablebankingError)
                                    <div class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-900/40 dark:text-red-200">⚠️ {{ $enablebankingError }}</div>
                                @endif
                                <div class="mt-2 grid max-h-80 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3">
                                    @forelse ($enablebankingInstitutions as $bank)
                                        <a href="{{ route('portfolio.banking.link.connect', ['provider' => 'enablebanking', 'institution' => $bank['id']]) }}" wire:key="eb-{{ $bank['id'] }}" class="flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-gray-800 ring-1 ring-gray-200 transition hover:ring-indigo-300 active:scale-[0.99] dark:bg-gray-800 dark:text-gray-100 dark:ring-gray-700">
                                            @if (! empty($bank['logo']))<img src="{{ $bank['logo'] }}" alt="" class="h-6 w-6 rounded object-contain">@else<span class="flex h-6 w-6 items-center justify-center rounded bg-gray-100 text-xs dark:bg-gray-700">🏦</span>@endif
                                            <span class="truncate">{{ $bank['name'] }}</span>
                                        </a>
                                    @empty
                                        <p class="col-span-full py-4 text-center text-sm text-gray-500 dark:text-gray-400">{{ $bankSearch === '' ? __('Start typing to find your bank.') : __('No bank found.') }}</p>
                                    @endforelse
                                </div>
                            @endif
                        </div>
                    @endif

                    @if ($bankLinks->isNotEmpty())
                        <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($bankLinks as $link)
                                <li wire:key="link-{{ $link->id }}" class="flex flex-wrap items-center gap-3 py-3 text-sm">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $link->institution_name }}</span>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">
                                            @if ($link->isExpired())
                                                <span class="text-red-600 dark:text-red-400">{{ __('Expired – please reconnect') }}</span>
                                            @elseif ($link->status === 'linked')
                                                {{ __('Active') }}@if ($link->last_synced_at) · {{ __('last sync :date', ['date' => $link->last_synced_at->format('d.m.Y H:i')]) }}@endif@if ($link->consent_expires_at) · {{ __('valid until :date', ['date' => $link->consent_expires_at->format('d.m.Y')]) }}@endif
                                            @elseif ($link->status === 'error')
                                                <span class="text-red-600 dark:text-red-400">{{ $link->sync_message ?: __('The bank did not confirm the connection.') }}</span>
                                            @else
                                                {{ __('Waiting for confirmation at the bank – not finished yet.') }}
                                            @endif
                                            · {{ $link->provider === 'enablebanking' ? 'Enable Banking' : 'GoCardless' }}
                                        </span>
                                    </span>
                                    @if ($link->status === 'linked')
                                        <button type="button" wire:click="syncBankLink({{ $link->id }})" wire:loading.attr="disabled" wire:target="syncBankLink" class="rounded-lg px-3 py-1.5 text-xs text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">💶 {{ __('Sync now') }}</button>
                                        <label class="flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300"><input type="checkbox" @checked($link->auto_sync) wire:click="toggleBankLinkAutoSync({{ $link->id }})" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Daily') }}</label>
                                    @else
                                        <a href="{{ route('portfolio.banking.link.connect', ['provider' => $link->provider, 'institution' => $link->institution_id]) }}" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700">↻ {{ __('Reconnect') }}</a>
                                    @endif
                                    <button type="button" wire:click="deleteBankLink({{ $link->id }})" wire:confirm="{{ __('Remove this bank connection?') }}" class="rounded-sm p-1 text-gray-500 dark:text-gray-400 hover:bg-gray-100 hover:text-red-600 dark:hover:bg-gray-700" aria-label="{{ __('Delete') }}"><x-icon name="x-mark" class="h-4 w-4" stroke-width="2" /></button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Bank sync (FinTS)') }}</h3>
                        <p class="mt-1 max-w-2xl text-sm text-gray-600 dark:text-gray-400">{{ __('Fetch your securities account holdings and account bookings directly from your bank. Holdings are compared with a portfolio, bookings land in Finances. Confirm with a TAN or in your banking app.') }}</p>
                    </div>
                    <x-primary-button type="button" wire:click="newConnection">＋ {{ __('Bank connection') }}</x-primary-button>
                </div>
                @unless ($productConfigured)
                    <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('Most banks require a registered FinTS product ID (FINTS_PRODUCT_ID). Without it the bank may answer with error 9078.') }}</p>
                @endunless
                <x-input-error :messages="$errors->get('sync')" class="mt-3" />
            </section>

            @if ($pinFor)
                <form wire:submit="submitPin" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white p-5 shadow-xs ring-2 ring-indigo-200 dark:bg-gray-800 dark:ring-indigo-800">
                    <div>
                        <x-input-label for="bank-pin" :value="__('PIN for :bank', ['bank' => $connections->firstWhere('id', $pinFor)?->bank_name])" />
                        <x-text-input id="bank-pin" type="password" wire:model="pin" class="mt-1 block w-56" autocomplete="off" autofocus />
                        <x-input-error :messages="$errors->get('pin')" class="mt-1" />
                    </div>
                    <x-primary-button wire:loading.attr="disabled">{{ __('Connect') }}</x-primary-button>
                    <button type="button" wire:click="cancelPrompt" class="rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
                    <p class="w-full text-xs text-gray-500 dark:text-gray-400">{{ __('The PIN is only used for this connection and not saved.') }}</p>
                </form>
            @endif

            @if ($tanFor)
                <section class="rounded-2xl bg-white p-5 shadow-xs ring-2 ring-amber-200 dark:bg-gray-800 dark:ring-amber-800" @if ($decoupled) wire:poll.5s="checkDecoupled" @endif>
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🔐 {{ $decoupled ? __('Confirm in your banking app') : __('Enter TAN') }}</h3>
                    <p class="mt-1 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $challenge }}</p>
                    @if ($decoupled)
                        <p class="mt-3 flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400"><span class="inline-block h-2 w-2 animate-pulse rounded-full bg-amber-500"></span>{{ __('Waiting for your confirmation …') }}</p>
                        <div class="mt-3 flex gap-2">
                            <x-primary-button type="button" wire:click="checkDecoupled">{{ __('I have confirmed') }}</x-primary-button>
                            <button type="button" wire:click="cancelPrompt" class="rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
                        </div>
                    @else
                        <form wire:submit="submitTan" class="mt-3 flex flex-wrap items-end gap-2">
                            <x-text-input wire:model="tan" inputmode="numeric" autocomplete="one-time-code" class="block w-40" :placeholder="__('TAN')" aria-label="{{ __('TAN') }}" autofocus />
                            <x-primary-button wire:loading.attr="disabled">{{ __('Confirm') }}</x-primary-button>
                            <button type="button" wire:click="cancelPrompt" class="rounded-lg px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700">{{ __('Cancel') }}</button>
                            <x-input-error :messages="$errors->get('tan')" class="w-full" />
                        </form>
                    @endif
                </section>
            @endif

            @if ($connections->isEmpty())
                <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800">
                    <p class="text-4xl" aria-hidden="true">🏦</p>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('No bank connection yet. Trade Republic does not offer FinTS – please use its CSV export in the import.') }}</p>
                </div>
            @endif

            @foreach ($connections as $connection)
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800" wire:key="connection-{{ $connection->id }}">
                    <div class="flex flex-wrap items-start gap-3">
                        <div class="min-w-0 flex-1">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">🏦 {{ $connection->bank_name }}</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $connection->login_name }} · BLZ {{ $connection->blz }}
                                @if ($connection->portfolio) · {{ __('Portfolio: :name', ['name' => $connection->portfolio->name]) }} @endif
                                @if ($connection->auto_sync) · {{ __('synced automatically') }} @endif
                                @if ($connection->last_synced_at) · {{ __('last :time', ['time' => $connection->last_synced_at->diffForHumans()]) }} @endif
                            </p>
                            @if ($connection->sync_message)
                                <p class="mt-2 inline-block rounded-lg px-2 py-1 text-xs {{ $statusClasses[$connection->sync_status] ?? 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' }}">{{ $connection->sync_message }}</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="sync({{ $connection->id }}, 'depot')" wire:loading.attr="disabled" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700">📈 {{ __('Fetch holdings') }}</button>
                            <button type="button" wire:click="sync({{ $connection->id }}, 'statement')" wire:loading.attr="disabled" class="rounded-lg px-3 py-1.5 text-sm text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">💶 {{ __('Fetch bookings') }}</button>
                            <button type="button" wire:click="editConnection({{ $connection->id }})" class="rounded-lg px-2 py-1.5 text-sm text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="{{ __('Edit') }}"><x-icon name="pencil" class="h-5 w-5" /></button>
                        </div>
                    </div>
                    <p wire:loading wire:target="sync" class="mt-2 text-xs text-gray-500">{{ __('Connecting to the bank …') }}</p>

                    <div class="mt-4 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ __('Accounts at this bank') }}</h4>
                            <button type="button" wire:click="sync({{ $connection->id }}, 'accounts')" wire:loading.attr="disabled" class="rounded-lg px-2.5 py-1 text-xs text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50 dark:text-indigo-300 dark:ring-indigo-800 dark:hover:bg-gray-700">🔎 {{ $connection->accounts ? __('Refresh accounts') : __('Fetch accounts') }}</button>
                        </div>
                        @if ($connection->accounts)
                            <ul class="mt-2 divide-y divide-gray-200 dark:divide-gray-700">
                                @foreach ($connection->accounts as $account)
                                    @php($type = $accountTypes[$account['type']] ?? $accountTypes['other'])
                                    <li class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2" wire:key="account-{{ $connection->id }}-{{ $account['number'] }}">
                                        <div class="min-w-0 basis-full sm:basis-0 sm:flex-1">
                                            <p class="text-sm text-gray-900 dark:text-gray-100"><span aria-hidden="true">{{ $type[0] }}</span> {{ $account['product'] ?: $type[1] }} <span class="ms-1 rounded-sm bg-white px-1.5 py-0.5 text-xs text-gray-600 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">{{ $type[1] }}</span></p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $maskedIban($account['iban']) ?? __('Account no. :number', ['number' => $account['number']]) }}@if ($account['owner']) · {{ $account['owner'] }}@endif</p>
                                        </div>
                                        @if (($account['balance'] ?? null) !== null)
                                            <p class="me-auto text-sm font-medium tabular-nums sm:me-0 sm:text-end {{ $account['balance'] < 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-900 dark:text-gray-100' }}">{{ number_format($account['balance'], 2, ',', '.') }} {{ $account['currency'] ?? 'EUR' }}<span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('as of :date', ['date' => \Illuminate\Support\Carbon::parse($account['balance_on'])->format('d.m.Y')]) }}</span></p>
                                        @endif
                                        @if ($account['bookings'])
                                            <label class="flex items-center gap-1.5 text-xs text-gray-700 dark:text-gray-300"><input type="checkbox" class="rounded-sm border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900" @checked($account['use_bookings'] ?? true) wire:click="toggleAccount({{ $connection->id }}, '{{ $account['number'] }}', 'use_bookings')"> 💶 {{ __('Fetch bookings') }}</label>
                                        @endif
                                        @if ($account['holdings'])
                                            <label class="flex items-center gap-1.5 text-xs text-gray-700 dark:text-gray-300"><input type="checkbox" class="rounded-sm border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900" @checked($account['use_holdings'] ?? true) wire:click="toggleAccount({{ $connection->id }}, '{{ $account['number'] }}', 'use_holdings')"> 📈 {{ __('Fetch holdings') }}</label>
                                        @endif
                                        @if ($account['holdings'] && $portfolioList->isNotEmpty())
                                            <label class="flex w-full min-w-0 items-center gap-2 text-xs text-gray-600 dark:text-gray-400 sm:w-auto">{{ __('Compare with') }}
                                                <select wire:change="setAccountPortfolio({{ $connection->id }}, '{{ $account['number'] }}', $event.target.value)" class="min-w-0 flex-1 rounded-lg border-gray-300 py-1 text-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 sm:flex-none">
                                                    <option value="">{{ $connection->portfolio ? __('Connection default (:name)', ['name' => $connection->portfolio->name]) : __('No portfolio') }}</option>
                                                    @foreach ($portfolioList as $portfolio)
                                                        <option value="{{ $portfolio->id }}" @selected(($account['portfolio_id'] ?? null) === $portfolio->id)>{{ $portfolio->name }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Fetch the accounts once to see whether the bank reports a current account, a securities account or more for this login – and choose which ones are fetched.') }}</p>
                        @endif
                    </div>

                    @if (isset($comparisons[$connection->id]))
                        <div class="mt-4 overflow-x-auto">
                            <table class="w-full min-w-[36rem] text-sm">
                                <thead class="text-left text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="py-1.5 pe-3 font-medium">{{ __('Security') }}</th>
                                        <th class="py-1.5 pe-3 text-end font-medium">{{ __('At the bank') }}</th>
                                        <th class="py-1.5 pe-3 text-end font-medium">{{ __('In the portfolio') }}</th>
                                        <th class="py-1.5 text-end font-medium">{{ __('Value') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    @php($depotAccounts = collect($comparisons[$connection->id])->pluck('position.account_number')->unique())
                                    @foreach ($comparisons[$connection->id] as $row)
                                        @if ($depotAccounts->count() > 1 && ($loop->first || $comparisons[$connection->id][$loop->index - 1]['position']->account_number !== $row['position']->account_number))
                                            @php($depotAccount = collect($connection->accounts ?? [])->firstWhere('number', $row['position']->account_number))
                                            <tr><td colspan="4" class="pt-3 pb-1 text-xs font-medium text-gray-600 dark:text-gray-300">📈 {{ ($depotAccount['product'] ?? null) ?: __('Securities account') }} · {{ __('Account no. :number', ['number' => $row['position']->account_number ?? '—']) }}{{ $row['portfolio_id'] && $portfolioList->firstWhere('id', $row['portfolio_id']) ? ' → '.$portfolioList->firstWhere('id', $row['portfolio_id'])->name : '' }}</td></tr>
                                        @endif
                                        <tr>
                                            <td class="max-w-[16rem] py-1.5 pe-3"><span class="block truncate text-gray-900 dark:text-gray-100">{{ $row['position']->name }}</span><span class="text-xs text-gray-500">{{ $row['position']->isin }}{{ $row['symbol'] ? ' · '.$row['symbol'] : '' }}</span></td>
                                            <td class="py-1.5 pe-3 text-end tabular-nums">{{ $quantity($row['position']->quantity) }}</td>
                                            <td class="py-1.5 pe-3 text-end tabular-nums {{ abs($row['difference']) > 0.000001 ? 'text-amber-700 dark:text-amber-400' : 'text-gray-600 dark:text-gray-300' }}">{{ $row['portfolio_id'] ? $quantity($row['portfolio_quantity']) : '—' }}</td>
                                            <td class="py-1.5 text-end tabular-nums">{{ $row['position']->value !== null ? number_format($row['position']->value, 2, ',', '.').' '.$row['position']->currency : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @php($differing = collect($comparisons[$connection->id])->filter(fn ($row) => $row['portfolio_id'] && abs($row['difference']) > 0.000001 && $row['symbol']))
                        @php($linked = collect($comparisons[$connection->id])->filter(fn ($row) => $row['portfolio_id']))
                        @if ($linked->isNotEmpty())
                            @php($targets = $linked->pluck('portfolio_id')->unique())
                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                @if ($differing->isNotEmpty())
                                    <button type="button" wire:click="applyToPortfolio({{ $connection->id }}, 'add')" wire:confirm="{{ __('Book transfers so that the portfolio matches the bank?') }}" class="rounded-lg px-3 py-1.5 text-sm text-amber-800 ring-1 ring-amber-200 hover:bg-amber-50 dark:text-amber-200 dark:ring-amber-800 dark:hover:bg-gray-700">⇄ {{ $targets->count() === 1 ? __('Adjust quantities in :portfolio', ['portfolio' => $portfolioList->firstWhere('id', $targets->first())?->name]) : __('Adjust quantities in the linked portfolios') }}</button>
                                @endif
                                <button type="button" wire:click="applyToPortfolio({{ $connection->id }}, 'replace')" wire:confirm="{{ __('Replace the whole depot: adopt the bank\'s holdings and book out positions the bank no longer reports. Continue?') }}" class="rounded-lg px-3 py-1.5 text-sm text-red-800 ring-1 ring-red-200 hover:bg-red-50 dark:text-red-200 dark:ring-red-800 dark:hover:bg-gray-700">♻️ {{ __('Replace entire holdings with the bank\'s') }}</button>
                            </div>
                            <p class="mt-1.5 text-xs text-gray-500 dark:text-gray-400">{{ __('“Adjust” only changes quantities the bank reports. “Replace” also removes positions you hold that the bank no longer lists.') }}</p>
                        @endif
                    @endif
                </section>
            @endforeach

            @if ($connections->isNotEmpty())
                <section class="rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">🔔 {{ __('Notifications after the bank sync') }}</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('As push message and in the bell – for bookings of the last three days, e.g. with the daily automatic sync.') }}</p>
                    <form wire:submit="saveAlerts" class="mt-3 grid gap-3 sm:grid-cols-2">
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="alerts.salary" class="rounded-sm border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900"> 💼 {{ __('Salary received') }}</label>
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="alerts.forecast" class="rounded-sm border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900"> ⚠️ {{ __('Forecast goes below zero (30 days)') }}</label>
                        <label class="flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-300">💸 {{ __('Large debit from') }}
                            <input type="text" inputmode="decimal" wire:model="alerts.large_debit" placeholder="{{ __('off') }}" class="w-24 rounded-md border-gray-300 py-1 text-end text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"> €
                            <x-input-error :messages="$errors->get('alerts.large_debit')" class="w-full" />
                        </label>
                        <label class="flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-300">🔻 {{ __('Balance below') }}
                            <input type="text" inputmode="decimal" wire:model="alerts.low_balance" placeholder="{{ __('off') }}" class="w-24 rounded-md border-gray-300 py-1 text-end text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"> €
                            <x-input-error :messages="$errors->get('alerts.low_balance')" class="w-full" />
                        </label>
                        <div class="sm:col-span-2"><x-primary-button>{{ __('Save') }}</x-primary-button></div>
                    </form>
                </section>
            @endif
        </div>
    </div>

    @if ($showForm)
        <x-sheet close="closeForm" :label="$editingId ? __('Edit bank connection') : __('New bank connection')" wire:key="bank-form-{{ $editingId ?? 'new' }}">
            <x-slot:header><strong class="text-gray-800 dark:text-gray-100">🏦 {{ $editingId ? __('Edit bank connection') : __('New bank connection') }}</strong></x-slot:header>

            <form id="bank-form" wire:submit="saveConnection" class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-input-label for="bank-preset" :value="__('Bank')" />
                    <select id="bank-preset" wire:model.live="form.bank" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach ($banks as $key => $bank)
                            <option value="{{ $key }}">{{ $bank['name'] ?: __('Other bank') }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __($banks[$form['bank']]['hint'] ?? '') }}</p>
                </div>
                <div>
                    <x-input-label for="bank-name" :value="__('Name')" />
                    <x-text-input id="bank-name" wire:model="form.bank_name" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('form.bank_name')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="bank-blz" :value="__('Bank code (BLZ)')" />
                    <x-text-input id="bank-blz" wire:model="form.blz" inputmode="numeric" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('form.blz')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="bank-url" :value="__('FinTS URL')" />
                    <x-text-input id="bank-url" wire:model="form.fints_url" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('form.fints_url')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="bank-login" :value="__('Access ID')" />
                    <x-text-input id="bank-login" wire:model="form.login_name" class="mt-1 block w-full" autocomplete="off" />
                    <x-input-error :messages="$errors->get('form.login_name')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="bank-portfolio" :value="__('Compare holdings with portfolio')" />
                    <select id="bank-portfolio" wire:model="form.portfolio_id" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        <option value="">—</option>
                        @foreach ($portfolioList as $portfolio)
                            <option value="{{ $portfolio->id }}">{{ $portfolio->name }}</option>
                        @endforeach
                    </select>
                </div>
                <label class="flex items-start gap-2 text-sm sm:col-span-2">
                    <input type="checkbox" wire:model.live="form.save_pin" class="mt-0.5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">
                    <span>{{ __('Save PIN encrypted') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Needed for the automatic daily sync. Otherwise you enter the PIN each time.') }}</span></span>
                </label>
                @if ($form['save_pin'])
                    <div>
                        <x-input-label for="bank-save-pin" :value="__('PIN')" />
                        <x-text-input id="bank-save-pin" type="password" wire:model="form.pin" class="mt-1 block w-full" autocomplete="new-password" :placeholder="$editingId ? __('unchanged') : ''" />
                    </div>
                    <label class="flex items-center gap-2 pt-6 text-sm">
                        <input type="checkbox" wire:model="form.auto_sync" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900">{{ __('Sync automatically every morning') }}
                    </label>
                @endif
            </form>

            <x-slot:footer>
                <x-primary-button form="bank-form">{{ __('Save') }}</x-primary-button>
                @if ($editingId)
                    <button type="button" wire:click="deleteConnection({{ $editingId }})" wire:confirm="{{ __('Delete this bank connection? Imported bookings stay.') }}" class="ms-auto rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-700">{{ __('Delete') }}</button>
                @endif
            </x-slot:footer>
        </x-sheet>
    @endif
</div>
