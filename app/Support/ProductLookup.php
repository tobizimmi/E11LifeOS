<?php

namespace App\Support;

use App\Models\HouseholdProduct;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Looks up a product by its barcode (EAN/UPC): first what the household named itself, then the free Open
 * Food Facts database.
 */
class ProductLookup
{
    /**
     * @return array{name: string, quantity: string}|null Null if the code is unknown or the service is unreachable.
     */
    public function byBarcode(string $code, ?int $householdId = null): ?array
    {
        if (! self::isValidBarcode($code)) {
            return null;
        }

        if ($householdId !== null && $own = HouseholdProduct::where('household_id', $householdId)->where('barcode', self::normalise($code))->first()) {
            return ['name' => $own->name, 'quantity' => (string) $own->quantity];
        }

        $key = 'product:'.self::normalise($code);

        if ($product = Cache::get($key)) {
            return $product;
        }

        if ($product = $this->ask($code)) {
            Cache::put($key, $product, now()->addDays(30));
        }

        return $product;
    }

    /**
     * The household's own name for a product.
     */
    public static function remember(int $householdId, string $code, string $name): void
    {
        HouseholdProduct::updateOrCreate(['household_id' => $householdId, 'barcode' => self::normalise($code)], ['name' => mb_substr(trim($name), 0, 255)]);
    }

    /**
     * The product number in what a camera read: the barcode itself, or a QR code of the new kind that
     * carries it (GS1 Digital Link "…/01/04012345678901", or "(01)04012345678901").
     */
    public static function barcodeFrom(string $scanned): ?string
    {
        $scanned = trim($scanned);

        return match (true) {
            self::isValidBarcode($scanned) => self::normalise($scanned),
            preg_match('#(?:/01/|\(01\))(\d{8,14})(?!\d)#', $scanned, $match) === 1 => self::normalise($match[1]),
            default => null,
        };
    }

    /** The same product is "0401…" in a QR code and "401…" as a barcode. */
    private static function normalise(string $code): string
    {
        return strlen($code) === 14 ? substr($code, $code[0] === '0' ? 1 : 0) : $code;
    }

    /**
     * @return array{name: string, quantity: string}|null
     */
    private function ask(string $code): ?array
    {

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'E11LifeOS/1.0 (household shopping list)'])
                ->get('https://world.openfoodfacts.org/api/v2/product/'.$code.'.json', [
                    'fields' => 'product_name,product_name_de,generic_name_de,brands,quantity',
                ]);
        } catch (Throwable) {
            return null;
        }

        $product = $response->successful() ? $response->json('product') : null;

        if (! is_array($product)) {
            return null;
        }

        $name = trim((string) ($product['product_name_de'] ?? '')) ?: trim((string) ($product['product_name'] ?? '')) ?: trim((string) ($product['generic_name_de'] ?? ''));
        $brand = trim(explode(',', (string) ($product['brands'] ?? ''))[0]);

        if ($name === '') {
            return null;
        }

        return [
            'name' => mb_substr($brand !== '' && ! str_contains(mb_strtolower($name), mb_strtolower($brand)) ? $brand.' '.$name : $name, 0, 255),
            'quantity' => mb_substr(trim((string) ($product['quantity'] ?? '')), 0, 255),
        ];
    }

    public static function isValidBarcode(string $code): bool
    {
        return (bool) preg_match('/^\d{8,14}$/', $code);
    }
}
