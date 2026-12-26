<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateBudgetItem;

/**
 * The trades of a property as a table, e.g. for the bank or the architect.
 */
class TradesFile
{
    public static function csv(RealEstate $realEstate): string
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\u{FEFF}");
        $amount = fn (float $value): string => number_format($value, 2, ',', '');
        $put = fn (array $row) => fputcsv($stream, $row, ';', '"', '');
        $put([__('Phase'), __('Trade'), __('Title'), __('Status'), __('Company'), __('Start'), __('End'), __('Planned (€)'), __('Invoiced (€)'), __('Paid (€)'), __('Expected (€)')]);
        $rows = RealEstatePlan::summary($realEstate)['items'];

        foreach ($rows as $row) {
            /** @var RealEstateBudgetItem $item */
            $item = $row['item'];
            $put([
                RealEstateBudgetItem::phaseLabels()[$item->phase] ?? $item->phase, RealEstateBudgetItem::tradeLabels()[$item->trade] ?? $item->trade, EstateLedger::safe((string) $item->title), RealEstateBudgetItem::statusLabels()[$item->status] ?? $item->status,
                EstateLedger::safe((string) $item->contractor), $item->start_on?->format('d.m.Y') ?? '', $item->end_on?->format('d.m.Y') ?? '',
                $amount($row['planned']), $amount($row['invoiced']), $amount($row['paid']), $amount($row['expected']),
            ]);
        }

        $put([__('Total'), '', '', '', '', '', '', $amount((float) $rows->sum('planned')), $amount((float) $rows->sum('invoiced')), $amount((float) $rows->sum('paid')), $amount((float) $rows->sum('expected'))]);
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
