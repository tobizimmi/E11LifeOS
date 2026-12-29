<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\InboundMail;
use App\Models\Trip;
use App\Models\TripBooking;
use App\Support\Life\BookingMail;
use App\Support\Life\ExchangeRates;
use App\Support\Life\TripPlanner;
use App\Support\Mail\MailIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mobile API for the bookings of a trip with times and costs, and for reading confirmation mails
 * (a saved mail, pasted text or mails sent to the household's address) into bookings.
 */
class TripBookingsController extends ApiController
{
    public function index(int $trip): JsonResponse
    {
        return $this->overview($this->find($trip));
    }

    public function store(Request $request, int $trip): JsonResponse
    {
        $model = $this->find($trip);
        $model->bookings()->create($this->values($request));

        return $this->overview($model);
    }

    public function update(Request $request, int $trip, int $booking): JsonResponse
    {
        $model = $this->find($trip);
        $model->bookings()->findOrFail($booking)->update($this->onlySent($request, $this->values($request), $request->has('amount') ? array_keys($this->price(null, 'EUR')) : []));

        return $this->overview($model);
    }

    /**
     * Reads a mail into drafts; nothing is saved until a draft is added.
     */
    public function read(Request $request, int $trip): JsonResponse
    {
        $this->find($trip);
        $data = $request->validate([
            'file' => ['required_without:text', 'nullable', 'file', 'max:5120'],
            'text' => ['required_without:file', 'nullable', 'string', 'max:100000'],
        ]);
        $raw = $request->hasFile('file') ? (string) $request->file('file')->get() : (string) $data['text'];

        return $this->ok(array_map($this->draftData(...), BookingMail::drafts($raw)));
    }

    public function takeInbound(int $trip, int $mail, int $index): JsonResponse
    {
        $model = $this->find($trip);
        $inbound = InboundMail::where('trip_id', $model->id)->findOrFail($mail);
        $draft = $this->draftData($inbound->drafts[$index] ?? abort(404));
        $model->bookings()->create([
            ...array_diff_key($draft, ['cost' => true, 'currency' => true]),
            'paid' => false,
            ...$this->price($draft['cost'], in_array($draft['currency'], ExchangeRates::COMMON, true) ? $draft['currency'] : 'EUR'),
        ]);
        $inbound->dropDraft($index);

        return $this->overview($model);
    }

    public function dropInbound(int $trip, int $mail, int $index): JsonResponse
    {
        $model = $this->find($trip);
        InboundMail::where('trip_id', $model->id)->findOrFail($mail)->dropDraft($index);

        return $this->overview($model);
    }

    private function overview(Trip $trip): JsonResponse
    {
        $bookings = $trip->bookings()->get();

        return $this->ok([
            'kinds' => collect(TripBooking::kinds())->map(fn (array $kind, string $key) => ['key' => $key] + $kind)->values()->all(),
            'currencies' => ExchangeRates::COMMON,
            'currency' => $trip->currency ?: 'EUR',
            'budget' => $trip->budget,
            'total' => round((float) $bookings->sum('cost'), 2),
            'open' => round((float) $bookings->where('paid', false)->sum('cost'), 2),
            'bookings' => $bookings->map(fn (TripBooking $booking) => [
                'id' => $booking->id,
                'kind' => $booking->kind,
                'title' => $booking->title,
                'provider' => $booking->provider,
                'starts_at' => $booking->starts_at?->format('Y-m-d\TH:i'),
                'ends_at' => $booking->ends_at?->format('Y-m-d\TH:i'),
                'reference' => $booking->reference,
                'cost' => $booking->cost,
                'currency' => $booking->currency ?: 'EUR',
                'amount' => $booking->currency ? $booking->foreign_amount : $booking->cost,
                'paid' => (bool) $booking->paid,
                'notes' => $booking->notes,
            ])->all(),
            'inbound' => MailIntake::pendingFor($trip)->map(fn (InboundMail $mail) => [
                'id' => $mail->id,
                'subject' => $mail->subject,
                'received_at' => $this->moment($mail->created_at),
                'drafts' => array_map($this->draftData(...), array_values($mail->drafts ?? [])),
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(TripBooking::KINDS)],
            'title' => ['required', 'string', 'max:150'],
            'provider' => ['nullable', 'string', 'max:150'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'currency' => ['required', Rule::in(ExchangeRates::COMMON)],
            'paid' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return [
            'kind' => $data['kind'],
            'title' => $data['title'],
            'provider' => $data['provider'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'reference' => $data['reference'] ?? null,
            'paid' => (bool) $data['paid'],
            'notes' => $data['notes'] ?? null,
            ...$this->price(isset($data['amount']) ? (float) $data['amount'] : null, $data['currency']),
        ];
    }

    /**
     * @return array{cost: ?float, currency: ?string, foreign_amount: ?float, exchange_rate: ?float}
     */
    private function price(?float $amount, string $currency): array
    {
        return ExchangeRates::price($amount, $currency)
            ?? throw ValidationException::withMessages(['amount' => __('No exchange rate for :currency right now – please enter the amount in euros.', ['currency' => $currency])]);
    }

    /**
     * @param  array<string, string>  $draft
     * @return array{kind: string, title: string, provider: ?string, starts_at: ?string, ends_at: ?string, reference: ?string, cost: ?float, currency: string}
     */
    private function draftData(array $draft): array
    {
        $amount = TripPlanner::number((string) ($draft['amount'] ?? ''));

        return [
            'kind' => in_array($draft['kind'] ?? '', TripBooking::KINDS, true) ? $draft['kind'] : 'other',
            'title' => (string) ($draft['title'] ?? ''),
            'provider' => ($draft['provider'] ?? '') ?: null,
            'starts_at' => ($draft['starts_at'] ?? '') ?: null,
            'ends_at' => ($draft['ends_at'] ?? '') ?: null,
            'reference' => ($draft['reference'] ?? '') ?: null,
            'cost' => is_numeric($amount) ? (float) $amount : null,
            'currency' => ($draft['currency'] ?? '') ?: 'EUR',
        ];
    }

    private function find(int $id): Trip
    {
        $household = $this->user()->currentHousehold() ?? abort(404);

        return Trip::query()->visibleTo($this->user(), $household->id)->findOrFail($id);
    }
}
