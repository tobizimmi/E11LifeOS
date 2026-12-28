<?php

namespace App\Support\Security;

use App\Models\Attachment;
use App\Models\Collection;
use App\Models\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Collections that belong to the protected areas (contracts from the start, others by choice). Their
 * names stay visible like the names of the areas; what is in them opens and shows only while the areas
 * are open: RequireVault asks on their pages, Item::visibleTo() leaves the entries out everywhere else.
 */
class ProtectedCollections
{
    /** Stands for such a collection where the vault looks for names of routes; part of the finances. */
    public const NAME = 'contracts.collection';

    /**
     * Whether the entries must be left out of what this request shows to the member.
     */
    public static function areClosed(User $user): bool
    {
        if (! Vault::isShownTo($user) || ! Vault::on($user)) {
            return false;
        }

        $key = 'vault.collections_closed.'.$user->id;
        $known = request()->attributes->get($key);

        if (! is_bool($known)) {
            $known = Collection::where('protected', true)->exists() && ! Vault::isOpen($user);
            request()->attributes->set($key, $known);
        }

        return $known;
    }

    /**
     * Whether a page, a request of the app or one of the Livewire components shows such a collection.
     *
     * @param  list<array<string, mixed>>  $snapshots
     */
    public static function areIn(Request $request, array $snapshots): bool
    {
        $route = $request->route();
        $name = Str::after((string) $route?->getName(), 'api.v1.');
        $collections = [];
        $items = [];

        if ($route !== null && Str::is('collections.*', $name)) {
            $collections[] = self::id($route->parameter('collection'));
        } elseif ($route !== null && Str::is('items.*', $name)) {
            $items[] = self::id($route->parameter('item'));
        } elseif ($route !== null && Str::is('attachments.*', $name)) {
            $items[] = Attachment::whereKey(self::id($route->parameter('attachment')))->value('item_id');
        }

        foreach ($snapshots as $snapshot) {
            $collections[] = self::id($snapshot['data']['collectionId'] ?? null);
            $items[] = self::id($snapshot['data']['itemId'] ?? null);
        }

        $items = array_filter($items);
        $collections = array_filter([...$collections, ...($items === [] ? [] : Item::whereIn('id', $items)->whereNotNull('collection_id')->pluck('collection_id')->all())]);

        return $collections !== [] && Collection::where('protected', true)->whereIn('id', $collections)->exists();
    }

    /**
     * Whether an address leads to such a collection or to one of its entries.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function leadsTo(string $routeName, array $parameters): bool
    {
        return match ($routeName) {
            'collections.show' => Collection::whereKey((int) ($parameters['collection'] ?? 0))->where('protected', true)->exists(),
            'items.show' => Collection::where('protected', true)->whereIn('id', Item::whereKey((int) ($parameters['item'] ?? 0))->select('collection_id'))->exists(),
            default => false,
        };
    }

    private static function id(mixed $value): int
    {
        return $value instanceof Model ? (int) $value->getKey() : (is_scalar($value) ? (int) $value : 0);
    }
}
