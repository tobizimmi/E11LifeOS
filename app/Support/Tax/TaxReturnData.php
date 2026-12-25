<?php

namespace App\Support\Tax;

use App\Models\Portfolio;
use App\Models\PortfolioSetting;
use App\Models\PortfolioTransaction;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateRentPayment;
use App\Models\RealEstateTenant;
use App\Models\Security;
use App\Models\TaxReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WorkDay;
use App\Support\Addons;
use App\Support\Finance\TaxYear;
use App\Support\Portfolio\TaxReport;
use App\Support\RealEstate\RealEstatePlan;
use App\Support\RealEstate\RealEstateTax;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Collects the figures of a tax return from the whole app – marked bookings, properties, portfolio,
 * business, working time – and puts the member's own entries on top of them.
 */
class TaxReturnData
{
    private const UNION_WORDS = ['gewerkschaft', 'ver.di', 'verdi', 'ig metall', 'berufsverband', 'kammer', 'beamtenbund'];

    private const TRAINING_WORDS = ['fortbildung', 'weiterbildung', 'seminar', 'vhs', 'volkshochschule', 'udemy', 'learning', 'lehrgang'];

    /** @var array<string, array{value: float, source: string, url: ?string}> */
    private array $auto = [];

    /** @var array<int, RealEstate> */
    public array $properties = [];

    /** @var array<int, RealEstate> */
    public array $energyProperties = [];

    /** @var ?array<string, mixed> */
    public ?array $business;

    /** @var list<string> */
    public array $notes = [];

    private function __construct(public readonly TaxReturn $return, private readonly User $user)
    {
        $this->business = BusinessTax::for($user, $return->household_id, $return->year);
        $this->fromBookings();
        $this->fromProperties();
        $this->fromPortfolio();
        $this->fromWorkingTime();
        $this->fromChildren();

        if ($this->business && $this->business['profile']->legal_form !== 'company') {
            $this->set('g.profit', $this->business['personal_profit'], __('EÜR of :name', ['name' => $this->business['profile']->company_name]), route('business.report'), true);
        }
    }

    public static function for(TaxReturn $return): self
    {
        return new self($return, $return->user);
    }

    /**
     * All fields with the figure that counts, the collected one and where it comes from.
     *
     * @return array<string, array{section: string, label: string, type: string, line: string, code: string, pdf: string, group: string, hint: string, value: float, auto: ?float, source: string, url: ?string, own: bool}>
     */
    public function fields(): array
    {
        $list = fn (array $properties) => array_values(array_map(fn (RealEstate $property) => ['id' => $property->id, 'name' => $property->name], $properties));
        $entries = $this->return->entries ?? [];
        $fields = [];

        foreach (TaxReturnFields::all($this->return, $list($this->properties), $list($this->energyProperties), $this->business !== null && $this->business['profile']->legal_form !== 'company') as $key => $field) {
            $auto = $this->auto[$key] ?? null;
            $own = array_key_exists($key, $entries);
            $fields[$key] = $field + [
                'value' => $own ? (float) $entries[$key] : ($auto['value'] ?? 0.0),
                'auto' => $auto['value'] ?? null,
                'source' => $auto['source'] ?? '',
                'url' => $auto['url'] ?? null,
                'own' => $own,
            ];
        }

        return $fields;
    }

    private function set(string $key, float $value, string $source, ?string $url = null, bool $evenZero = false): void
    {
        if (abs($value) >= 0.005 || $evenZero) {
            $this->auto[$key] = ['value' => round($value, 2), 'source' => $source, 'url' => $url];
        }
    }

    private function fromBookings(): void
    {
        $bookings = TaxYear::bookings($this->user, $this->return->household_id, $this->return->year);
        $url = route('finance.index', ['tab' => 'tax', 'taxyear' => $this->return->year]);
        $sum = fn (Collection $rows): float => (float) $rows->sum(fn (Transaction $transaction) => TaxYear::relevantAmount($transaction));
        $contains = fn (Transaction $transaction, array $words): bool => str($transaction->counterparty.' '.$transaction->purpose)->lower()->contains($words);
        $add = function (string $key, Collection $rows) use ($sum, $url): void {
            if ($rows->isNotEmpty()) {
                $this->set($key, $sum($rows), trans_choice(':count booking|:count bookings', $rows->count()), $url);
            }
        };

        $by = $bookings->groupBy('tax_category');
        $of = fn (string $category): Collection => $by->get($category, collect());

        $union = $of('work')->filter(fn (Transaction $transaction) => $contains($transaction, self::UNION_WORDS));
        $training = $of('work')->diff($union)->filter(fn (Transaction $transaction) => $contains($transaction, self::TRAINING_WORDS));
        $add('n.union', $union);
        $add('n.training', $training);
        $add('n.other', $of('work')->diff($union)->diff($training));

        $disability = $of('insurance')->filter(fn (Transaction $transaction) => $contains($transaction, ['berufsunf', 'erwerbsunf', 'bu-vers']));
        $add('vor.disability', $disability);
        $add('vor.liability', $of('insurance')->diff($disability));

        $basicPension = $of('pension')->filter(fn (Transaction $transaction) => $contains($transaction, ['rürup', 'ruerup', 'basisrente', 'basis-rente']));
        $add('vor.basic_pension', $basicPension);

        if ($of('pension')->count() > $basicPension->count()) {
            $this->notes[] = __('Some pension bookings are neither Rürup nor basic pension. Riester contributions belong in Anlage AV, voluntary contributions to the statutory pension in line 6 of Anlage Vorsorgeaufwand – please enter them there yourself.');
        }

        $add('sa.church_paid', $of('church_tax'));
        $add('sa.donations', $of('donations'));
        $add('agb.medical', $of('medical'));
        $add('haa.services', $of('household_services'));
        $craftsmen = $of('craftsman');

        if ($craftsmen->isNotEmpty()) {
            $this->set('haa.craft_invoice', (float) $craftsmen->sum(fn (Transaction $transaction) => max(0, -$transaction->amount)), trans_choice(':count booking|:count bookings', $craftsmen->count()), $url);
            $add('haa.craft_labour', $craftsmen);

            if ($craftsmen->contains(fn (Transaction $transaction) => $transaction->tax_amount === null)) {
                $this->notes[] = __('For some craftsman invoices the labour share is missing, so the whole amount is counted. Only labour, machine and travel costs are allowed – please add the share to the booking.');
            }
        }

        $children = count($this->return->children());

        if ($children > 0 && $of('childcare')->isNotEmpty()) {
            foreach (range(1, $children) as $number) {
                $this->set('kind.'.$number.'.care', $sum($of('childcare')) / $children, $children > 1 ? __('Bookings, divided equally among the children') : __('Bookings'), $url);
            }
        } elseif ($of('childcare')->isNotEmpty()) {
            $this->notes[] = __('There are childcare bookings, but no child is entered. Add your children under “Personal data”.');
        }
    }

    private function fromProperties(): void
    {
        if (! Addons::allowed($this->user, Addons::REAL_ESTATE)) {
            return;
        }

        $year = $this->return->year;
        $alone = $this->return->isJoint() || $this->user->currentHousehold()?->members()->count() <= 1;
        $properties = RealEstate::query()->visibleTo($this->user, $this->return->household_id)
            // In a shared household without a joint return everyone declares the properties they entered.
            ->when(! $alone, fn ($query) => $query->where('created_by', $this->user->id))
            ->whereIn('status', ['purchased', 'renovation', 'done'])->orderBy('name')->get();
        $labour = $invoices = 0.0;

        foreach ($properties as $property) {
            $tax = RealEstateTax::forYear($property, $year);
            $url = route('real-estate.show', ['realEstate' => $property->id, 'tab' => 'tax', 'year' => $year]);

            foreach ($tax['warnings'] as $warning) {
                $this->notes[] = $property->name.': '.$warning;
            }

            if ($tax['rental'] && ($tax['rental']['rent'] > 0 || $tax['rental']['depreciation'] > 0)) {
                $this->properties[$property->id] = $property;
                $prefix = 'v.'.$property->id.'.';
                $utilities = $this->utilities($property, $year);
                $this->set($prefix.'rent', $tax['rental']['rent'] - $utilities, __('Real estate'), $url);
                $this->set($prefix.'utilities', $utilities, __('Advance payments of the tenants'), $url);
                $this->set($prefix.'afa', $tax['rental']['depreciation'], __(':rate % of :base', ['rate' => number_format(RealEstateTax::depreciationRate($property->construction_year), 1, ',', '.'), 'base' => number_format($tax['rental']['depreciation_base'], 0, ',', '.').' €']), $url);
                $this->set($prefix.'interest', $tax['rental']['interest'], __('Loans of the property'), $url);
                $this->set($prefix.'maintenance', $tax['rental']['maintenance'], __('Paid invoices'), $url);
                $recoverable = $tax['rental']['costs_recoverable'];

                if ($property->costs->isNotEmpty()) {
                    $this->set($prefix.'shared', $recoverable, __('Running costs of the property'), $url);
                    $this->set($prefix.'unshared', $tax['rental']['costs'] - $recoverable, __('Running costs of the property'), $url);
                } else {
                    $this->set($prefix.($utilities > 0 ? 'shared' : 'unshared'), $tax['rental']['costs'], __('Running costs of the property'), $url);
                }
            }

            if ($tax['owner']) {
                $labour += $tax['owner']['labor'];
                $this->fromEnergyRenovation($property, $year, $url);

                if ($tax['owner']['labor'] > 0) {
                    $invoices += (float) RealEstateInvoice::where('real_estate_id', $property->id)->get()->filter(fn (RealEstateInvoice $invoice) => Carbon::make($invoice->paid_on)?->year === $year && RealEstateTax::treatment($invoice) === 'craftsman')->sum('amount') * (1 - $property->rentalShare() / 100);
                }
            }
        }

        if ($labour > 0) {
            $this->set('haa.craft_labour', ($this->auto['haa.craft_labour']['value'] ?? 0) + $labour, __('Bookings and invoices of your home'), route('real-estate.index'));
            $this->set('haa.craft_invoice', ($this->auto['haa.craft_invoice']['value'] ?? 0) + $invoices, __('Bookings and invoices of your home'), route('real-estate.index'));
        }
    }

    /**
     * The part of the received rent that is advance payment for utilities.
     */
    private function utilities(RealEstate $property, int $year): float
    {
        $sum = 0.0;

        foreach (RealEstateTenant::where('real_estate_id', $property->id)->with('rentChanges')->get() as $tenant) {
            // The rent of the month a payment is for decides how much of it is advance payment.
            foreach (RealEstateRentPayment::where('tenant_id', $tenant->id)->whereBetween('paid_on', [$year.'-01-01', $year.'-12-31'])->get() as $payment) {
                $rent = $tenant->rentOn($payment->month);
                $total = $rent['cold'] + $rent['advance'];
                $sum += $total > 0 ? $payment->amount * $rent['advance'] / $total : 0;
            }
        }

        return round($sum, 2);
    }

    private function fromEnergyRenovation(RealEstate $property, int $year, string $url): void
    {
        // The home must be older than ten years when the work starts.
        if ($property->construction_year && $property->construction_year > $year - 10) {
            return;
        }

        $purchase = RealEstatePlan::purchase($property);
        $energy = RealEstateTax::classify($property, $purchase['total'] * (1 - $property->land_share / 100))['energy'];
        $share = 1 - $property->rentalShare() / 100;

        foreach (['costs' => 0, 'costs_1' => 1, 'costs_2' => 2] as $key => $ago) {
            $costs = (float) $energy->filter(fn (RealEstateInvoice $invoice) => Carbon::make($invoice->paid_on)?->year === $year - $ago)->sum('amount') * $share;

            if ($costs > 0) {
                $this->energyProperties[$property->id] = $property;
                $this->set('energie.'.$property->id.'.'.$key, $costs, __('Paid invoices'), $url);
            }
        }
    }

    private function fromPortfolio(): void
    {
        if (! Addons::allowed($this->user, Addons::PORTFOLIO)) {
            return;
        }

        $year = $this->return->year;
        $transactions = PortfolioTransaction::whereIn('portfolio_id', Portfolio::where('user_id', $this->user->id)->pluck('id'))->where('executed_on', '<=', $year.'-12-31')->get();

        if ($transactions->isEmpty()) {
            return;
        }

        $settings = PortfolioSetting::where('user_id', $this->user->id)->first();
        $types = Security::whereIn('symbol', $transactions->pluck('symbol')->unique())->pluck('asset_type', 'symbol')->all();
        $report = TaxReport::build($transactions, $year, (float) ($settings->tax_allowance ?? TaxParameters::SAVER_ALLOWANCE), (float) ($settings->church_tax_rate ?? 0), $types);
        $source = __('Portfolio – compare with the bank’s tax certificate');
        $url = route('portfolio.taxes', ['year' => $year]);

        $this->set('kap.income', max(0, $report['net']), $source, $url);
        $this->set('kap.share_gains', max(0, $report['share_gains'] + $report['share_losses']), $source, $url);
        $this->set('kap.losses_shares', max(0, -($report['share_gains'] + $report['share_losses'])), $source, $url);
        $this->set('kap.allowance', $report['allowance_used'], $source, $url);

        // The booked taxes are one sum: capital gains tax, 5.5 % surcharge and possibly church tax on it.
        $church = $report['church_tax_rate'];
        $kapest = $report['taxes_paid'] / (1 + TaxReport::SOLIDARITY_SURCHARGE + $church);
        $this->set('kap.kapest', $kapest, $source, $url);
        $this->set('kap.soli', $kapest * TaxReport::SOLIDARITY_SURCHARGE, $source, $url);
        $this->set('kap.church', $kapest * $church, $source, $url);
    }

    private function fromWorkingTime(): void
    {
        $days = WorkDay::where('user_id', $this->user->id)->where('type', 'work')->whereBetween('date', [$this->return->year.'-01-01', $this->return->year.'-12-31'])->count();

        if ($days > 0) {
            $home = (float) (($this->return->entries ?? [])['n.home_days'] ?? 0);
            $this->set('n.commute_days', max(0, $days - $home), $home > 0 ? __('Working time without home office days') : __('Days worked in the working time area'), route('work.index'));
        }
    }

    private function fromChildren(): void
    {
        $monthly = TaxParameters::for($this->return->year)['child_benefit'];

        foreach ($this->return->children() as $index => $child) {
            $birth = $child['birth'] !== '' ? rescue(fn () => Carbon::parse($child['birth']), null, false) : null;
            $months = match (true) {
                $birth === null => 12,
                $birth->year > $this->return->year => 0,
                $birth->year === $this->return->year => 13 - $birth->month,
                $birth->year + 18 === $this->return->year => $birth->month,
                default => 12,
            };
            $this->set('kind.'.($index + 1).'.benefit', $months * $monthly, __(':count months of :amount €', ['count' => $months, 'amount' => number_format($monthly, 0, ',', '.')]));
        }
    }
}
