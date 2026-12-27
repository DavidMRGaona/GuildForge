<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceDescriptionDTO;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\PersonalData\ModuleLabels;

/**
 * The readable page of the ZIP (core#1058), piece by piece so it is never whole in memory. One file
 * that needs nothing else: its styles are inside, no scripts, and its own policy forbids loading
 * anything. Every value goes through Blade's escaping, since people wrote it.
 */
final readonly class PersonalDataArchivePage
{
    public function __construct(
        private SiteBrandingServiceInterface $branding,
        private TimezoneServiceInterface $timezone,
        private ModuleLabels $modules,
    ) {}

    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $inactiveModules
     * @param  list<string>  $undeclaredModules
     */
    public function opening(array $sources, array $inactiveModules, array $undeclaredModules, int $files, int $filesLeftOut): string
    {
        return $this->render('personal-data.archive.opening', [
            'site' => $this->branding->siteName(),
            'when' => $this->timezone->format(now()),
            'sources' => array_map(static fn (PersonalDataSourceDescriptionDTO $source): array => [
                'anchor' => self::anchor($source->key),
                'label' => $source->label,
            ], $sources),
            'missing' => $this->modules->of($inactiveModules),
            'undeclared' => $this->modules->of($undeclaredModules),
            'files' => $files,
            'filesLeftOut' => $filesLeftOut,
        ]);
    }

    public function sectionOpening(PersonalDataSourceDescriptionDTO $source, string $file, bool $empty): string
    {
        return $this->render('personal-data.archive.section-opening', [
            'anchor' => self::anchor($source->key),
            'source' => $source,
            'file' => $file,
            'empty' => $empty,
        ]);
    }

    /**
     * @param  list<array{record: PersonalDataRecordDTO, files: list<ArchivedAttachment>}>  $records
     */
    public function records(array $records): string
    {
        return $this->render('personal-data.archive.records', ['records' => $records]);
    }

    public function sectionClosing(): string
    {
        return "</section>\n";
    }

    public function closing(): string
    {
        return "</main>\n</body>\n</html>\n";
    }

    private static function anchor(string $key): string
    {
        return 'fuente-'.$key;
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, #[\SensitiveParameter] array $data): string
    {
        return view($view, $data)->render();
    }
}
