<?php

namespace App\Support\Tax;

use App\Models\BusinessProfile;
use App\Models\User;
use App\Support\Addons;
use App\Support\Business\EuerReport;
use App\Support\Business\VatReturn;

/**
 * How the profit of the member's business is taxed. A sole trader or freelancer always taxes the profit
 * in the own income tax return (Anlage G or S); a partnership has a separate assessment and only the
 * member's share goes on; a company pays corporation tax itself.
 */
class BusinessTax
{
    public const FORMS = ['trade', 'freelance', 'partnership', 'company'];

    public const INCOME = 'income';

    public const SEPARATE = 'separate';

    /**
     * @return array<string, array{label: string, annex: string, hint: string}>
     */
    public static function forms(): array
    {
        return [
            'trade' => ['label' => __('Sole trader / small trade'), 'annex' => 'Anlage G', 'hint' => __('Trade registered with the municipality; trade tax only above 24,500 € profit.')],
            'freelance' => ['label' => __('Freelancer'), 'annex' => 'Anlage S', 'hint' => __('e.g. consultants, engineers, artists, teachers, health professions; no trade tax.')],
            'partnership' => ['label' => __('Partnership (GbR, OHG, KG)'), 'annex' => 'Anlage G / S', 'hint' => __('The profit is assessed for the partnership and divided; only your share goes into your return.')],
            'company' => ['label' => __('Company (UG, GmbH)'), 'annex' => '', 'hint' => __('Own legal person with corporation tax; you only tax your salary and distributions.')],
        ];
    }

    /**
     * Partnerships and companies always need their own declaration.
     */
    public static function isSeparate(BusinessProfile $profile): bool
    {
        return $profile->tax_mode === self::SEPARATE || in_array($profile->legal_form, ['partnership', 'company'], true);
    }

    /**
     * The member's business figures of a year, or null without a business.
     *
     * @return ?array{profile: BusinessProfile, report: array<string, mixed>, separate: bool, personal_profit: float, trade_tax: array{base: float, tax: float}, corporation_tax: float, soli: float, vat: array{revenue: float, tax: float, input: float, due: float}, documents: list<array{name: string, text: string}>}
     */
    public static function for(User $user, int $householdId, int $year): ?array
    {
        if (! Addons::allowed($user, Addons::BUSINESS)) {
            return null;
        }

        $profile = BusinessProfile::where('user_id', $user->id)->first();

        if (! $profile) {
            return null;
        }

        $report = EuerReport::build($user, $householdId, $year, $profile);
        $profit = (float) $report['profit'];
        $company = $profile->legal_form === 'company';
        $tradeTax = $profile->legal_form === 'freelance' ? ['base' => 0.0, 'tax' => 0.0] : self::tradeTax($profit, $company, (int) $profile->trade_tax_multiplier);
        // The rate falls by one point a year from 2028 to 10 % in 2032.
        $corporationTax = $company ? round(max(0, $profit) * (15 - max(0, min(5, $year - 2027))) / 100, 2) : 0.0;

        return [
            'profile' => $profile,
            'report' => $report,
            'separate' => self::isSeparate($profile),
            'personal_profit' => match ($profile->legal_form) {
                'company' => 0.0,
                'partnership' => round($profit * (float) $profile->partner_share / 100, 2),
                default => $profit,
            },
            'trade_tax' => $tradeTax,
            'corporation_tax' => $corporationTax,
            'soli' => round($corporationTax * 0.055, 2),
            'vat' => self::vat($user, $householdId, $year, $profile),
            'documents' => self::documents($profile, $tradeTax['tax']),
        ];
    }

    /**
     * Base amount (Messbetrag) and trade tax; companies have no allowance.
     *
     * @return array{base: float, tax: float}
     */
    public static function tradeTax(float $profit, bool $company, int $multiplier): array
    {
        $income = floor(max(0, $profit) / 100) * 100 - ($company ? 0 : TaxParameters::TRADE_TAX_ALLOWANCE);
        $base = floor(max(0, $income) * 0.035);

        return ['base' => $base, 'tax' => round($base * max(200, $multiplier) / 100, 2)];
    }

    /**
     * @return array{revenue: float, tax: float, input: float, due: float}
     */
    private static function vat(User $user, int $householdId, int $year, BusinessProfile $profile): array
    {
        if ($profile->small_business) {
            return ['revenue' => 0.0, 'tax' => 0.0, 'input' => 0.0, 'due' => 0.0];
        }

        $periods = collect(VatReturn::periods($user, $householdId, $year));

        return [
            'revenue' => round((float) $periods->sum(fn (array $period) => $period['kz81'] + $period['kz86'] + $period['other_net']), 2),
            'tax' => round((float) $periods->sum(fn (array $period) => $period['kz81_vat'] + $period['kz86_vat'] + $period['other_vat']), 2),
            'input' => round((float) $periods->sum('kz66'), 2),
            'due' => round((float) $periods->sum('kz83'), 2),
        ];
    }

    /**
     * What has to be sent to the tax office for this legal form.
     *
     * @return list<array{name: string, text: string}>
     */
    private static function documents(BusinessProfile $profile, float $tradeTax): array
    {
        $documents = match ($profile->legal_form) {
            'company' => [
                ['name' => 'KSt 1 – Körperschaftsteuererklärung', 'text' => __('Corporation tax of the company, with annexes GK and ZVE.')],
                ['name' => 'GewSt 1 A – Gewerbesteuererklärung', 'text' => __('Without allowance, from the first euro of profit.')],
                ['name' => 'E-Bilanz', 'text' => __('A company must keep double-entry books. The EÜR of the app is only an aid here – a balance sheet is required, usually by a tax adviser.')],
            ],
            'partnership' => [
                ['name' => 'ESt 1 B + Anlage FB – Feststellungserklärung', 'text' => __('Declares the profit and how it is divided among the partners.')],
                ['name' => 'Anlage EÜR', 'text' => __('Profit calculation of the partnership.')],
                ['name' => 'GewSt 1 A – Gewerbesteuererklärung', 'text' => $tradeTax > 0 ? __('Required: the profit is above the allowance of 24,500 €.') : __('Only for trades; no tax up to 24,500 € profit.')],
            ],
            'freelance' => [
                ['name' => 'Anlage S', 'text' => __('Profit in your income tax return.')],
                ['name' => 'Anlage EÜR', 'text' => __('Profit calculation, one per business.')],
            ],
            default => [
                ['name' => 'Anlage G', 'text' => __('Profit in your income tax return.')],
                ['name' => 'Anlage EÜR', 'text' => __('Profit calculation, one per business.')],
                ['name' => 'GewSt 1 A – Gewerbesteuererklärung', 'text' => $tradeTax > 0 ? __('Required: the profit is above the allowance of 24,500 €.') : __('Not needed as long as the profit stays below 24,500 €.')],
            ],
        };

        $documents[] = $profile->small_business
            ? ['name' => 'USt 2 A – Umsatzsteuererklärung', 'text' => __('Small businesses have been exempt from the yearly VAT return since 2024 unless the tax office asks for it.')]
            : ['name' => 'USt 2 A – Umsatzsteuererklärung', 'text' => __('Yearly VAT return with the sums of the advance returns.')];

        return $documents;
    }
}
