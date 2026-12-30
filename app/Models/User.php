<?php

namespace App\Models;

use App\Models\Concerns\HasShareTokens;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Addons;
use App\Support\RequestMemo;
use App\Support\Security\SecurityLog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys;
use Spatie\LaravelPasskeys\Models\Concerns\InteractsWithPasskeys;

/**
 * @property array<string, mixed>|null $salary_plan
 * @property array{pinned?: list<string>, hidden?: list<string>, tabs?: list<string>, board?: int|null, start?: array<string, mixed>, day_minutes?: array<string, int>, shopping?: array{standard?: ?int, accepted?: list<int>, declined?: list<int>}, shopping_ask?: int, shopping_push?: int, family_busy?: bool, week_review?: string, week_review_push?: bool, travel?: array{on: bool, mode: string, home?: array{address: string, lat: float, lng: float}}, guide_seen?: list<string>, guide_off?: bool, finance_closed?: string, tree?: array{order?: list<string>, hidden?: list<string>, favorites?: list<int>}, week_sync?: string, level?: string, levels?: array<string, string>, display?: array{text?: string, contrast?: bool}}|null $nav_preferences
 * @property array{topics?: array<string, string>, times?: list<int>, times_asked?: bool, crisis_stock?: string}|null $notification_prefs
 * @property array<string, mixed>|null $focus_data
 * @property array{income: float}|null $estate_prepayment
 * @property array<string, mixed>|null $estate_stress
 * @property array<int, mixed>|null $dashboard_widgets
 */
#[Fillable(['name', 'email', 'password', 'reminder_emails', 'weekly_digest', 'weekly_digest_day', 'weekly_digest_hour', 'morning_briefing', 'morning_briefing_hour', 'weather_place', 'weather_latitude', 'weather_longitude', 'tax_rate', 'tax_children', 'tax_auto_mark', 'postal_address', 'insurance_answers', 'retirement_plan', 'pension_plan', 'salary_plan', 'cashflow_manual_only', 'cashflow_categories', 'career_profile', 'dismissed_subscriptions', 'bank_alerts', 'calendar_feed_options', 'push_quiet_from', 'push_quiet_until', 'push_bundle', 'pushover_all', 'mail_swipe_right', 'mail_swipe_left', 'mail_groups', 'notification_prefs', 'focus_data', 'estate_prepayment', 'estate_stress'])]
#[Hidden(['calendar_token_encrypted', 'password', 'remember_token', 'calendar_token', 'two_factor_secret', 'two_factor_recovery_codes', 'vault_codes'])]
class User extends Authenticatable implements HasPasskeys
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasShareTokens, InteractsWithPasskeys, Notifiable;

    /**
     * Shared items outlive their creator (created_by is nulled), but private ones
     * would become invisible orphans nobody can see or delete — remove them.
     */
    protected static function booted(): void
    {
        // Keeps the address before: the setup of the protected areas must not trust a fresh one (Vault::mailAddress()).
        static::updating(function (User $user): void {
            if ($user->isDirty('email')) {
                SecurityLog::record($user, 'email_changed', details: (string) $user->getOriginal('email'));
            }
        });

        static::deleting(function (User $user) {
            // Files of private pages and unsaved uploads first (the query delete below skips model events).
            Attachment::where('created_by', $user->id)
                ->where(fn ($query) => $query->whereNull('item_id')->orWhereIn('item_id', Item::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->select('id')))
                ->get()
                ->each->delete();

            $privateItems = Item::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE);
            ExternalLink::where('linkable_type', 'item')->whereIn('linkable_id', (clone $privateItems)->select('id'))->get()->each->delete();
            $privateItems->delete();

            // Private properties with their invoices, receipts and document links.
            RealEstate::where('created_by', $user->id)
                ->where('visibility', Item::VISIBILITY_PRIVATE)
                ->get()
                ->each->delete();

            // Mail copies attached to the user's bank bookings (the bookings go with the foreign key cascade).
            ExternalLink::where('linkable_type', 'transaction')->whereIn('linkable_id', Transaction::where('user_id', $user->id)->select('id'))->get()->each->delete();
            ExternalLink::where('linkable_type', 'career_entry')->whereIn('linkable_id', CareerEntry::where('user_id', $user->id)->select('id'))->get()->each->delete();

            // Private recipes too (one by one, so their photos are removed as well).
            Recipe::where('created_by', $user->id)
                ->where('visibility', Item::VISIBILITY_PRIVATE)
                ->get()
                ->each->delete();

            MealPlan::where('created_by', $user->id)
                ->where('visibility', Item::VISIBILITY_PRIVATE)
                ->delete();

            // Private collections go too (their entries are removed by the foreign key cascade).
            Collection::where('created_by', $user->id)
                ->where('visibility', Item::VISIBILITY_PRIVATE)
                ->delete();

            // Private trips (with their document links), vehicles and people.
            Trip::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->get()->each->delete();
            ExpenseGroup::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            WishlistItem::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            Place::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            Learning::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            Space::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            Vehicle::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();
            Contact::where('created_by', $user->id)->where('visibility', Item::VISIBILITY_PRIVATE)->delete();

            // Drafts of recipes, one by one for their photos.
            RecipeDraft::where('user_id', $user->id)->get()->each->delete();

            // Support requests with their files (the rows would go with the foreign key cascade).
            SupportTicket::where('user_id', $user->id)->get()->each->delete();

            // Business receipts are personal files; their rows go with the foreign key cascade.
            Storage::disk(BookkeepingEntry::RECEIPT_DISK)->deleteDirectory('business-receipts/'.$user->id);
            Storage::disk(HealthDocument::DISK)->deleteDirectory(HealthDocument::FOLDER.'/'.$user->id);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'reminder_emails' => 'boolean',
            'push_quiet_from' => 'integer',
            'push_quiet_until' => 'integer',
            'push_bundle' => 'boolean',
            'pushover_all' => 'boolean',
            'dashboard_widgets' => 'array',
            'nav_preferences' => 'array',
            'notification_prefs' => 'array',
            'focus_data' => 'array',
            'estate_prepayment' => 'array',
            'estate_stress' => 'array',
            'presence_at' => 'datetime',
            'insurance_answers' => 'array',
            'dismissed_subscriptions' => 'array',
            'bank_alerts' => 'array',
            'calendar_feed_options' => 'array',
            'retirement_plan' => 'array',
            'pension_plan' => 'array',
            'salary_plan' => 'encrypted:array',
            'mail_groups' => 'boolean',
            'cashflow_manual_only' => 'boolean',
            'cashflow_categories' => 'array',
            'career_profile' => 'encrypted:array',
            'is_admin' => 'boolean',
            'weekly_digest_day' => 'integer',
            'weekly_digest_hour' => 'integer',
            'weekly_digest_sent_at' => 'datetime',
            'morning_briefing_hour' => 'integer',
            'morning_briefing_sent_on' => 'date',
            'weather_latitude' => 'float',
            'weather_longitude' => 'float',
            'tax_rate' => 'float',
            'tax_children' => 'integer',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'vault_enabled_at' => 'datetime',
            'vault_codes' => 'encrypted:array',
            'vault_passkey_only' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'onboarding_dismissed_at' => 'datetime',
        ];
    }

    public function households(): BelongsToMany
    {
        return $this->belongsToMany(Household::class, 'household_members')
            ->withPivot('role', 'joined_at')
            ->withTimestamps();
    }

    public function householdMemberships(): HasMany
    {
        return $this->hasMany(HouseholdMember::class);
    }

    /**
     * @return HasMany<PushSubscription, $this>
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function portfolios(): HasMany
    {
        return $this->hasMany(Portfolio::class)->orderBy('id');
    }

    /**
     * The module is on for the household and allowed for this member.
     */
    public function canUseAddon(string $addon): bool
    {
        return Addons::allowed($this, $addon);
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Whether the user belongs to at least one approved household.
     */
    public function hasApprovedHousehold(): bool
    {
        return $this->households()->whereNotNull('approved_at')->exists();
    }

    /**
     * Whether sign-in must be blocked because every household the user belongs to still waits for
     * admin approval (open self-registration). A user without any household is NOT affected (that is
     * a different case handled elsewhere), and administrators are always exempt.
     */
    public function awaitsHouseholdApproval(): bool
    {
        return ! $this->isAdmin() && RequestMemo::remember('pending:'.$this->getKey(), fn (): bool => $this->households()->exists()
            && ! $this->households()->whereNotNull('approved_at')->exists());
    }

    public function currentHousehold(): ?Household
    {
        /** @var Household|null $household */
        $household = RequestMemo::remember('household:'.$this->getKey(), fn () => $this->households()->first());

        // A copy: what one caller loads or changes on it stays with that caller.
        return $household ? clone $household : null;
    }

    /**
     * Whether the user can use a paperless-ngx instance: their own or one shared with the household.
     */
    public function hasPaperless(): bool
    {
        return RequestMemo::remember('paperless:'.$this->getKey(), fn (): bool => PaperlessInstance::query()->availableTo($this)->exists());
    }

    /**
     * Appends a free-text note to the member's focus notes (capped at 50, newest last).
     */
    public function addFocusNote(string $text): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        $data = $this->focus_data ?? [];
        $notes = array_values(array_filter((array) ($data['notes'] ?? []), 'is_array'));

        if (count($notes) >= 50) {
            return;
        }

        $notes[] = ['id' => (string) Str::random(8), 'text' => mb_substr($text, 0, 2000), 'created' => now()->toDateString()];
        $data['notes'] = $notes;
        $this->forceFill(['focus_data' => $data])->save();
    }

    /**
     * Whether the member opted in to the daily learning-impulse reminder.
     */
    public function wantsImpulseReminder(): bool
    {
        return (bool) (($this->focus_data ?? [])['impulse_reminder'] ?? false);
    }

    /**
     * Signing in needs a second step: an authenticator code or a passkey.
     */
    public function hasSecondFactor(): bool
    {
        return $this->hasTwoFactor() || $this->passkeys()->exists();
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    /**
     * @return list<string>
     */
    protected function shareTokenAttributes(): array
    {
        return ['calendar_token'];
    }
}
