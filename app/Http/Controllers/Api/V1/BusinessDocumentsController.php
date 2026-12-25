<?php

namespace App\Http\Controllers\Api\V1;

use App\Mail\BusinessDocumentMail;
use App\Models\BusinessProfile;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Transaction;
use App\Support\Business\MailTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Mobile API: what happens to an issued document – send, remind, record and match payments,
 * cancel, credit, answer and convert a quote, copy. Writing and issuing: {@see BusinessController}.
 */
class BusinessDocumentsController extends ApiController
{
    use Concerns\ServesInvoices;

    /**
     * Money in the member's accounts that fits the open amount or names the invoice.
     */
    public function matches(int $invoice): JsonResponse
    {
        $item = $this->invoice($invoice);

        if (! $item->isPayable() || $item->outstanding() <= 0) {
            return $this->ok([]);
        }

        $transactions = Transaction::where('user_id', $this->user()->id)->where('amount', '>', 0)
            ->whereDate('booked_on', '>=', ($item->issued_on ?? today())->copy()->subDays(3))
            ->whereNotIn('id', InvoicePayment::whereNotNull('transaction_id')->select('transaction_id'))
            ->where(fn ($query) => $query->whereBetween('amount', [$item->outstanding() - 0.01, $item->outstanding() + 0.01])->orWhereRaw('LOWER(purpose) LIKE ?', ['%'.mb_strtolower((string) $item->number).'%']))
            ->orderByDesc('booked_on')->limit(5)->get();

        return $this->ok($transactions->map(fn (Transaction $transaction): array => [
            'id' => $transaction->id, 'date' => $this->date($transaction->booked_on), 'amount' => (float) $transaction->amount, 'name' => $transaction->counterparty, 'purpose' => $transaction->purpose,
        ])->all());
    }

    public function match(Request $request, int $invoice): JsonResponse
    {
        $item = $this->invoice($invoice);
        abort_unless($item->isPayable(), 422);
        $transaction = Transaction::where('user_id', $this->user()->id)->where('amount', '>', 0)->findOrFail($request->validate(['transaction_id' => ['required', 'integer']])['transaction_id']);
        abort_if(InvoicePayment::where('transaction_id', $transaction->id)->exists(), 422);
        $item->recordPayment($transaction->booked_on, min($transaction->amount, max($item->outstanding(), 0.01)), 'transfer', mb_substr((string) $transaction->counterparty, 0, 255) ?: null, $transaction->id);

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    public function destroyPayment(int $invoice, int $payment): JsonResponse
    {
        $item = $this->invoice($invoice);
        $item->payments()->findOrFail($payment)->delete();
        $item->refreshPaymentStatus();

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    /**
     * Recipient, subject and text to look over before sending; "reminder" for the next level.
     */
    public function mail(Request $request, int $invoice): JsonResponse
    {
        $item = $this->issued($invoice);
        $level = $request->boolean('reminder') ? ($item->nextReminderLevel() ?? abort(422)) : null;

        return $this->ok(['to' => (string) $item->customer?->email, 'reminder' => (int) $level] + MailTemplates::for($item, $this->profile(), $level));
    }

    public function send(Request $request, int $invoice): JsonResponse
    {
        $item = $this->issued($invoice);
        $profile = $this->profile();
        $data = $request->validate([
            'to' => ['required', 'email', 'max:255'], 'subject' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:5000'],
            'copy' => ['sometimes', 'boolean'], 'reminder' => ['sometimes', 'integer', 'between:0,3'],
        ]);
        $level = (int) ($data['reminder'] ?? 0) ?: null;
        abort_if($level !== null && $item->nextReminderLevel() !== $level, 422);
        $message = Mail::to($data['to']);

        if (($data['copy'] ?? false) && ($own = $profile->email ?: $this->user()->email)) {
            $message->bcc($own);
        }

        $message->send(new BusinessDocumentMail($item, $profile, $data['subject'], $data['body'], $level));
        $item->update(['sent_at' => now()] + ($level ? ['reminder_level' => $level, 'last_reminder_at' => today()] : []));

        if ($item->customer && ! $item->customer->email) {
            $item->customer->update(['email' => $data['to']]);
        }

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    /**
     * Reminded in another way, by phone or letter.
     */
    public function reminded(int $invoice): JsonResponse
    {
        $item = $this->issued($invoice);
        $item->update(['reminder_level' => $item->nextReminderLevel() ?? abort(422), 'last_reminder_at' => today()]);

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    /**
     * The page where the customer sees the document and can accept a quote.
     */
    public function link(int $invoice): JsonResponse
    {
        return $this->ok(['url' => route('documents.public', $this->issued($invoice)->publicToken())]);
    }

    public function cancel(int $invoice): JsonResponse
    {
        $item = $this->invoice($invoice);
        abort_unless($item->type === Invoice::INVOICE && $item->status === Invoice::OPEN, 422);
        abort_if(abs($item->paid_total) > 0.004, 422, __('This invoice already has payments – create a credit note instead.'));

        $reversal = $item->copyAs(Invoice::CREDIT_NOTE, negate: true);
        $reversal->update(['subject' => __('Cancellation of invoice :number', ['number' => $item->number])]);
        $reversal->issue($this->profile());
        $reversal->update(['status' => Invoice::CANCELLED]);
        $item->update(['status' => Invoice::CANCELLED]);

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    /**
     * A draft of a credit note over the whole invoice.
     */
    public function credit(int $invoice): JsonResponse
    {
        $item = $this->invoice($invoice);
        abort_unless($item->type === Invoice::INVOICE && in_array($item->status, [Invoice::OPEN, Invoice::PAID], true), 422);
        $credit = $item->copyAs(Invoice::CREDIT_NOTE, negate: true);
        $credit->update(['subject' => __('Credit note for invoice :number', ['number' => $item->number])]);

        return $this->ok($this->invoiceDetail($credit->refresh()), 201);
    }

    /**
     * The customer's answer to a quote.
     */
    public function decide(Request $request, int $invoice): JsonResponse
    {
        $item = $this->issued($invoice);
        abort_unless($item->isQuote() && $item->status !== Invoice::INVOICED, 422);
        $item->update($request->validate(['status' => ['required', Rule::in([Invoice::OPEN, Invoice::ACCEPTED, Invoice::DECLINED])]]));

        return $this->ok($this->invoiceDetail($item->refresh()));
    }

    /**
     * A draft invoice from an accepted quote.
     */
    public function convert(int $invoice): JsonResponse
    {
        $quote = $this->invoice($invoice);
        abort_unless($quote->isQuote() && in_array($quote->status, [Invoice::OPEN, Invoice::ACCEPTED], true), 422);
        $bill = $quote->copyAs(Invoice::INVOICE);
        $bill->update(['small_business' => $this->profile()->small_business, 'intro' => __('Thank you for your order. I hereby invoice the following services:')]);
        $bill->recalculate();
        $quote->update(['status' => Invoice::INVOICED]);

        return $this->ok($this->invoiceDetail($bill->refresh()), 201);
    }

    public function duplicate(int $invoice): JsonResponse
    {
        $source = $this->invoice($invoice);
        $copy = $source->copyAs($source->type);
        $copy->update(['related_invoice_id' => $source->related_invoice_id, 'small_business' => $this->profile()->small_business]);
        $copy->recalculate();

        return $this->ok($this->invoiceDetail($copy->refresh()), 201);
    }

    private function issued(int $id): Invoice
    {
        $invoice = $this->invoice($id);
        abort_if($invoice->isDraft(), 422);

        return $invoice;
    }

    private function profile(): BusinessProfile
    {
        return BusinessProfile::where('user_id', $this->user()->id)->first() ?? abort(404);
    }
}
