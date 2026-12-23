<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Domain\Enums\UserRole;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserEmailVerified;
use App\Domain\Events\UserRestored;
use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Concerns\DeletesCloudinaryImages;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Scopes\WithoutBots;
use App\Infrastructure\Seo\CloudinaryImageUrlBuilder;
use App\Notifications\Contracts\NamesMailRecipient;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @property string $id
 * @property string $name
 * @property string|null $display_name
 * @property string $email
 * @property string|null $pending_email
 * @property string $password
 * @property string|null $avatar_public_id
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $anonymized_at
 * @property string|null $bot_key `<module>.<name>` of the module owning a bot account (core#863); null for people
 * @property string|null $session_seal what each session must hold to stay signed in (core#768); null for an account that never had one
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class UserModel extends Authenticatable implements FilamentUser, HasAvatar, MustVerifyEmail
{
    use DeletesCloudinaryImages;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasUuids;
    use Notifiable;
    use SoftDeletes;
    use StoresInstantsInStorageTimezone;

    private const int PANEL_AVATAR_SIZE = 64;

    /**
     * Deactivating (soft deleting), restoring and verifying the address tell the modules after the
     * commit, wherever they happen: site, panel, commands or code. A permanent deletion does not.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new WithoutBots);

        static::deleted(static function (self $user): void {
            if ($user->isForceDeleting()) {
                return;
            }

            $userId = (string) $user->getKey();
            DB::afterCommit(static function () use ($userId): void {
                Event::dispatch(new UserDeactivated($userId));
            });
        });

        static::restored(static function (self $user): void {
            $userId = (string) $user->getKey();
            DB::afterCommit(static function () use ($userId): void {
                Event::dispatch(new UserRestored($userId));
            });
        });

        // On saved, not updated: the panel also creates accounts already verified
        static::saved(static function (self $user): void {
            if (! $user->justVerifiedItsAddress()) {
                return;
            }

            $userId = (string) $user->getKey();
            DB::afterCommit(static function () use ($userId): void {
                self::announceVerifiedAddress($userId);
            });
        });
    }

    /**
     * Listeners are the modules' and run while the person follows the link or somebody creates the account:
     * one that throws is logged, by its class alone since the message may carry the address, and never
     * undoes nor hides the verification.
     */
    private static function announceVerifiedAddress(string $userId): void
    {
        try {
            Event::dispatch(new UserEmailVerified($userId));
        } catch (Throwable $exception) {
            Log::error('A listener of UserEmailVerified failed', [
                'user_id' => $userId,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * Whether the save being announced verified the address the account has now: it had none verified, or
     * the pending one was confirmed and took its place. Reads the values before the save, so it only
     * answers inside a `saved` listener.
     */
    private function justVerifiedItsAddress(): bool
    {
        if ($this->email_verified_at === null) {
            return false;
        }

        if ($this->getOriginal('email_verified_at') === null) {
            return true;
        }

        $confirmed = $this->getOriginal('pending_email');

        return is_string($confirmed)
            && $this->pending_email === null
            && $this->isDirty('email')
            && $this->email === strtolower($confirmed);
    }

    /** @var array<string> */
    protected array $cloudinaryImageFields = ['avatar_public_id'];

    /**
     * Profile pictures are never chosen from the media library, so never shared: they go without asking it.
     */
    protected function letGoOfCloudinaryImage(string $path): void
    {
        resolve(ProfilePictureReleaser::class)->release($path);
    }

    /**
     * The table associated with the model.
     */
    protected $table = 'users';

    /**
     * The attributes that are mass-assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'name',
        'display_name',
        'email',
        'pending_email',
        'password',
        'avatar_public_id',
        'anonymized_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_seal',
    ];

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
            'anonymized_at' => 'datetime',
        ];
    }

    /**
     * The panel opens for admin.access from any role, never for a role name: Filament, the
     * maintenance bypass and UserService::canAccessPanel() must give the same answer. A bot never opens it.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        // A bot never signs in (core#863), whatever it was given by hand
        if ($this->isBot()) {
            return false;
        }

        return app(AuthorizationServiceInterface::class)->can($this, 'admin.access');
    }

    /**
     * The panel shows the picture uploaded in the public profile; without one Filament draws
     * the initials. 64px covers the 32px avatar of the top bar on high-density screens.
     */
    public function getFilamentAvatarUrl(): ?string
    {
        if ($this->avatar_public_id === null || $this->avatar_public_id === '') {
            return null;
        }

        return app(CloudinaryImageUrlBuilder::class)->avatar($this->avatar_public_id, self::PANEL_AVATAR_SIZE);
    }

    /**
     * Mail goes to the account's address unless the notification implements NamesMailRecipient:
     * VerifyPendingEmailNotification must reach the new address, or anyone could confirm an
     * address they do not own from their current inbox.
     */
    public function routeNotificationForMail(?Notification $notification = null): string
    {
        if ($notification instanceof NamesMailRecipient) {
            return $notification->mailRecipient();
        }

        return $this->email;
    }

    /**
     * Bot accounts too (core#863): `UserModel::query()->withBots()`.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithBots(Builder $query): Builder
    {
        return $query->withoutGlobalScope(WithoutBots::class);
    }

    /** Whether the account is a bot rather than a person (core#863) */
    public function isBot(): bool
    {
        return $this->bot_key !== null;
    }

    /**
     * Whether the administrator role is in force for the account: through the authorization
     * service, so an administrator role paused for want of two-factor authentication (core#772)
     * counts as not held, like everywhere else. Code that must tell a stored administrator apart
     * (an account others may not manage) reads the stored roles instead.
     */
    public function isAdmin(): bool
    {
        return app(AuthorizationServiceInterface::class)->hasRole($this, UserRole::Admin->value);
    }

    /**
     * @return BelongsToMany<RoleModel, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            RoleModel::class,
            'user_role',
            'user_id',
            'role_id'
        )->withTimestamps();
    }

    /**
     * @return HasMany<RoleAuditEntryModel, $this>
     */
    public function roleAuditEntries(): HasMany
    {
        return $this->hasMany(RoleAuditEntryModel::class, 'user_id');
    }

    /**
     * Impersonations of this account (it was the one viewed).
     *
     * @return HasMany<ImpersonationLogEntryModel, $this>
     */
    public function impersonationsAsTarget(): HasMany
    {
        return $this->hasMany(ImpersonationLogEntryModel::class, 'target_id');
    }

    /**
     * Impersonations this account made (it was the administrator).
     *
     * @return HasMany<ImpersonationLogEntryModel, $this>
     */
    public function impersonationsAsImpersonator(): HasMany
    {
        return $this->hasMany(ImpersonationLogEntryModel::class, 'impersonator_id');
    }

    /**
     * Normalize email to lowercase to ensure case-insensitive lookups on PostgreSQL.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower($value),
        );
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
