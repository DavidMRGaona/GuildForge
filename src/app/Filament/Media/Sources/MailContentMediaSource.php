<?php

declare(strict_types=1);

namespace App\Filament\Media\Sources;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailRegistrationDTO;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\Contracts\ShowsMediaPreviews;
use App\Application\Media\DTOs\MediaUsageDTO;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaUrlExtractorInterface;
use App\Domain\Mail\Content\MailContentDocument;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Pages\Settings\MailContentSettings;
use App\Infrastructure\Mail\Content\StoredMailContent;

/**
 * The images of the editable mails' blocks (core#1005). It claims `mail/` (trailing slash), which
 * covers the editor folder `mail/content/`, and counts as a use every delivery URL inside a stored
 * block, wherever the file lives. Each customized mail is a record, titled by the mail's label (its
 * key when it is no longer offered). Read from the table, never the cache; an unreadable row throws.
 */
final readonly class MailContentMediaSource implements MediaUsageSourceInterface, ShowsMediaPreviews
{
    public const string TYPE = 'mail';

    public function __construct(
        private StoredMailContent $stored,
        private MediaFileIdResolverInterface $resolver,
        private MediaUrlExtractorInterface $urls,
        private EditableMailRegistryInterface $mails,
        private AuthorizationServiceInterface $authorization,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('filament.media_library.sources.mail');
    }

    public function folders(): array
    {
        return ['mail/'];
    }

    public function excludedSubfolders(): array
    {
        return [];
    }

    public function hidden(): bool
    {
        return false;
    }

    /**
     * @return iterable<MediaUsageDTO>
     */
    public function usages(): iterable
    {
        foreach ($this->stored->all() as $key => $document) {
            yield from $this->usagesOf($key, $document->body);
        }
    }

    /**
     * @return list<MediaUsageDTO>
     */
    public function usagesFor(string $recordId): array
    {
        $document = $this->stored->read($recordId);

        return $document instanceof MailContentDocument ? array_values([...$this->usagesOf($recordId, $document->body)]) : [];
    }

    public function usesFile(MediaFileId $file): bool
    {
        foreach ($this->usages() as $usage) {
            $id = $this->resolver->fromStoredPath($usage->storedPath);

            if ($id instanceof MediaFileId && $id->equals($file)) {
                return true;
            }
        }

        return false;
    }

    public function editUrl(string $recordId, object $user): ?string
    {
        return $this->authorization->can($user, MailContentSettings::PERMISSION)
            ? MailContentSettings::getUrl(['correo' => $recordId])
            : null;
    }

    /**
     * @return iterable<MediaUsageDTO>
     */
    private function usagesOf(string $key, ?string $body): iterable
    {
        if ($body === null || $body === '') {
            return;
        }

        $title = null;

        foreach ($this->urls->fileIdsIn($body) as $url) {
            $title ??= $this->titleOf($key);

            yield new MediaUsageDTO(
                storedPath: $url,
                recordId: $key,
                role: __('filament.media_library.roles.in_text'),
                title: $title,
            );
        }
    }

    private function titleOf(string $key): string
    {
        $mail = $this->mails->find($key) instanceof EditableMailRegistrationDTO ? $this->mails->build($key) : null;

        return $mail instanceof EditableMailInterface ? $mail->label() : $key;
    }
}
