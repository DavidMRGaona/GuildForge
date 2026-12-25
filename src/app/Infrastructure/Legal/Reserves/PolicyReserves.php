<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;

/**
 * The text the core keeps for each module until the module publishes its own pieces (core#1285). One line
 * per module: when a module declares its pieces (core#1278) its text wins and its line is deleted here with
 * its class. A module that keeps nothing about people (`keepsNoPersonalData()`) needs no line.
 *
 * Reserves are first-party code: they follow the same rules as any module's pieces and are read through
 * the same checks, so one that breaks them is left out, warned once a day, and the module is listed as
 * without text.
 *
 * No reserve is deleted before core#1288 (the copy saved of what a module said while it is off) and until
 * the version of the module that brings its pieces is required: with an older version, or with the module
 * off, the policy would lose what the reserve says.
 */
final class PolicyReserves
{
    /** Said by memberships and the treasury alike: a line said twice is said once */
    public const string FISCAL_RETENTION = '<strong>Datos fiscales y contables:</strong> Los que la ley obliga a conservar, como mínimo 6 años conforme al Código de Comercio.';

    /** @var array<string, class-string<PrivacyPolicyPiecesInterface>> */
    private const array BY_MODULE = [
        'achievements' => AchievementsReserve::class,
        'announcements' => AnnouncementsReserve::class,
        'channel-notifications' => ChannelNotificationsReserve::class,
        'contacts' => ContactsReserve::class,
        'cookie-consent' => CookieConsentReserve::class,
        'event-registrations' => EventRegistrationsReserve::class,
        'forum' => ForumReserve::class,
        'game-tables' => GameTablesReserve::class,
        'inventory' => InventoryReserve::class,
        'memberships' => MembershipsReserve::class,
        'newsletter' => NewsletterReserve::class,
        'surveys' => SurveysReserve::class,
        'tournaments' => TournamentsReserve::class,
        'transparency' => TransparencyReserve::class,
        'treasury' => TreasuryReserve::class,
        'venue-bookings' => VenueBookingsReserve::class,
    ];

    /**
     * @return class-string<PrivacyPolicyPiecesInterface>|null
     */
    public static function classFor(string $module): ?string
    {
        return self::BY_MODULE[$module] ?? null;
    }

    /**
     * @return list<string> the modules that have a reserve, sorted
     */
    public static function modules(): array
    {
        return array_keys(self::BY_MODULE);
    }
}
