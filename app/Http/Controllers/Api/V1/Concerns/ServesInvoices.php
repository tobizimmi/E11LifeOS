<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use Illuminate\Support\Carbon;

/**
 * How the mobile API shows invoices, quotes and credit notes of the signed-in member.
 */
trait ServesInvoices
{
    private function invoice(int $id): Invoice
    {
        return Invoice::where('user_id', $this->user()->id)->find($id) ?? abort(404);
    }

    private function date(mixed $value): ?string
    {
        return $value !== null ? Carbon::parse((string) $value)->toDateString() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceCard(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'type' => $invoice->type,
            'number' => $invoice->number,
            'status' => $invoice->displayStatus(),
            'recipient' => $invoice->recipient,
            'subject' => $invoice->subject,
            'issued_on' => $this->date($invoice->issued_on),
            'due_on' => $this->date($invoice->due_on),
            'gross_total' => (float) $invoice->gross_total,
            'outstanding' => $invoice->outstanding(),
            'draft' => $invoice->isDraft(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceDetail(Invoice $invoice): array
    {
        $items = [];

        foreach (InvoiceItem::where('invoice_id', $invoice->id)->orderBy('position')->get() as $item) {
            $items[] = ['id' => $item->id, 'description' => $item->description, 'quantity' => (float) $item->quantity, 'unit' => $item->unit, 'unit_price' => (float) $item->unit_price, 'discount_percent' => (float) $item->discount_percent, 'vat_rate' => (float) $item->vat_rate];
        }

        $payments = [];

        foreach (InvoicePayment::where('invoice_id', $invoice->id)->orderBy('paid_on')->get() as $payment) {
            $payments[] = ['id' => $payment->id, 'paid_on' => $this->date($payment->paid_on), 'amount' => (float) $payment->amount, 'method' => $payment->method, 'note' => $payment->note];
        }

        return $this->invoiceCard($invoice) + [
            'customer_id' => $invoice->customer_id,
            'service_period' => $invoice->service_period,
            'intro' => $invoice->intro,
            'closing' => $invoice->closing,
            'net_total' => (float) $invoice->net_total,
            'vat_total' => (float) $invoice->vat_total,
            'paid_total' => (float) $invoice->paid_total,
            'payable' => $invoice->isPayable(),
            'customer_email' => $invoice->customer?->email,
            'sent_at' => $this->moment($invoice->sent_at),
            'valid_until' => $this->date($invoice->valid_until),
            'reminder_level' => (int) $invoice->reminder_level,
            'last_reminder_at' => $this->date($invoice->last_reminder_at),
            'next_reminder' => $invoice->nextReminderLevel(),
            'related' => $this->relatedDocuments($invoice),
            'actions' => $this->invoiceActions($invoice),
            'items' => $items,
            'payments' => $payments,
        ];
    }

    /**
     * What this document allows now, so the app offers nothing the server would refuse.
     *
     * @return list<string>
     */
    private function invoiceActions(Invoice $invoice): array
    {
        $bill = $invoice->type === Invoice::INVOICE;

        return array_keys(array_filter([
            'send' => ! $invoice->isDraft(),
            'link' => ! $invoice->isDraft(),
            'pay' => $invoice->isPayable(),
            'remind' => $invoice->nextReminderLevel() !== null,
            'cancel' => $bill && $invoice->status === Invoice::OPEN && abs($invoice->paid_total) <= 0.004,
            'credit' => $bill && in_array($invoice->status, [Invoice::OPEN, Invoice::PAID], true),
            'convert' => $invoice->isQuote() && in_array($invoice->status, [Invoice::OPEN, Invoice::ACCEPTED], true),
            'decide' => $invoice->isQuote() && in_array($invoice->status, [Invoice::OPEN, Invoice::ACCEPTED, Invoice::DECLINED], true),
            'duplicate' => true,
        ]));
    }

    /**
     * The document this one came from, and those made from it.
     *
     * @return list<array{id: int, type: string, number: ?string}>
     */
    private function relatedDocuments(Invoice $invoice): array
    {
        $related = [];

        foreach (Invoice::where('user_id', $invoice->user_id)->where(fn ($query) => $query->whereKey($invoice->related_invoice_id)->orWhere('related_invoice_id', $invoice->id))->orderBy('id')->get() as $other) {
            $related[] = ['id' => $other->id, 'type' => $other->type, 'number' => $other->number];
        }

        return $related;
    }
}
