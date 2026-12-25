<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Pieces\PrivacyPolicyPiecesReader;
use App\Infrastructure\Legal\Reserves\ChannelNotificationsReserve;
use App\Infrastructure\Legal\Reserves\ContactsReserve;
use App\Infrastructure\Legal\Reserves\CookieConsentReserve;
use App\Infrastructure\Legal\Reserves\EventRegistrationsReserve;
use App\Infrastructure\Legal\Reserves\ForumReserve;
use App\Infrastructure\Legal\Reserves\GameTablesReserve;
use App\Infrastructure\Legal\Reserves\MembershipsReserve;
use App\Infrastructure\Legal\Reserves\NewsletterReserve;
use App\Infrastructure\Legal\Reserves\SurveysReserve;
use App\Infrastructure\Legal\Reserves\TournamentsReserve;
use App\Infrastructure\Legal\Reserves\VenueBookingsReserve;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use stdClass;
use Tests\Support\Legal\EmptyPieces;
use Tests\Support\Legal\LocaleAwarePieces;
use Tests\TestCase;

/**
 * The contract checked with what the template says today for modules of every shape (core#1278): hard ones
 * (game-tables, forum), easy ones (contacts, cookie-consent), ones that only fill gaps (event-registrations,
 * tournaments, venue-bookings, surveys, newsletter) and ones with a text of their own around a gap
 * (channel-notifications, memberships).
 */
final class PrivacyPolicyPiecesReaderTest extends TestCase
{
    /** @var array<string, class-string> */
    private const array EXAMPLES = [
        'channel-notifications' => ChannelNotificationsReserve::class,
        'contacts' => ContactsReserve::class,
        'cookie-consent' => CookieConsentReserve::class,
        'event-registrations' => EventRegistrationsReserve::class,
        'forum' => ForumReserve::class,
        'game-tables' => GameTablesReserve::class,
        'memberships' => MembershipsReserve::class,
        'newsletter' => NewsletterReserve::class,
        'surveys' => SurveysReserve::class,
        'tournaments' => TournamentsReserve::class,
        'venue-bookings' => VenueBookingsReserve::class,
    ];

    private PrivacyPolicyPiecesRegistryInterface $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);
        // Hermetic: which modules run is read from the database elsewhere
        $this->useModules(new ModulesNotRunningDTO([], []));
    }

    private function read(): PolicyPiecesSetDTO
    {
        return $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read();
    }

    private function registerExamples(): void
    {
        foreach (self::EXAMPLES as $module => $class) {
            $this->registry->register($class, $module);
        }
    }

    #[Test]
    public function the_modules_that_say_something_are_read_sorted_by_name_and_each_orders_its_own(): void
    {
        $this->registry->register(GameTablesReserve::class, 'game-tables');
        $this->registry->register(ContactsReserve::class, 'contacts');
        $this->registry->register(ForumReserve::class, 'forum');

        $set = $this->read();

        $this->assertTrue($set->isComplete());
        $this->assertSame(['contacts', 'forum', 'game-tables'], array_map(static fn (PolicyPiecesDTO $pieces): string => $pieces->module, $set->modules));
        $this->assertSame(['game-tables.directors', 'game-tables.history'], array_map(static fn (PolicyUseDTO $use): string => $use->key, $set->forModule('game-tables')->uses ?? []));
        $this->assertNull($set->forModule('inventory'));
    }

    #[Test]
    public function every_slot_is_used_by_one_of_the_modules_written_against_the_contract(): void
    {
        $this->registerExamples();

        $used = [];

        foreach ($this->read()->modules as $pieces) {
            foreach ($pieces->listItems as $item) {
                $used[$item->slot->value] = true;
            }
        }

        foreach (PolicyListSlot::cases() as $slot) {
            $this->assertArrayHasKey($slot->value, $used, 'Nobody uses the slot '.$slot->value.': take it out of the contract.');
        }
    }

    #[Test]
    public function the_examples_are_all_readable_and_complete(): void
    {
        $this->registerExamples();

        $set = $this->read();

        $this->assertSame([], $set->unreadable);
        $this->assertSame(array_keys(self::EXAMPLES), array_map(static fn (PolicyPiecesDTO $pieces): string => $pieces->module, $set->modules));
    }

    #[Test]
    public function a_phrase_the_modules_say_alike_is_the_common_one_of_the_slot(): void
    {
        $this->registerExamples();

        foreach ($this->read()->modules as $pieces) {
            foreach ($pieces->listItems as $item) {
                $common = $item->slot->commonPhrase();

                // Where the slot has a common phrase and a module says the same thing, it says it with those words
                if ($common !== null && in_array($item->text, ['inscripciones', 'sus inscripciones', 'se inscriben en una actividad'], true)) {
                    $this->assertSame($common, $item->text, $pieces->module.' words '.$item->slot->value.' its own way.');
                }
            }
        }
    }

    #[Test]
    public function two_classes_of_one_module_are_merged_and_sorted(): void
    {
        $this->registry->registerMany([ContactsReserve::class, ContactsExtraPieces::class], 'contacts');

        $pieces = $this->read()->forModule('contacts');

        $this->assertSame(['contacts.archive', 'contacts.people'], array_map(static fn (PolicyUseDTO $use): string => $use->key, $pieces->uses ?? []));
        $this->assertSame(['los acuerdos', 'los contactos'], array_map(static fn (PolicyListItemDTO $item): string => $item->text, $pieces->listItems ?? []));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenPieces(): iterable
    {
        yield 'a class that is not of the contract' => [stdClass::class, 'contract'];
        yield 'a class that throws' => [ThrowingPieces::class, 'build'];
        yield 'a text that is too long' => [TooLongPieces::class, 'invalid'];
        yield 'markup in a text' => [MarkupPieces::class, 'invalid'];
        yield 'a text without its full stop' => [NoFullStopPieces::class, 'invalid'];
        yield 'a translation key nobody translated' => [UntranslatedPieces::class, 'invalid'];
        yield 'a key of another module' => [ForeignKeyPieces::class, 'owner'];
        yield 'a repeated key' => [RepeatedKeyPieces::class, 'duplicate'];
        yield 'something that is not a piece in the list' => [WrongShapePieces::class, 'shape'];
        yield 'too many phrases in a slot' => [TooManyItemsPieces::class, 'too_many'];
        yield 'a line of retention without its label' => [NoLabelPieces::class, 'retention_label'];
        yield 'a class that says nothing' => [EmptyPieces::class, 'empty'];
        yield 'a class that is not there' => ['Nobody\\Nowhere\\Gone', 'build'];
    }

    #[DataProvider('brokenPieces')]
    #[Test]
    public function a_module_with_anything_wrong_says_nothing_and_is_unreadable_and_the_class_to_blame_is_named(string $class, string $reason): void
    {
        Log::shouldReceive('warning')->withArgs(static fn (string $message, array $context): bool => ($context['module'] ?? null) === 'forum' && ($context['reason'] ?? null) === $reason && ($context['class'] ?? null) === $class && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret detail'))->once();
        $this->registry->register(ContactsReserve::class, 'contacts');
        $this->registry->register($class, 'forum'); // @phpstan-ignore argument.type

        $set = $this->read();

        $this->assertFalse($set->isComplete());
        $this->assertSame(['forum'], $set->unreadable);
        $this->assertSame(['class' => $class, 'reason' => $reason], array_diff_key($set->problems['forum'], ['detail' => true]));
        // An invalid piece says which field and which rule: never its text
        $this->assertSame($reason === 'invalid', isset($set->problems['forum']['detail']));
        // The module with a part missing contributes nothing, not even what was valid. Another module is unaffected
        $this->assertNull($set->forModule('forum'));
        $this->assertNotNull($set->forModule('contacts'));
    }

    /**
     * One forgotten among others that do say something is a part missing all the same.
     */
    #[Test]
    public function a_class_that_says_nothing_is_named_even_among_others_that_do(): void
    {
        $this->registry->registerMany([ForumReserve::class, EmptyPieces::class], 'forum');

        $set = $this->read();

        $this->assertSame(['class' => EmptyPieces::class, 'reason' => 'empty'], $set->problems['forum']);
        $this->assertNull($set->forModule('forum'));
    }

    #[Test]
    public function the_class_to_blame_is_the_one_that_tips_a_repeated_key_or_a_limit(): void
    {
        $this->registry->registerMany([ForumReserve::class, ForumRepeatsPieces::class], 'forum');

        $set = $this->read();

        $this->assertSame(['class' => ForumRepeatsPieces::class, 'reason' => 'duplicate'], $set->problems['forum']);
    }

    #[Test]
    public function a_module_marked_unreadable_by_its_provider_is_unreadable_even_with_valid_pieces(): void
    {
        $this->registry->register(ForumReserve::class, 'forum');
        $this->registry->markUnreadable('forum', 'contradiction');

        $set = $this->read();

        $this->assertSame(['forum'], $set->unreadable);
        $this->assertSame('contradiction', $set->problems['forum']['reason']);
        $this->assertNull($set->forModule('forum'));
    }

    #[Test]
    public function a_running_module_that_offers_nothing_and_does_not_say_it_keeps_nothing_is_named(): void
    {
        $this->registry->register(ContactsReserve::class, 'contacts');
        $this->registry->markUndeclared('inventory');
        $this->registry->markUndeclared('transparency');

        $set = $this->read();

        $this->assertTrue($set->isComplete());
        $this->assertSame(['inventory', 'transparency'], $set->undeclared);
    }

    #[Test]
    public function an_unreadable_module_is_not_also_taken_for_undeclared(): void
    {
        $this->registry->markUndeclared('inventory');
        $this->registry->markUnreadable('inventory');

        $set = $this->read();

        $this->assertSame(['inventory'], $set->unreadable);
        $this->assertSame([], $set->undeclared);
    }

    #[Test]
    public function an_enabled_module_that_did_not_load_makes_the_set_incomplete_and_is_named(): void
    {
        $this->registry->register(ContactsReserve::class, 'contacts');
        $this->useModules(new ModulesNotRunningDTO(['newsletter'], ['forum']));

        $set = $this->read();

        $this->assertFalse($set->isComplete());
        $this->assertSame(['forum'], $set->broken);
        $this->assertSame(['newsletter'], $set->inactive);
        $this->assertSame([], $set->unreadable);
    }

    #[Test]
    public function a_module_that_is_not_running_is_never_said_to_be_undeclared(): void
    {
        $this->registry->markUndeclared('newsletter');
        $this->useModules(new ModulesNotRunningDTO(['newsletter'], []));

        $set = $this->read();

        $this->assertTrue($set->isComplete());
        $this->assertSame([], $set->undeclared);
        $this->assertSame(['newsletter'], $set->inactive);
    }

    #[Test]
    public function when_the_installed_modules_cannot_be_read_the_set_is_not_complete(): void
    {
        Log::shouldReceive('warning')->withArgs(static fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'modules' && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret detail'))->once();
        $this->registry->register(ContactsReserve::class, 'contacts');
        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andThrow(new RuntimeException('secret detail'));
        // The scoped instances go first: forgetting them afterwards would take the mock too
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        $set = $this->read();

        $this->assertFalse($set->isComplete());
        $this->assertNotNull($set->forModule('contacts'));
    }

    #[Test]
    public function a_module_that_goes_away_leaves_nothing_behind(): void
    {
        $this->registry->register(ForumReserve::class, 'forum');
        $this->registry->markUnreadable('forum');
        $this->registry->markUndeclared('forum');

        $this->registry->unregisterModule('forum');

        $set = $this->read();
        $this->assertSame([], $set->unreadable);
        $this->assertSame([], $set->undeclared);
        $this->assertSame([], $set->modules);
    }

    #[Test]
    public function two_modules_registering_one_class_make_the_second_unreadable(): void
    {
        $this->registry->register(ContactsReserve::class, 'contacts');
        $this->registry->register(ContactsReserve::class, 'inventory');

        $this->assertSame(['inventory'], $this->read()->unreadable);
    }

    #[Test]
    public function it_reads_once_per_scope_whatever_the_language(): void
    {
        $this->registry->register(ContactsReserve::class, 'contacts');
        $reader = $this->app->make(PrivacyPolicyPiecesReaderInterface::class);
        $original = $this->app->getLocale();

        $spanish = $reader->read();
        $this->assertSame($spanish, $reader->read());

        $this->app->setLocale('en');
        $this->assertSame($spanish, $reader->read());
        $this->app->setLocale($original);
    }

    #[Test]
    public function it_reads_in_spanish_whatever_the_language_of_the_request(): void
    {
        $this->registry->register(LocaleAwarePieces::class, 'contacts');
        $this->app->setLocale('en');

        $pieces = $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read()->forModule('contacts');

        $this->assertNotNull($pieces);
        $this->assertSame('Lo que se lee en es.', $pieces->recipients[0]->text);
        $this->assertSame('en', $this->app->getLocale(), 'The language of the request is left as it was');
    }

    private function useModules(ModulesNotRunningDTO $modules): void
    {
        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn($modules);
        // The scoped instances go first: forgetting them afterwards would take the mock too
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);
    }
}

final class ContactsExtraPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [new PolicyUseDTO('contacts.archive', 'Archivo', 'Datos.', 'Base.', [PersonalDataLegalBasis::LegitimateInterests], 'No.', 'Siempre.', 5)];
    }

    public function listItems(): array
    {
        return [new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'los acuerdos', 1)];
    }
}

final class ThrowingPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        throw new RuntimeException('secret detail');
    }
}

final class TooLongPieces extends AbstractPrivacyPolicyPieces
{
    public function recipients(): array
    {
        return [new PolicyLineDTO('A'.str_repeat('a', PolicyLineDTO::MAX_LENGTH).'.')];
    }
}

final class MarkupPieces extends AbstractPrivacyPolicyPieces
{
    public function recipients(): array
    {
        return [new PolicyLineDTO('Secret detail <script>alert(1)</script>.')];
    }
}

final class NoFullStopPieces extends AbstractPrivacyPolicyPieces
{
    public function recipients(): array
    {
        return [new PolicyLineDTO('Sin punto final')];
    }
}

final class UntranslatedPieces extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        return [new PolicyListItemDTO(PolicyListSlot::Places, 'forum::policy.title')];
    }
}

final class NoLabelPieces extends AbstractPrivacyPolicyPieces
{
    public function retention(): array
    {
        return [new PolicyLineDTO('Mientras exista la cuenta.')];
    }
}

final class ForeignKeyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [self::use('contacts.people')];
    }

    public static function use(string $key): PolicyUseDTO
    {
        return new PolicyUseDTO($key, 'Uso', 'Datos.', 'Base.', [PersonalDataLegalBasis::Contract], 'No.', 'Siempre.');
    }
}

final class RepeatedKeyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [ForeignKeyPieces::use('forum.posts'), ForeignKeyPieces::use('forum.posts')];
    }
}

final class ForumRepeatsPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [ForeignKeyPieces::use('forum.posts')];
    }
}

final class WrongShapePieces extends AbstractPrivacyPolicyPieces
{
    public function transfers(): array
    {
        return ['un texto suelto']; // @phpstan-ignore return.type
    }
}

final class TooManyItemsPieces extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        $items = [];

        for ($i = 0; $i <= PrivacyPolicyPiecesReader::MAX_ITEMS_PER_SLOT; $i++) {
            $items[] = new PolicyListItemDTO(PolicyListSlot::Places, 'cosa '.$i);
        }

        return $items;
    }
}
