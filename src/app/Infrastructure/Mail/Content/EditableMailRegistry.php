<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailRegistrationDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\ValueObjects\EditableMailKey;
use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * The editable mails registered by the core and the modules (core#1005). Each class is built once,
 * the first time one is asked for, only to check it and read its key; the registry keeps the key,
 * the owner and the class, never the instance (a singleton would carry one request's state into
 * the next). It fails closed: a class that cannot be built, is not an EditableMailInterface, has an
 * invalid key or one that is not its owner's, offers invalid or repeated placeholders, offers the
 * main button without drawing one, or shares its key with another, is left out with a warning once
 * a day per class and reason. Warnings name class, module, key and reason, an exception only by its class.
 */
final class EditableMailRegistry implements EditableMailRegistryInterface
{
    public const string WARNING_PREFIX = 'editable_mails:warned:';

    /** @var array<string, ?string> Class (or container id) => owning module (null for the core) */
    private array $classes = [];

    /** @var array<string, EditableMailRegistrationDTO>|null Key => registration, core first then by key */
    private ?array $resolved = null;

    private readonly DailyWarnings $warnings;

    /**
     * @param  Cache|null  $cache  where warnings are remembered; the default store, asked for only when warning
     */
    public function __construct(
        private readonly Container $container,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function register(string $class, ?string $module = null): void
    {
        if (array_key_exists($class, $this->classes)) {
            if ($this->classes[$class] !== $module) {
                $this->warnings->warn('registry|'.$class.'|owner_conflict', 'An editable mail class is already registered by another owner; the second registration is ignored.', [
                    'class' => $class,
                    'module' => $module,
                    'owner' => $this->classes[$class],
                    'reason' => 'owner_conflict',
                ]);
            }

            return;
        }

        $this->classes[$class] = $module;
        $this->resolved = null;
    }

    public function registerMany(array $classes, ?string $module = null): void
    {
        foreach ($classes as $class) {
            $this->register($class, $module);
        }
    }

    public function unregisterModule(string $module): void
    {
        $this->classes = array_filter($this->classes, static fn (?string $owner): bool => $owner !== $module);
        $this->resolved = null;
    }

    public function all(): array
    {
        return array_values($this->resolveAll());
    }

    public function find(string $key): ?EditableMailRegistrationDTO
    {
        return $this->resolveAll()[$key] ?? null;
    }

    public function build(string $key): ?EditableMailInterface
    {
        $registration = $this->find($key);

        if (! $registration instanceof EditableMailRegistrationDTO) {
            return null;
        }

        try {
            $mail = $this->container->make($registration->class);
        } catch (Throwable $exception) {
            $this->refuse($registration->class, 'build', 'An editable mail could not be built.', [
                'class' => $registration->class,
                'module' => $registration->module,
                'key' => $key,
                'exception' => $exception::class,
            ]);

            return null;
        }

        return $mail instanceof EditableMailInterface ? $mail : null;
    }

    /**
     * @return array<string, EditableMailRegistrationDTO>
     */
    private function resolveAll(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        /** @var array<string, list<EditableMailRegistrationDTO>> $byKey */
        $byKey = [];

        foreach ($this->classes as $class => $module) {
            $key = $this->keyOf($class, $module);
            if ($key !== null) {
                $byKey[$key][] = new EditableMailRegistrationDTO($key, $module, $class);
            }
        }

        $valid = [];

        foreach ($byKey as $key => $registrations) {
            // Two with one key would share one stored content
            if (count($registrations) > 1) {
                $this->warnings->warn('registry|'.$key.'|duplicate', 'Two editable mails have the same key; neither is offered.', [
                    'key' => $key,
                    'classes' => array_map(static fn (EditableMailRegistrationDTO $registration): string => $registration->class, $registrations),
                    'reason' => 'duplicate',
                ]);

                continue;
            }

            $valid[] = $registrations[0];
        }

        usort($valid, static fn (EditableMailRegistrationDTO $a, EditableMailRegistrationDTO $b): int => [$a->module !== null, $a->key] <=> [$b->module !== null, $b->key]);

        $resolved = [];
        foreach ($valid as $registration) {
            $resolved[$registration->key] = $registration;
        }

        return $this->resolved = $resolved;
    }

    /**
     * The key of the class, read once from an instance built only for this, or null (with a
     * warning) when it cannot be offered.
     */
    private function keyOf(string $class, ?string $module): ?string
    {
        $context = ['class' => $class, 'module' => $module];

        try {
            $mail = $this->container->make($class);

            if (! $mail instanceof EditableMailInterface) {
                return $this->refuse($class, 'type', 'A registered editable mail does not implement EditableMailInterface; it is left out.', $context);
            }

            $context['key'] = $mail->key();
            $key = EditableMailKey::tryFrom($mail->key());

            if (! $key instanceof EditableMailKey) {
                return $this->refuse($class, 'key', 'An editable mail has an invalid key; it is left out.', $context);
            }

            // A module named `core`, or a key named after somebody else, would take over their content
            $owner = $module ?? EditableMailKey::CORE_OWNER;
            if ($key->owner() !== $owner || $module === EditableMailKey::CORE_OWNER) {
                return $this->refuse($class, 'owner', 'An editable mail key does not start with its module name (core. for the core); it is left out.', $context);
            }

            if (! $this->placeholdersAreValid($mail->placeholders())) {
                return $this->refuse($class, 'placeholders', 'An editable mail offers an invalid or repeated placeholder; it is left out.', $context);
            }

            if ($mail->slots()->mainButton && ! $mail->defaultMainButton() instanceof MailButton) {
                return $this->refuse($class, 'main_button', 'An editable mail offers its main button without drawing one; it is left out.', $context);
            }
        } catch (Throwable $exception) {
            // Only the class: a module's message may carry what a person can see
            return $this->refuse($class, 'build', 'An editable mail could not be built; it is left out.', [
                ...$context,
                'exception' => $exception::class,
            ]);
        }

        return $key->value;
    }

    /**
     * @param  list<MailPlaceholderDTO>  $placeholders
     */
    private function placeholdersAreValid(array $placeholders): bool
    {
        $names = [];

        foreach ($placeholders as $placeholder) {
            // A module's array may not keep its signature's promise: anything else throws, and is caught
            if (! MailPlaceholderName::tryFrom($placeholder->name) instanceof MailPlaceholderName
                || in_array($placeholder->name, $names, true)) {
                return false;
            }

            $names[] = $placeholder->name;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function refuse(string $class, string $reason, string $message, array $context): null
    {
        $this->warnings->warn('registry|'.$class.'|'.$reason, $message, [...$context, 'reason' => $reason]);

        return null;
    }
}
