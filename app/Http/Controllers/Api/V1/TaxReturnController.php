<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\TaxReturnPdfController;
use App\Models\Kid;
use App\Models\TaxReturn;
use App\Support\AiException;
use App\Support\Tax\BusinessTax;
use App\Support\Tax\TaxAssessment;
use App\Support\Tax\TaxFillIn;
use App\Support\Tax\TaxParameters;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnFields;
use App\Support\Tax\TaxReturnInput;
use App\Support\Tax\TaxReturnPdf;
use App\Support\Tax\TaxReturnResult;
use App\Support\Tax\TaxTips;
use App\Support\Tax\WageCertificateAi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The member's own income tax return for the app: collected figures, own entries, estimate, tips and
 * the PDFs. Every change answers with the recalculated return.
 */
class TaxReturnController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        return $this->answer($this->taxReturn(TaxReturnInput::year($request->integer('year'))));
    }

    public function savePerson(Request $request, int $year): JsonResponse
    {
        $return = $this->existing($year);
        $data = $request->validate(['person' => ['required', 'array']] + TaxReturnInput::rules(), attributes: TaxReturnInput::attributes())['person'];
        // Older app versions may not know every entry: what they do not send stays.
        $return->update(['person' => $data + ($return->person ?? [])]);

        return $this->answer($return);
    }

    /**
     * Fills the children from the "Kids" area.
     */
    public function takeKids(int $year): JsonResponse
    {
        $return = $this->existing($year);
        $person = TaxReturnInput::person($this->user(), $return);

        if ($person['children'] === []) {
            foreach (Kid::where('household_id', $this->householdId())->orderBy('birth_date')->limit(12)->get() as $kid) {
                $person['children'][] = ['first' => $kid->name, 'name' => $person['name'] ?? '', 'birth' => $kid->birth_date ? Carbon::parse($kid->birth_date)->toDateString() : '', 'id' => ''];
            }

            $return->update(['person' => $person]);
        }

        return $this->answer($return);
    }

    /**
     * Removes a child together with its figures.
     */
    public function removeChild(int $year, int $index): JsonResponse
    {
        $return = $this->existing($year);
        $children = array_values((array) $return->personal('children', []));
        abort_unless(array_key_exists($index, $children), 404);
        unset($children[$index]);
        $return->update([
            'person' => ['children' => array_values($children)] + ($return->person ?? []),
            'entries' => TaxReturnInput::withoutChild($return->entries ?? [], $index),
        ]);

        return $this->answer($return);
    }

    /**
     * The member's own figure for a field; empty takes the collected one again.
     */
    public function setEntry(Request $request, int $year): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:60'], 'value' => ['present', 'nullable', 'string', 'max:30']]);
        $return = $this->existing($year);
        abort_unless(array_key_exists($data['key'], TaxReturnData::for($return)->fields()), 404);

        if (! TaxReturnInput::setEntry($return, $data['key'], (string) $data['value'])) {
            throw ValidationException::withMessages(['value' => __('Please enter an amount.')]);
        }

        return $this->answer($return);
    }

    /**
     * Reads the wage tax certificate; the app shows the values and saves them one by one as entries.
     */
    public function readCertificate(Request $request, WageCertificateAi $ai, int $year): JsonResponse
    {
        $this->existing($year);
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $request->file('file');
        $type = (string) $file->getMimeType();

        if (! in_array($type, WageCertificateAi::MEDIA_TYPES, true)) {
            throw ValidationException::withMessages(['file' => __('Please choose a photo or a PDF.')]);
        }

        try {
            return $this->ok($ai->read((string) file_get_contents($file->getRealPath()), $type));
        } catch (AiException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }
    }

    /**
     * A figure or the date of the tax office's notice.
     */
    public function setNotice(Request $request, int $year): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:60'], 'value' => ['present', 'nullable', 'string', 'max:30']]);
        $return = $this->existing($year);

        if (! TaxAssessment::set($return, $data['key'], (string) $data['value'])) {
            throw ValidationException::withMessages(['value' => $data['key'] === 'notice_on' ? __('Please check the date.') : __('Please enter an amount.')]);
        }

        return $this->answer($return);
    }

    public function remind(int $year): JsonResponse
    {
        $return = $this->existing($year);
        TaxAssessment::remind($return, $this->user());

        return $this->answer($return);
    }

    public function setFiled(Request $request, int $year): JsonResponse
    {
        $filed = (bool) $request->validate(['filed' => ['required', 'boolean']])['filed'];
        $return = $this->existing($year);
        $return->update(['filed_on' => $filed ? ($return->filed_on ?? today()) : null]);

        return $this->answer($return);
    }

    public function pdf(Request $request, int $year, string $kind): Response
    {
        return app(TaxReturnPdfController::class)($request, $year, $kind);
    }

    private function answer(TaxReturn $return): JsonResponse
    {
        $data = TaxReturnData::for($return);
        $fields = $data->fields();
        $result = TaxReturnResult::calculate($return, $fields);
        $person = TaxReturnInput::person($this->user(), $return);
        $business = $data->business;

        return $this->ok([
            'year' => $return->year,
            'years' => range(max(2024, (int) now()->year), 2024),
            'filed_on' => $return->filed_on?->toDateString(),
            'deadlines' => TaxParameters::deadlines($return->year),
            'person' => $person,
            'person_missing' => TaxReturnInput::missing($return),
            'states' => $this->options(TaxReturnInput::STATES),
            'kids_available' => $person['children'] === [] && Kid::where('household_id', $this->householdId())->exists(),
            'notes' => $data->notes,
            'sections' => $this->sections($fields),
            'result' => $result,
            'tips' => array_map(fn (array $tip): array => array_diff_key($tip, ['url' => true]), TaxTips::for($return, $data, $fields, $result)),
            'news' => TaxTips::news(),
            'fill_in' => TaxFillIn::forms($fields),
            'notice' => TaxAssessment::compare($return, $result, $data->properties),
            'has_forms' => TaxReturnPdf::hasForms($return->year),
            'business' => $business === null ? null : [
                'name' => $business['profile']->company_name,
                'form' => BusinessTax::forms()[$business['profile']->legal_form]['label'] ?? '',
                'separate' => $business['separate'],
                'documents' => $business['documents'],
            ],
        ]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function sections(array $fields): array
    {
        $sections = [];

        foreach (TaxReturnFields::sections() as $key => $section) {
            $own = array_filter($fields, fn (array $field): bool => $field['section'] === $key);

            if ($own === [] && $key !== 'kind') {
                continue;
            }

            $sections[] = [
                'key' => $key, 'title' => $section['title'], 'form' => $section['form'], 'hint' => $section['hint'],
                'filled' => count(array_filter($own, fn (array $field): bool => abs($field['value']) >= 0.005)),
                'fields' => array_map(
                    fn (string $name, array $field): array => ['key' => $name] + array_intersect_key($field, array_flip(['label', 'type', 'line', 'group', 'hint', 'value', 'auto', 'source', 'own'])),
                    array_keys($own),
                    array_values($own),
                ),
            ];
        }

        return $sections;
    }

    /**
     * @param  array<string, string>  $options
     * @return list<array{key: string, label: string}>
     */
    private function options(array $options): array
    {
        return array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($options), array_values($options));
    }

    private function existing(int $year): TaxReturn
    {
        abort_unless(TaxReturnInput::year($year) === $year, 404);

        return $this->taxReturn($year);
    }

    private function taxReturn(int $year): TaxReturn
    {
        return TaxReturn::for($this->user(), $this->householdId(), $year);
    }

    private function householdId(): int
    {
        return ($this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.')))->id;
    }
}
