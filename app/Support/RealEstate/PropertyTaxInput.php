<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateAsset;
use App\Support\Finance\AmountInput;
use Illuminate\Validation\Rule;

/**
 * Rules and saving of the tax details of a property, for the web page and the mobile app.
 */
class PropertyTaxInput
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function depreciationRules(string $prefix = ''): array
    {
        return [
            $prefix.'depreciation_method' => ['required', Rule::in(BuildingDepreciation::METHODS)],
            $prefix.'depreciation_rate' => ['nullable', 'required_if:'.$prefix.'depreciation_method,own', 'numeric', 'min:1', 'max:20'],
            $prefix.'special_depreciation_base' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function assetRules(RealEstate $realEstate, string $prefix = ''): array
    {
        return [
            $prefix.'kind' => ['required', Rule::in(RealEstateAsset::KINDS)],
            $prefix.'label' => ['required', 'string', 'max:255'],
            $prefix.'acquired_on' => ['required', 'date'],
            $prefix.'cost' => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            $prefix.'useful_years' => ['required', 'integer', 'min:1', 'max:50'],
            $prefix.'ends_on' => ['nullable', 'date', 'after_or_equal:'.$prefix.'acquired_on'],
            $prefix.'in_purchase_price' => ['boolean'],
            $prefix.'invoice_id' => ['nullable', Rule::exists('real_estate_invoices', 'id')->where('real_estate_id', $realEstate->id)],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function saveAsset(RealEstate $realEstate, array $data, ?int $userId, ?int $id = null): RealEstateAsset
    {
        $data = array_map(fn (mixed $value) => $value === '' ? null : $value, $data);

        if ($data['in_purchase_price'] ?? false) {
            $data['invoice_id'] = null;
        }

        if ($id) {
            return tap($realEstate->assets()->findOrFail($id))->update($data);
        }

        return $realEstate->assets()->create($data + ['created_by' => $userId]);
    }

    /**
     * German amounts ("1.234,56") as numbers.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function numbers(array $data, array $keys): array
    {
        foreach ($keys as $key) {
            $value = trim(str_replace(['€', '%', ' '], '', (string) ($data[$key] ?? '')));
            $data[$key] = $value === '' ? '' : AmountInput::normalise($value);
        }

        return $data;
    }

    public static function text(?float $value): string
    {
        return $value === null || $value === 0.0 ? '' : str_replace('.', ',', (string) round($value, 2));
    }
}
