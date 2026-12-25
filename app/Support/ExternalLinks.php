<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\BookkeepingEntry;
use App\Models\CareerEntry;
use App\Models\Contact;
use App\Models\EmergencyEntry;
use App\Models\ExternalLink;
use App\Models\Financing;
use App\Models\HealthEntry;
use App\Models\HomeTask;
use App\Models\Item;
use App\Models\Meter;
use App\Models\NetWorthItem;
use App\Models\Quote;
use App\Models\QuoteComparison;
use App\Models\RealEstate;
use App\Models\RealEstateCost;
use App\Models\RealEstateInvoice;
use App\Models\RealEstateMaintenance;
use App\Models\RealEstateRepair;
use App\Models\RealEstateTenant;
use App\Models\Transaction;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * What external documents (paperless, mail links, mail copies) can be attached to, and who may
 * see them: exactly those who can see the thing they are attached to.
 */
class ExternalLinks
{
    public const TYPES = ['item', 'real_estate', 'real_estate_invoice', 'transaction', 'bookkeeping_entry', 'quote', 'trip', 'career_entry', 'financing', 'vehicle', 'bank_account', 'contact', 'health_entry', 'home_task', 'meter', 'emergency_entry', 'real_estate_tenant', 'net_worth_item', 'real_estate_repair', 'real_estate_maintenance', 'real_estate_cost'];

    /**
     * Mail links from the common mail apps; web mail uses https.
     */
    public const MAIL_SCHEMES = ['https', 'http', 'message', 'mid', 'mailto', 'thunderlink', 'ms-outlook', 'readdle-spark', 'googlegmail'];

    /**
     * The thing a link belongs to, if the user may see it.
     */
    public static function resolve(User $user, int $householdId, string $type, int $id): ?Model
    {
        return match ($type) {
            'item' => Item::query()->forHousehold($householdId)->visibleTo($user)->find($id),
            'real_estate' => RealEstate::query()->visibleTo($user, $householdId)->find($id),
            'real_estate_invoice' => RealEstateInvoice::query()->whereIn('real_estate_id', RealEstate::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            'transaction' => Transaction::where('user_id', $user->id)->where('household_id', $householdId)->find($id),
            'career_entry' => CareerEntry::where('user_id', $user->id)->where('household_id', $householdId)->find($id),
            'bookkeeping_entry' => BookkeepingEntry::where('user_id', $user->id)->where('household_id', $householdId)->find($id),
            'trip' => Trip::query()->visibleTo($user, $householdId)->find($id),
            'quote' => Quote::query()->whereIn('quote_comparison_id', QuoteComparison::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            'financing' => Financing::where('user_id', $user->id)->where('household_id', $householdId)->find($id),
            'bank_account' => BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->find($id),
            'net_worth_item' => NetWorthItem::where('user_id', $user->id)->find($id),
            'emergency_entry' => EmergencyEntry::where('user_id', $user->id)->find($id),
            'health_entry' => HealthEntry::whereHas('profile', fn ($query) => $query->where('user_id', $user->id))->find($id),
            'vehicle' => Vehicle::query()->visibleTo($user, $householdId)->find($id),
            'contact' => Contact::query()->visibleTo($user, $householdId)->find($id),
            'home_task' => HomeTask::where('household_id', $householdId)->find($id),
            'meter' => Meter::where('household_id', $householdId)->find($id),
            'real_estate_tenant' => RealEstateTenant::query()->whereIn('real_estate_id', RealEstate::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            'real_estate_repair' => RealEstateRepair::query()->whereIn('real_estate_id', RealEstate::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            'real_estate_maintenance' => RealEstateMaintenance::query()->whereIn('real_estate_id', RealEstate::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            'real_estate_cost' => RealEstateCost::query()->whereIn('real_estate_id', RealEstate::query()->visibleTo($user, $householdId)->select('id'))->find($id),
            default => null,
        };
    }

    /**
     * Number of documents of a record in the signed-in member's household; one query per kind and request.
     */
    public static function count(string $type, int $id): int
    {
        $householdId = (int) Auth::user()?->currentHousehold()?->id;
        $counts = once(fn (): array => ExternalLink::where('household_id', $householdId)->where('linkable_type', $type)->selectRaw('linkable_id, COUNT(*) as total')->groupBy('linkable_id')->pluck('total', 'linkable_id')->all());

        return (int) ($counts[$id] ?? 0);
    }

    public static function canSee(User $user, ExternalLink $link): bool
    {
        return $link->household_id === $user->currentHousehold()?->id
            && self::resolve($user, $link->household_id, $link->linkable_type, $link->linkable_id) !== null;
    }

    public static function isMailUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url(trim($url), PHP_URL_SCHEME));

        return in_array($scheme, self::MAIL_SCHEMES, true) && mb_strlen($url) <= 2000;
    }

    /**
     * Label of the mail app a link opens.
     */
    public static function mailApp(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return match (true) {
            $scheme === 'message' => 'Apple Mail',
            $scheme === 'thunderlink' => 'Thunderbird',
            $scheme === 'ms-outlook', str_contains($host, 'outlook.'), str_contains($host, 'office.com') => 'Outlook',
            $scheme === 'googlegmail', str_contains($host, 'mail.google.') => 'Gmail',
            $scheme === 'mailto' => __('E-mail'),
            default => $host !== '' ? $host : __('E-mail'),
        };
    }
}
