<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyEnumeration;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Pieces\PrivacyPolicyPiecesReader;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use stdClass;
use Tests\Support\Legal\Pieces\ContactsPieces;
use Tests\Support\Legal\Pieces\ForumPieces;
use Tests\Support\Legal\Pieces\GameTablesPieces;
use Tests\Support\Legal\Pieces\NewsletterPieces;
use Tests\Support\Legal\Pieces\SurveysPieces;
use Tests\TestCase;

/**
 * The contract checked with what the template says today for a hard module (game-tables, forum), an easy
 * one (contacts) and two that only list themselves (surveys, newsletter): core#1278.
 */
final class PrivacyPolicyPiecesReaderTest extends TestCase
{
    private PrivacyPolicyPiecesRegistryInterface $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);
        $this->app->forgetScopedInstances();
    }

    private function read(): PolicyPiecesSetDTO
    {
        return $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read();
    }

    #[Test]
    public function the_modules_that_say_something_are_read_sorted_by_name(): void
    {
        $this->registry->register(GameTablesPieces::class, 'game-tables');
        $this->registry->register(ContactsPieces::class, 'contacts');
        $this->registry->register(ForumPieces::class, 'forum');

        $set = $this->read();

        $this->assertTrue($set->isComplete());
        $this->assertSame(['contacts', 'forum', 'game-tables'], array_map(static fn ($pieces): string => $pieces->module, $set->modules));
        $this->assertSame(['game-tables.directors', 'game-tables.registrations', 'game-tables.duplicates'], array_map(static fn (PolicyUseDTO $use): string => $use->key, $set->forModule('game-tables')->uses ?? []));
        $this->assertNull($set->forModule('inventory'));
    }

    #[Test]
    public function every_slot_is_used_by_one_of_the_modules_written_against_the_contract(): void
    {
        $this->registry->registerMany([GameTablesPieces::class], 'game-tables');
        $this->registry->registerMany([ForumPieces::class], 'forum');
        $this->registry->registerMany([ContactsPieces::class], 'contacts');
        $this->registry->registerMany([SurveysPieces::class], 'surveys');
        $this->registry->registerMany([NewsletterPieces::class], 'newsletter');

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
    public function what_modules_list_is_joined_whatever_the_combination(): void
    {
        $this->registry->register(GameTablesPieces::class, 'game-tables');
        $this->registry->register(ForumPieces::class, 'forum');
        $this->registry->register(ContactsPieces::class, 'contacts');

        $features = [];

        foreach ($this->read()->modules as $pieces) {
            foreach ($pieces->listItems as $item) {
                if ($item->slot === PolicyListSlot::Features) {
                    $features[$item->order] = $item->text;
                }
            }
        }

        ksort($features);

        $this->assertSame('las mesas de juego, el foro y los contactos de otras organizaciones', PolicyEnumeration::join(array_values($features)));
        $this->assertSame('el foro', PolicyEnumeration::join([$features[70]]));
        $this->assertSame('el foro y los contactos de otras organizaciones', PolicyEnumeration::join([$features[70], $features[90]]));
    }

    #[Test]
    public function two_classes_of_one_module_are_merged_and_sorted(): void
    {
        $this->registry->registerMany([ContactsPieces::class, NewsletterPieces::class], 'contacts');

        $pieces = $this->read()->forModule('contacts');

        $this->assertSame(['el boletín', 'los contactos de otras organizaciones'], array_values(array_map(
            static fn (PolicyListItemDTO $item): string => $item->text,
            array_filter($pieces->listItems ?? [], static fn (PolicyListItemDTO $item): bool => $item->slot === PolicyListSlot::Features),
        )));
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
        yield 'a key of another module' => [ForeignKeyPieces::class, 'owner'];
        yield 'a repeated key' => [RepeatedKeyPieces::class, 'duplicate'];
        yield 'something that is not a piece in the list' => [WrongShapePieces::class, 'shape'];
        yield 'too many phrases in a slot' => [TooManyItemsPieces::class, 'too_many'];
        yield 'a class that is not there' => ['Nobody\\Nowhere\\Gone', 'build'];
    }

    /**
     * @param  class-string  $class
     *
     * @dataProvider brokenPieces
     */
    #[DataProvider('brokenPieces')]
    #[Test]
    public function a_module_with_anything_wrong_says_nothing_and_is_unreadable(string $class, string $reason): void
    {
        Log::shouldReceive('warning')->withArgs(static fn (string $message, array $context): bool => ($context['module'] ?? null) === 'forum' && ($context['reason'] ?? null) === $reason && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret detail'))->once();
        $this->registry->register(ContactsPieces::class, 'contacts');
        $this->registry->register($class, 'forum');

        $set = $this->read();

        $this->assertFalse($set->isComplete());
        $this->assertSame(['forum'], $set->unreadable);
        // The module with a part missing contributes nothing, not even what was valid. Another module is unaffected
        $this->assertNull($set->forModule('forum'));
        $this->assertNotNull($set->forModule('contacts'));
    }

    #[Test]
    public function a_module_marked_unreadable_by_its_provider_is_unreadable_even_with_valid_pieces(): void
    {
        $this->registry->register(ForumPieces::class, 'forum');
        $this->registry->markUnreadable('forum', 'contradiction');

        $set = $this->read();

        $this->assertSame(['forum'], $set->unreadable);
        $this->assertNull($set->forModule('forum'));
    }

    #[Test]
    public function a_running_module_that_offers_nothing_and_does_not_say_it_keeps_nothing_is_named(): void
    {
        $this->registry->register(ContactsPieces::class, 'contacts');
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
    public function a_module_that_goes_away_leaves_nothing_behind(): void
    {
        $this->registry->register(ForumPieces::class, 'forum');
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
        $this->registry->register(ContactsPieces::class, 'contacts');
        $this->registry->register(ContactsPieces::class, 'inventory');

        $this->assertSame(['inventory'], $this->read()->unreadable);
    }

    #[Test]
    public function it_reads_once_per_scope_and_never_throws(): void
    {
        $this->registry->register(ContactsPieces::class, 'contacts');
        $reader = $this->app->make(PrivacyPolicyPiecesReaderInterface::class);

        $this->assertSame($reader->read(), $reader->read());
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
    public function retention(): array
    {
        return [new PolicyLineDTO(str_repeat('a', PolicyLineDTO::MAX_LENGTH + 1))];
    }
}

final class MarkupPieces extends AbstractPrivacyPolicyPieces
{
    public function recipients(): array
    {
        return [new PolicyLineDTO('secret detail <script>alert(1)</script>')];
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
        return new PolicyUseDTO($key, 'Uso', 'datos.', 'base.', [PersonalDataLegalBasis::Contract], 'no.', 'siempre.');
    }
}

final class RepeatedKeyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [ForeignKeyPieces::use('forum.posts'), ForeignKeyPieces::use('forum.posts')];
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
            $items[] = new PolicyListItemDTO(PolicyListSlot::Features, 'cosa '.$i);
        }

        return $items;
    }
}
