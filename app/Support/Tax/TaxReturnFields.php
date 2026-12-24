<?php

namespace App\Support\Tax;

use App\Models\TaxReturn;

/**
 * The fields of the prepared tax return in the order of the official annexes. `line` and `code` are the
 * line and field code of the 2025 forms, `pdf` the place on the form (resources/tax-forms). Fields of
 * properties and children exist once each, with their number in the key ("v.12.rent", "kind.1.care").
 */
class TaxReturnFields
{
    /**
     * @return array<string, array{title: string, form: string, icon: string, hint: string}>
     */
    public static function sections(): array
    {
        return [
            'n' => ['title' => __('Employment'), 'form' => 'Anlage N', 'icon' => 'briefcase', 'hint' => __('The first figures are on your wage tax certificate (Lohnsteuerbescheinigung).')],
            'vor' => ['title' => __('Pension and insurance'), 'form' => 'Anlage Vorsorgeaufwand', 'icon' => 'shield-check', 'hint' => __('Numbers 22 to 27 of the wage tax certificate, plus your private insurances.')],
            'sa' => ['title' => __('Donations and church tax'), 'form' => 'Anlage Sonderausgaben', 'icon' => 'heart', 'hint' => __('Up to 300 € per donation the bank statement is enough as proof.')],
            'haa' => ['title' => __('Household and craftsmen'), 'form' => 'Anlage Haushaltsnahe Aufwendungen', 'icon' => 'wrench-screwdriver', 'hint' => __('Only labour, machine and travel costs count, never material – and only paid by transfer.')],
            'agb' => ['title' => __('Medical costs'), 'form' => 'Anlage Außergewöhnliche Belastungen', 'icon' => 'plus', 'hint' => __('Counts only above your reasonable burden – the calculation shows whether it is enough.')],
            'kind' => ['title' => __('Children'), 'form' => 'Anlage Kind', 'icon' => 'face-smile', 'hint' => __('Add your children under “Personal data”, then their costs appear here.')],
            'v' => ['title' => __('Letting'), 'form' => 'Anlage V', 'icon' => 'building-office-2', 'hint' => __('One annex per property, filled from the real estate area.')],
            'energie' => ['title' => __('Energy renovation'), 'form' => 'Anlage Energetische Maßnahmen', 'icon' => 'bolt', 'hint' => __('For the home you live in: 20 % of the costs over three years, needs the certificate of the craftsman.')],
            'kap' => ['title' => __('Capital gains'), 'form' => 'Anlage KAP', 'icon' => 'arrow-trending-up', 'hint' => __('Use the yearly tax certificate of your bank; the figures from the portfolio are a control.')],
            'g' => ['title' => __('Self-employment'), 'form' => 'Anlage G / S + EÜR', 'icon' => 'calculator', 'hint' => __('From invoices and receipts in the business area.')],
            'pay' => ['title' => __('Already paid'), 'form' => 'Steuerbescheid', 'icon' => 'banknotes', 'hint' => __('Prepayments and special cases for the calculation.')],
        ];
    }

    /**
     * @param  list<array{id: int, name: string}>  $properties  let properties
     * @param  list<array{id: int, name: string}>  $energy  properties with an energy renovation
     * @return array<string, array{section: string, label: string, type: string, line: string, code: string, pdf: string, group: string, hint: string}>
     */
    public static function all(TaxReturn $return, array $properties = [], array $energy = [], bool $business = false): array
    {
        $fields = [];
        $add = function (string $key, string $label, string $line = '', string $code = '', string $pdf = '', string $type = 'money', string $group = '', string $hint = '') use (&$fields): void {
            $fields[$key] = ['section' => strtok($key, '.'), 'label' => $label, 'type' => $type, 'line' => $line, 'code' => $code, 'pdf' => $pdf, 'group' => $group, 'hint' => $hint];
        };

        foreach ($return->isJoint() ? ['', '_b'] : [''] as $suffix) {
            $who = ! $return->isJoint() ? '' : ($suffix === '' ? __('You') : __('Partner'));
            $add('n.gross'.$suffix, __('Gross wage'), '5', '110', 'gross', group: $who, hint: __('No. 3 of the certificate'));
            $add('n.wage_tax'.$suffix, __('Wage tax withheld'), '6', '140', 'wage_tax', 'cents', $who, __('No. 4 of the certificate'));
            $add('n.soli'.$suffix, __('Solidarity surcharge withheld'), '7', '150', 'soli', 'cents', $who, __('No. 5 of the certificate'));
            $add('n.church'.$suffix, __('Church tax withheld'), '8', '142', 'church', 'cents', $who, __('No. 6 of the certificate'));
            $add('n.commute_days'.$suffix, __('Days driven to work'), '29', '110', 'commute_days', 'days', $who);
            $add('n.commute_km'.$suffix, __('Distance to work, one way'), '30', '111', 'commute_km', 'km', $who, __('Shortest road, full kilometres'));
            $add('n.commute_public'.$suffix, __('Tickets for bus and train'), '34', '114', 'commute_public', group: $who, hint: __('Counts if higher than the distance allowance'));
            $add('n.home_days'.$suffix, __('Home office days'), '58', '335', 'home_days', 'days', $who, __('6 € per day, up to 210 days; not on days you also drove to work'));
            $add('n.union'.$suffix, __('Union and professional association'), '53', '310', 'union', group: $who);
            $add('n.equipment'.$suffix, __('Work equipment'), '56', '320', 'equipment', group: $who, hint: __('Computer, desk, specialist books, work clothes'));
            $add('n.training'.$suffix, __('Further training'), '60', '330', 'training', group: $who);
            $add('n.other'.$suffix, __('Other work expenses'), '64', '380', 'other', group: $who, hint: __('Applications, 16 € account fee …'));
            $add('n.travel'.$suffix, __('Business trips: travel and hotel'), '69', '410', 'travel', group: $who);
            $add('n.meal_8'.$suffix, __('Business trips: days over 8 hours'), '72', '470', 'meal_8', 'days', $who, __('14 € each'));
            $add('n.meal_24'.$suffix, __('Business trips: full days'), '74', '472', 'meal_24', 'days', $who, __('28 € each'));
            $add('n.travel_refund'.$suffix, __('Refunded by the employer'), '71', '420', 'travel_refund', group: $who);

            $add('vor.pension_employee'.$suffix, __('Statutory pension: your share'), '4', $suffix ? '400' : '300', 'pension_employee'.$suffix, group: $who, hint: __('No. 23 of the certificate'));
            $add('vor.pension_employer'.$suffix, __('Statutory pension: employer’s share'), '9', $suffix ? '404' : '304', 'pension_employer'.$suffix, group: $who, hint: __('No. 22 of the certificate'));
            $add('vor.health'.$suffix, __('Statutory health insurance'), '11', $suffix ? '420' : '320', 'health'.$suffix, group: $who, hint: __('No. 25 of the certificate'));
            $add('vor.care'.$suffix, __('Statutory care insurance'), '13', $suffix ? '423' : '323', 'care'.$suffix, group: $who, hint: __('No. 26 of the certificate'));
            $add('vor.unemployment'.$suffix, __('Unemployment insurance'), '43', $suffix ? '470' : '370', 'unemployment'.$suffix, group: $who, hint: __('No. 27 of the certificate'));
            $add('vor.basic_pension'.$suffix, __('Basic pension (Rürup)'), '8', $suffix ? '403' : '303', 'basic_pension'.$suffix, group: $who);
        }

        $shared = $return->isJoint() ? __('Both') : __('Further insurances');
        $add('vor.private_health', __('Private health insurance (basic cover)'), '23', '350', 'private_health', group: $shared);
        $add('vor.private_care', __('Private care insurance'), '24', '351', 'private_care', group: $shared);
        $add('vor.self_health', __('Health insurance paid by yourself (statutory)'), '16', '326', 'self_health', group: $shared, hint: __('Self-employed or voluntarily insured'));
        $add('vor.self_care', __('Care insurance paid by yourself (statutory)'), '18', '329', 'self_care', group: $shared);
        $add('vor.liability', __('Liability, accident and term life insurance'), '46', '502', 'liability', group: $shared, hint: __('Personal and car liability; not comprehensive, contents or legal insurance'));
        $add('vor.disability', __('Disability insurance'), '45', '501', 'disability', group: $shared);

        $add('sa.church_paid', __('Church tax paid by yourself'), '4', '103', 'church_paid', hint: __('Back payments and prepayments – what the employer withheld is added by the calculation'));
        $add('sa.church_refund', __('Church tax refunded'), '4', '104', 'church_refund');
        $add('sa.donations', __('Donations to charitable organisations'), '5', '123', 'donations');
        $add('sa.party', __('Donations to political parties'), '7', '127', 'party');

        $add('haa.minijob', __('Mini-job in your household'), '4', '202', 'minijob');
        $add('haa.services', __('Household services'), '5', '212', 'services', hint: __('Cleaning, gardening, winter service, care, chimney sweep'));
        $add('haa.craft_invoice', __('Craftsmen: invoice totals'), '6', '', 'craft_invoice');
        $add('haa.craft_labour', __('Craftsmen: labour, machine and travel costs'), '9', '214', 'craft_labour', hint: __('Without subsidised measures and without § 35c'));

        $add('agb.medical', __('Medical costs'), '24', '302', 'medical', hint: __('Dentures, glasses, medicine on prescription, travel to the doctor'));
        $add('agb.medical_refund', __('Refunded by insurance'), '25', '303', 'medical_refund');

        foreach ($return->children() as $index => $child) {
            $add('kind.'.($index + 1).'.benefit', __('Child benefit received'), '6', '15', 'benefit', group: $child['first'] ?: __('Child :number', ['number' => $index + 1]));
            $add('kind.'.($index + 1).'.care', __('Childcare costs'), '67', '51', 'care', group: $child['first'] ?: __('Child :number', ['number' => $index + 1]), hint: __('Total amount without meals; under 14 years'));
        }

        foreach ($properties as $property) {
            $prefix = 'v.'.$property['id'].'.';
            $add($prefix.'rent', __('Rent without utilities'), '15', '01', 'rent', group: $property['name']);
            $add($prefix.'utilities', __('Utilities paid by tenants'), '20', '04', 'utilities', group: $property['name']);
            $add($prefix.'afa', __('Depreciation of the building'), '35', '30', 'afa', group: $property['name']);
            $add($prefix.'interest', __('Loan interest'), '48', '33', 'interest', group: $property['name']);
            $add($prefix.'maintenance', __('Maintenance deducted in full'), '55', '36', 'maintenance', group: $property['name']);
            $add($prefix.'shared', __('Running costs passed on to tenants'), '75', '52', 'shared', group: $property['name'], hint: __('Property tax, water, insurance, heating …'));
            $add($prefix.'unshared', __('Costs not passed on'), '78', '48', 'unshared', group: $property['name'], hint: __('Administration, bank fees'));
            $add($prefix.'other', __('Other costs'), '82', '49', 'other', group: $property['name'], hint: __('Trips to the property, adverts, tax advice for it'));
        }

        foreach ($energy as $property) {
            $prefix = 'energie.'.$property['id'].'.';
            $add($prefix.'costs', __('Costs of this year'), '21', '310', 'costs', group: $property['name']);
            $add($prefix.'costs_1', __('Costs of the previous year'), '27', '317', 'costs_1', group: $property['name']);
            $add($prefix.'costs_2', __('Costs of the year before that'), '28', '318', 'costs_2', group: $property['name']);
        }

        $add('kap.income', __('Capital income with German tax deduction'), '7', '210', 'income', hint: __('Only needed if you want tax back, e.g. unused allowance'));
        $add('kap.share_gains', __('thereof gains from selling shares'), '8', '212', 'share_gains');
        $add('kap.losses_other', __('Losses not offset (without shares)'), '12', '215', 'losses_other', hint: __('Needs the loss certificate of the bank'));
        $add('kap.losses_shares', __('Losses from shares not offset'), '13', '216', 'losses_shares');
        $add('kap.allowance', __('Saver’s allowance already used'), '16', '217', 'allowance');
        $add('kap.foreign', __('Foreign capital income without tax deduction'), '19', '234', 'foreign', hint: __('Broker abroad, interest from abroad'));
        $add('kap.kapest', __('Capital gains tax withheld'), '37', '280', 'kapest', 'cents');
        $add('kap.soli', __('Solidarity surcharge on it'), '38', '281', 'soli', 'cents');
        $add('kap.church', __('Church tax on it'), '39', '282', 'church', 'cents');

        if ($business) {
            $add('g.profit', __('Profit from the business'), '', '', '', hint: __('Result of the EÜR; a loss with a minus sign'));
            $add('g.trade_tax', __('Trade tax paid for the year'), '', '', '');
        }

        $add('pay.other_income', __('Other taxable income'), '', '', '', hint: __('e.g. pensions (taxable part), private sales'));
        $add('pay.replacement', __('Tax-free wage replacement'), '35', '120', '', hint: __('Parental, unemployment or sick pay: raises the tax rate and makes a return mandatory from 410 €'));
        $add('pay.prepaid', __('Income tax prepayments'), '', '', '');

        return $fields;
    }
}
