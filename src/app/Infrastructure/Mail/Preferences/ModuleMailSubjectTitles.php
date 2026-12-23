<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\DTOs\MailSubjectTitleSourceRegistrationDTO;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Asks the modules what the things of a type are called now (core#1229), failing closed. Only the
 * sources of the type's module are built, each time, so none keeps one request's state. While one of
 * them is broken nobody can tell which type it would offer: the types of that module no other source
 * offers count as answered, with no titles, and no other module notices.
 */
final readonly class ModuleMailSubjectTitles
{
    public function __construct(
        private MailSubjectTitleSourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
    ) {}

    /**
     * Whether the module answers for the type, or should and cannot now.
     */
    public function answersFor(string $type): bool
    {
        [$sources, $broken] = $this->sourcesOf($type);

        return $sources !== [] || $broken;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> only those with a title, by the id asked for
     *
     * @throws Throwable whatever the source throws
     */
    public function read(string $type, array $ids, Authenticatable $account): array
    {
        [$sources] = $this->sourcesOf($type);

        if (count($sources) !== 1) {
            // Which of the two is right is not known
            if ($sources !== []) {
                $this->warn($type, ['type' => $type, 'module' => $this->owner($type)], 'duplicate_type');
            }

            return [];
        }

        // Anything may come from a module: only text under an id asked for is a title
        $answer = $sources[0]->titles($ids, $account);
        $titles = [];

        foreach ($ids as $id) {
            $title = $answer[$id] ?? $answer[strtolower($id)] ?? null;

            if (is_string($title)) {
                $titles[$id] = $title;
            }
        }

        return $titles;
    }

    /**
     * @return array{list<MailSubjectTitleSourceInterface>, bool} those of the type, and whether something of its module is broken
     */
    private function sourcesOf(string $type): array
    {
        $owner = $this->owner($type);
        $broken = $this->registry->isUnreadable($owner);

        if ($broken) {
            $this->warn($owner, ['module' => $owner], 'unreadable_hook');
        }

        $sources = [];

        foreach ($this->registry->ofOwner($owner) as $registration) {
            $built = $this->build($registration);

            if ($built === null) {
                $broken = true;
            } elseif ($built[0] === $type) {
                $sources[] = $built[1];
            }
        }

        return [$sources, $broken];
    }

    /**
     * The source and its type, or null (warned) when it cannot be asked.
     *
     * @return array{string, MailSubjectTitleSourceInterface}|null
     */
    private function build(MailSubjectTitleSourceRegistrationDTO $registration): ?array
    {
        $context = ['source' => $registration->class, 'module' => $registration->module];

        try {
            $source = $this->container->make($registration->class);

            if (! $source instanceof MailSubjectTitleSourceInterface) {
                $this->warn($registration->class, $context, 'not_a_source');

                return null;
            }

            $type = $source->type();
        } catch (Throwable $exception) {
            // The class alone: the message may carry a title or somebody's data
            $this->warn($registration->class, [...$context, 'exception' => $exception::class], 'unbuildable');

            return null;
        }

        if (preg_match('/^'.MailSubjectDTO::TYPE_PATTERN.'\z/', $type) !== 1 || $this->owner($type) !== $registration->module) {
            $this->warn($registration->class, $context, 'invalid_type');

            return null;
        }

        return [$type, $source];
    }

    private function owner(string $type): string
    {
        return explode('.', $type, 2)[0];
    }

    /**
     * @param  array<string, string>  $context
     */
    private function warn(string $about, array $context, string $reason): void
    {
        $this->warnings->warn('source|'.$about.'|'.$reason, 'A source of the titles of muted things cannot be used; they show none.', [...$context, 'reason' => $reason]);
    }
}
