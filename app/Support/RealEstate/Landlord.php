<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Name, address and account of the landlord for leases and letters, entered once for all properties.
 */
class Landlord
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'landlord_name' => ['required', 'string', 'max:255'],
            $prefix.'landlord_address' => ['nullable', 'string', 'max:255'],
            $prefix.'landlord_iban' => ['nullable', 'regex:/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/'],
        ];
    }

    public static function iban(string $value): string
    {
        return strtoupper(str_replace(' ', '', $value));
    }

    /**
     * The other properties the member has entered.
     *
     * @return Builder<RealEstate>
     */
    public static function others(RealEstate $realEstate, User $user): Builder
    {
        return RealEstate::query()->where('household_id', $realEstate->household_id)->where('created_by', $user->id)->whereKeyNot($realEstate->id);
    }

    /**
     * @param  array<string, ?string>  $data  validated with {@see rules()}
     * @return int how many other properties got the details
     */
    public static function save(RealEstate $realEstate, array $data, User $user, bool $everywhere = false): int
    {
        $values = array_map(fn (?string $value): ?string => trim((string) $value) ?: null, $data);
        $realEstate->update($values);

        return $everywhere ? self::others($realEstate, $user)->update($values) : 0;
    }
}
