<?php

namespace App\Support\Paperless;

use App\Models\BankAccount;
use App\Models\BookkeepingEntry;
use App\Models\BusinessProfile;
use App\Models\ExternalLink;
use App\Models\PaperlessInstance;
use App\Models\RealEstate;
use App\Models\RealEstateInvoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Business\BookkeepingCategories;
use App\Support\Business\ReceiptAi;
use App\Support\Finance\FinanceCategories;
use App\Support\Finance\FinanceReceiptAi;
use App\Support\QuickCapture;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Files a document from the paperless inbox as a private expense, a property invoice, a business
 * receipt or a task and links it there – shared by the web inbox and the app.
 */
class PaperlessFiling
{
    /**
     * @return Collection<int, RealEstate>
     */
    public static function realEstates(User $user, int $householdId): Collection
    {
        return RealEstate::query()->visibleTo($user, $householdId)->orderBy('name')->get()->toBase();
    }

    /**
     * @return array<string, string>
     */
    public static function targetLabels(): array
    {
        return ['finance' => __('Private expense'), 'real_estate' => __('Property invoice'), 'business' => __('Business receipt'), 'task' => __('Task')];
    }

    /**
     * Where the document probably belongs: the AI's earlier answer, if it still fits what the
     * member may use, otherwise judged by tags and title.
     *
     * @param  list<string>  $tagNames
     * @param  Collection<int, RealEstate>  $realEstates
     * @param  list<string>  $targets
     * @return array{target: string, real_estate_id: ?int, ai: bool}
     */
    public static function suggestion(int $instanceId, int $documentId, string $title, array $tagNames, Collection $realEstates, array $targets): array
    {
        $remembered = PaperlessClassifierAi::remembered($instanceId, $documentId);

        if ($remembered && in_array($remembered['target'], $targets, true)
            && ($remembered['target'] !== 'real_estate' || $realEstates->contains('id', $remembered['real_estate_id']))) {
            return $remembered + ['ai' => true];
        }

        return PaperlessInbox::suggest($title, $tagNames, $realEstates, $targets) + ['ai' => false];
    }

    /**
     * Rules for the filing form; amounts must already use a decimal point.
     *
     * @param  list<string>  $targets
     * @param  string  $prefix  prefix of the fields, e.g. "form."
     * @return array<string, list<mixed>>
     */
    public static function rules(string $target, array $targets, string $prefix = ''): array
    {
        $needsAmount = $target !== 'task';

        return [
            $prefix.'target' => ['required', Rule::in($targets)],
            $prefix.'description' => ['required', 'string', 'max:255'],
            $prefix.'date' => [Rule::requiredIf($needsAmount), 'nullable', 'date'],
            $prefix.'counterparty' => [Rule::requiredIf(in_array($target, ['finance', 'real_estate'], true)), 'nullable', 'string', 'max:255'],
            $prefix.'amount' => [Rule::requiredIf($needsAmount), 'nullable', 'numeric', 'gt:0', 'max:9999999'],
            $prefix.'vat_amount' => ['nullable', 'numeric', 'min:0', 'lt:'.$prefix.'amount'],
            $prefix.'category' => [Rule::requiredIf($target === 'finance'), 'nullable', Rule::in(array_keys(FinanceCategories::all()))],
            $prefix.'business_category' => [Rule::requiredIf($target === 'business'), 'nullable', fn ($attribute, $value, $fail) => $target !== 'business' || BookkeepingCategories::exists((string) $value, BookkeepingEntry::EXPENSE) ? null : $fail(__('validation.in', ['attribute' => __('Category')]))],
            $prefix.'real_estate_id' => [Rule::requiredIf($target === 'real_estate'), 'nullable', 'integer'],
            $prefix.'account' => ['nullable', 'string'],
            $prefix.'remove_from_inbox' => ['boolean'],
        ];
    }

    /**
     * Creates the booking, invoice, receipt or task and links the paperless document to it.
     *
     * @param  array<string, mixed>  $data  validated by {@see rules()}
     */
    public static function file(User $user, int $householdId, PaperlessInstance $instance, int $documentId, string $documentTitle, array $data): ExternalLink
    {
        return DB::transaction(function () use ($user, $householdId, $instance, $documentId, $documentTitle, $data): ExternalLink {
            [$type, $id] = self::create($user, $householdId, $instance, $data);

            return ExternalLink::create([
                'household_id' => $householdId,
                'created_by' => $user->id,
                'linkable_type' => $type,
                'linkable_id' => $id,
                'kind' => ExternalLink::PAPERLESS,
                'paperless_instance_id' => $instance->id,
                'paperless_document_id' => $documentId,
                'title' => mb_substr($documentTitle ?: $data['description'], 0, 255),
            ]);
        });
    }

    /**
     * Lets the AI read the document; null when it is neither a PDF nor a picture.
     *
     * @return array{date: ?string, counterparty: string, description: string, amount: ?float, vat_amount: ?float, category: ?string}|null
     */
    public static function read(string $target, string $body, string $contentType): ?array
    {
        $mediaType = strtolower(trim(explode(';', $contentType)[0]));

        if (! in_array($mediaType, FinanceReceiptAi::MEDIA_TYPES, true)) {
            return null;
        }

        if ($target === 'business') {
            $result = app(ReceiptAi::class)->read($body, $mediaType, BookkeepingEntry::EXPENSE);

            return ['date' => $result['booked_on'], 'counterparty' => $result['counterparty'], 'description' => $result['description'], 'amount' => $result['amount'], 'vat_amount' => $result['vat_amount'], 'category' => $result['category']];
        }

        $result = app(FinanceReceiptAi::class)->read($body, $mediaType);

        return ['date' => $result['booked_on'], 'counterparty' => $result['counterparty'], 'description' => $result['purpose'], 'amount' => $result['amount'], 'vat_amount' => null, 'category' => $result['category']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: int}
     */
    private static function create(User $user, int $householdId, PaperlessInstance $instance, array $data): array
    {
        $amount = $data['target'] !== 'task' ? round((float) $data['amount'], 2) : 0.0;
        $counterparty = trim((string) ($data['counterparty'] ?? ''));

        return match ($data['target']) {
            'finance' => ['transaction', self::createTransaction($user, $householdId, $data, $amount)->id],
            'real_estate' => ['real_estate_invoice', RealEstateInvoice::create([
                'real_estate_id' => (self::realEstates($user, $householdId)->firstWhere('id', (int) $data['real_estate_id']) ?? abort(404))->id,
                'created_by' => $user->id,
                'vendor' => $counterparty,
                'invoice_date' => $data['date'],
                'amount' => $amount,
                'tax_treatment' => 'auto',
                'notes' => trim($data['description']),
            ])->id],
            'business' => ['bookkeeping_entry', BookkeepingEntry::create([
                'user_id' => $user->id,
                'household_id' => $householdId,
                'kind' => BookkeepingEntry::EXPENSE,
                'booked_on' => $data['date'],
                'description' => trim($data['description']),
                'counterparty' => $counterparty ?: null,
                'category' => $data['business_category'],
                'amount' => $amount,
                'vat_amount' => (BusinessProfile::where('user_id', $user->id)->first()->small_business ?? true) ? 0 : round((float) ($data['vat_amount'] ?? 0), 2),
            ])->id],
            default => ['item', (QuickCapture::task($user, $householdId, $data['description'], private: ! $instance->shared) ?? abort(422))->id],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function createTransaction(User $user, int $householdId, array $data, float $amount): Transaction
    {
        $account = ctype_digit((string) ($data['account'] ?? ''))
            ? (BankAccount::where('user_id', $user->id)->where('household_id', $householdId)->find((int) $data['account']) ?? abort(404))
            : BankAccount::firstOrCreate(['user_id' => $user->id, 'household_id' => $householdId, 'name' => __('Cash wallet')]);

        return Transaction::create([
            'household_id' => $householdId,
            'user_id' => $user->id,
            'bank_account_id' => $account->id,
            'booked_on' => $data['date'],
            'amount' => -$amount,
            'counterparty' => trim((string) $data['counterparty']),
            'purpose' => trim($data['description']),
            'category' => $data['category'],
            'category_locked' => true,
            'import_hash' => sha1('paperless|'.Str::uuid()),
        ]);
    }
}
