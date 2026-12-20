<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Domain\Mail\Content\MailButton;
use App\Infrastructure\Mail\Content\EditableMailRegistry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class EditableMailRegistryTest extends TestCase
{
    private EditableMailRegistry $registry;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new EditableMailRegistry($this->app, new Repository(new ArrayStore));
    }

    public function test_the_registry_is_a_singleton(): void
    {
        $this->assertSame(
            $this->app->make(EditableMailRegistryInterface::class),
            $this->app->make(EditableMailRegistryInterface::class),
        );
    }

    public function test_registers_a_core_mail(): void
    {
        $class = $this->mail('core.welcome');
        $this->registry->register($class);

        $registration = $this->registry->find('core.welcome');
        $this->assertSame('core.welcome', $registration?->key);
        $this->assertNull($registration->module);
        $this->assertSame($class, $registration->class);
    }

    public function test_a_module_mail_is_found_with_its_module(): void
    {
        $this->registry->register($this->mail('memberships.expiring'), 'memberships');

        $this->assertSame('memberships', $this->registry->find('memberships.expiring')?->module);
        $this->assertNull($this->registry->find('memberships.other'));
    }

    public function test_core_mails_come_first_then_by_key(): void
    {
        $this->registry->register($this->mail('venue-bookings.received'), 'venue-bookings');
        $this->registry->register($this->mail('memberships.expiring'), 'memberships');
        $this->registry->register($this->mail('core.welcome'));

        $keys = array_map(static fn ($registration): string => $registration->key, $this->registry->all());

        $this->assertSame(['core.welcome', 'memberships.expiring', 'venue-bookings.received'], $keys);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function foreignKeys(): array
    {
        return [
            'another module' => ['forum.reminder', 'memberships'],
            'core key from a module' => ['core.welcome', 'memberships'],
            'module key from the core' => ['memberships.expiring', null],
            'a module named core' => ['core.welcome', 'core'],
            'invalid key' => ['Memberships.Expiring', 'memberships'],
        ];
    }

    #[DataProvider('foreignKeys')]
    public function test_refuses_foreign_keys(string $key, ?string $module): void
    {
        Log::spy();

        $this->registry->register($this->mail($key), $module);

        $this->assertSame([], $this->registry->all());
    }

    public function test_drops_both_duplicates(): void
    {
        $log = Log::spy();

        $this->registry->register($this->mail('memberships.expiring'), 'memberships');
        $this->registry->register($this->mail('memberships.expiring'), 'memberships');

        $this->assertNull($this->registry->find('memberships.expiring'));
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $context['reason'] === 'duplicate')->once();
    }

    public function test_refuses_what_is_not_an_editable_mail(): void
    {
        Log::spy();
        $this->app->bind('not-a-mail', static fn (): stdClass => new stdClass);

        $this->registry->register('not-a-mail');

        $this->assertSame([], $this->registry->all());
    }

    /**
     * @return array<string, array{list<MailPlaceholderDTO>}>
     */
    public static function badPlaceholders(): array
    {
        return [
            'invalid name' => [[new MailPlaceholderDTO('Name', 'Nombre')]],
            'repeated name' => [[new MailPlaceholderDTO('name', 'Nombre'), new MailPlaceholderDTO('name', 'Otra vez')]],
        ];
    }

    /**
     * @param  list<MailPlaceholderDTO>  $placeholders
     */
    #[DataProvider('badPlaceholders')]
    public function test_refuses_invalid_placeholders(array $placeholders): void
    {
        Log::spy();
        $mail = new class($placeholders) extends FakeEditableMail
        {
            /**
             * @param  list<MailPlaceholderDTO>  $offered
             */
            public function __construct(private readonly array $offered = []) {}

            public function key(): string
            {
                return 'core.welcome';
            }

            public function placeholders(): array
            {
                return $this->offered;
            }
        };
        $this->app->bind('bad-placeholders', static fn (): EditableMailInterface => $mail);

        $this->registry->register('bad-placeholders');

        $this->assertSame([], $this->registry->all());
    }

    public function test_an_editable_main_button_needs_a_default(): void
    {
        Log::spy();
        $mail = new class extends FakeEditableMail
        {
            public function key(): string
            {
                return 'core.welcome';
            }

            public function defaultMainButton(): ?MailButton
            {
                return null;
            }
        };
        $this->app->bind('no-default-button', static fn (): EditableMailInterface => $mail);

        $this->registry->register('no-default-button');

        $this->assertSame([], $this->registry->all());
    }

    public function test_a_mail_without_main_button_slot_needs_no_default(): void
    {
        $mail = new class extends FakeEditableMail
        {
            public function key(): string
            {
                return 'core.welcome';
            }

            public function slots(): EditableMailSlotsDTO
            {
                return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: false, extraButtons: false);
            }

            public function defaultMainButton(): ?MailButton
            {
                return null;
            }
        };
        $this->app->bind('text-only', static fn (): EditableMailInterface => $mail);

        $this->registry->register('text-only');

        $this->assertNotNull($this->registry->find('core.welcome'));
    }

    public function test_build_failures_log_only_the_class(): void
    {
        $log = Log::spy();
        $this->app->bind('throwing-mail', static function (): EditableMailInterface {
            throw new RuntimeException('secret detail');
        });

        $this->registry->register('throwing-mail');

        $this->assertSame([], $this->registry->all());
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $context['exception'] === RuntimeException::class
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret detail'))->once();
    }

    public function test_warns_once_a_day(): void
    {
        $cache = new Repository(new ArrayStore);
        $log = Log::spy();
        $class = $this->mail('forum.reminder');

        foreach ([1, 2] as $request) {
            $registry = new EditableMailRegistry($this->app, $cache);
            $registry->register($class, 'memberships');
            $registry->all();
        }

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_keeps_classes_never_instances(): void
    {
        $calls = new stdClass;
        $calls->built = 0;
        $this->app->bind('counted-mail', static function () use ($calls): EditableMailInterface {
            $calls->built++;

            return new class extends FakeEditableMail
            {
                public function key(): string
                {
                    return 'core.welcome';
                }
            };
        });
        $this->registry->register('counted-mail');

        $this->registry->all();
        $this->registry->find('core.welcome');
        $this->assertSame(1, $calls->built);

        $first = $this->registry->build('core.welcome');
        $second = $this->registry->build('core.welcome');

        $this->assertInstanceOf(EditableMailInterface::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame(3, $calls->built);
    }

    public function test_build_of_an_unknown_key_is_null(): void
    {
        $this->assertNull($this->registry->build('core.unknown'));
    }

    public function test_build_that_fails_later_is_null_and_warns(): void
    {
        $log = Log::spy();
        $calls = 0;
        $this->app->bind('fails-later', static function () use (&$calls): EditableMailInterface {
            if (++$calls > 1) {
                throw new RuntimeException('later');
            }

            return new class extends FakeEditableMail
            {
                public function key(): string
                {
                    return 'core.welcome';
                }
            };
        });
        $this->registry->register('fails-later');
        $this->registry->all();

        $this->assertNull($this->registry->build('core.welcome'));
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_unregister_module(): void
    {
        $this->registry->register($this->mail('memberships.expiring'), 'memberships');
        $this->registry->register($this->mail('core.welcome'));

        $this->registry->unregisterModule('memberships');

        $this->assertNull($this->registry->find('memberships.expiring'));
        $this->assertNotNull($this->registry->find('core.welcome'));
    }

    private function mail(string $key): string
    {
        $mail = new class($key) extends FakeEditableMail
        {
            public function __construct(private readonly string $mailKey = '') {}

            public function key(): string
            {
                return $this->mailKey;
            }
        };

        $id = 'test-mail-'.(++$this->bindings);
        $this->app->bind($id, static fn (): EditableMailInterface => $mail);

        return $id;
    }
}
