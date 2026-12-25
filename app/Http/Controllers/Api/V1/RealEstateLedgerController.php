<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Support\RealEstate\EstateLedger;
use App\Support\RealEstate\EstateReceipts;
use App\Support\RealEstate\RealEstateLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Receipts and the account of a property for the mobile app.
 */
class RealEstateLedgerController extends ApiController
{
    public function receipts(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'estate' => ['nullable', 'integer'], 'year' => ['nullable', 'integer'], 'filter' => ['nullable', Rule::in(EstateReceipts::FILTERS)]]);
        $householdId = $this->householdId();
        $result = EstateReceipts::search($this->user(), $householdId, ['term' => (string) ($data['q'] ?? ''), 'estate' => isset($data['estate']) ? (int) $data['estate'] : null, 'year' => isset($data['year']) ? (int) $data['year'] : null, 'filter' => $data['filter'] ?? 'all']);

        return $this->ok([
            'entries' => array_slice($result['entries'], 0, 200), 'count' => count($result['entries']), 'similar' => $result['similar'], 'total' => $result['total'], 'years' => $result['years'],
            'estates' => RealEstateLink::properties($this->user(), $householdId)->map(fn (RealEstate $realEstate): array => ['id' => $realEstate->id, 'name' => $realEstate->name])->values()->all(),
        ]);
    }

    public function receipt(int $estate, int $invoice): StreamedResponse
    {
        $model = RealEstateInvoice::where('real_estate_id', $this->find($estate)->id)->findOrFail($invoice);
        abort_unless($model->receipt_path && Storage::disk(RealEstateInvoice::RECEIPT_DISK)->exists($model->receipt_path), 404);

        return Storage::disk(RealEstateInvoice::RECEIPT_DISK)->download($model->receipt_path, $model->receipt_name ?: 'beleg', ['Content-Type' => $model->receipt_mime ?: 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function account(Request $request, int $estate): JsonResponse
    {
        $property = $this->find($estate);
        $year = $request->integer('year') ?: (int) now()->year;

        return $this->ok(['year' => $year, 'years' => range((int) now()->year, min($property->purchase_date->year ?? (int) now()->year, (int) now()->year)), 'kinds' => EstateLedger::kinds(), 'planned' => EstateLedger::planned($property, $year)] + EstateLedger::for($property, $year));
    }

    private function find(int $id): RealEstate
    {
        return RealEstate::query()->visibleTo($this->user(), $this->householdId())->find($id) ?? abort(404);
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }
}
