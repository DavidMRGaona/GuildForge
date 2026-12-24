<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyEnumeration;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Legal\Pieces\ChannelNotificationsPieces;
use Tests\Support\Legal\Pieces\ContactsPieces;
use Tests\Support\Legal\Pieces\CookieConsentPieces;
use Tests\Support\Legal\Pieces\EventRegistrationsPieces;
use Tests\Support\Legal\Pieces\ForumPieces;
use Tests\Support\Legal\Pieces\GameTablesPieces;
use Tests\Support\Legal\Pieces\MembershipsPieces;
use Tests\Support\Legal\Pieces\NewsletterPieces;
use Tests\Support\Legal\Pieces\SurveysPieces;
use Tests\Support\Legal\Pieces\TournamentsPieces;
use Tests\Support\Legal\Pieces\VenueBookingsPieces;
use Tests\TestCase;

/**
 * The two sites the owner saw as examples (core#1278), put together from the pieces of their modules: what
 * the gaps of the core read in each. Modules without pieces in these tests (inventory, achievements,
 * transparency, link-page, announcements) are not in the examples.
 */
final class PrivacyPolicyPiecesExamplesTest extends TestCase
{
    /** @var array<string, class-string> */
    private const array PIECES = [
        'channel-notifications' => ChannelNotificationsPieces::class,
        'contacts' => ContactsPieces::class,
        'cookie-consent' => CookieConsentPieces::class,
        'event-registrations' => EventRegistrationsPieces::class,
        'forum' => ForumPieces::class,
        'game-tables' => GameTablesPieces::class,
        'memberships' => MembershipsPieces::class,
        'newsletter' => NewsletterPieces::class,
        'surveys' => SurveysPieces::class,
        'tournaments' => TournamentsPieces::class,
        'venue-bookings' => VenueBookingsPieces::class,
    ];

    /**
     * @param  list<string>  $modules
     * @return array<string, list<string>> slot => the phrases of the modules, in the order the core reads them
     */
    private function slots(array $modules): array
    {
        $registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);

        foreach ($modules as $module) {
            $registry->register(self::PIECES[$module], $module);
        }

        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn(new ModulesNotRunningDTO([], []));
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        $set = $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read();
        $this->assertSame([], $set->unreadable);

        $phrases = [];

        // The core reads the modules by name and each one's phrases by its own order
        foreach ($set->modules as $pieces) {
            foreach ($pieces->listItems as $item) {
                $phrases[$item->slot->value][] = $item->text;
            }
        }

        return $phrases;
    }

    /**
     * @param  array<string, list<string>>  $slots
     */
    private function reads(array $slots, PolicyListSlot $slot, bool $alternatives = false): string
    {
        return PolicyEnumeration::join($slots[$slot->value] ?? [], 'es', $alternatives);
    }

    #[Test]
    public function the_first_example_reads_like_this(): void
    {
        $slots = $this->slots(['forum', 'memberships', 'contacts', 'surveys', 'venue-bookings', 'cookie-consent', 'newsletter', 'game-tables', 'channel-notifications', 'event-registrations']);

        $this->assertSame('eventos y mesas', $this->reads($slots, PolicyListSlot::Places));
        $this->assertSame('sus reservas', $this->reads($slots, PolicyListSlot::Bookings));
        $this->assertSame('inscripciones, mesas y reservas', $this->reads($slots, PolicyListSlot::Participation));
        $this->assertSame('se inscriben en una actividad o responden a una encuesta', $this->reads($slots, PolicyListSlot::GuestOrigins, true));
        $this->assertSame('sus inscripciones, su ficha de socio y sus reservas', $this->reads($slots, PolicyListSlot::Notes));
        $this->assertSame('inscripciones, respuestas a encuestas y reservas', $this->reads($slots, PolicyListSlot::OwnRecords));
        $this->assertSame('los contactos y las encuestas', $this->reads($slots, PolicyListSlot::ManagedThings));
        $this->assertSame('publicaciones y respuestas a encuestas', $this->reads($slots, PolicyListSlot::Written));
        $this->assertSame('inscripciones, suspensiones del foro, cuotas, la fecha elegida en una encuesta o reservas', $this->reads($slots, PolicyListSlot::MandatoryNotices, true));
        $this->assertSame('envío del boletín', $this->reads($slots, PolicyListSlot::Processors));
        $this->assertSame('su elección sobre las cookies', $this->reads($slots, PolicyListSlot::NavigationData));
        $this->assertSame('se crea un tema del foro en una categoría que ella elija o abre una encuesta general', $this->reads($slots, PolicyListSlot::Announced, true));
        $this->assertSame('termina la mesa', $this->reads($slots, PolicyListSlot::DuplicateGuardEnds));
    }

    #[Test]
    public function the_second_example_reads_like_this(): void
    {
        $slots = $this->slots(['surveys', 'tournaments', 'forum', 'memberships', 'cookie-consent', 'contacts', 'newsletter', 'event-registrations']);

        $this->assertSame('eventos y torneos', $this->reads($slots, PolicyListSlot::Places));
        $this->assertArrayNotHasKey(PolicyListSlot::Bookings->value, $slots);
        $this->assertSame('inscripciones y torneos', $this->reads($slots, PolicyListSlot::Participation));
        $this->assertSame('sus inscripciones y su ficha de socio', $this->reads($slots, PolicyListSlot::Notes));
        $this->assertSame('inscripciones y respuestas a encuestas', $this->reads($slots, PolicyListSlot::OwnRecords));
        $this->assertSame('los contactos, las encuestas y los torneos', $this->reads($slots, PolicyListSlot::ManagedThings));
        $this->assertSame('inscripciones, suspensiones del foro, cuotas o la fecha elegida en una encuesta', $this->reads($slots, PolicyListSlot::MandatoryNotices, true));
        $this->assertSame('empieza el torneo', $this->reads($slots, PolicyListSlot::DuplicateGuardEnds));
        $this->assertSame('publicaciones y respuestas a encuestas', $this->reads($slots, PolicyListSlot::Written));
        $this->assertSame('se inscriben en una actividad o responden a una encuesta', $this->reads($slots, PolicyListSlot::GuestOrigins, true));
    }
}
