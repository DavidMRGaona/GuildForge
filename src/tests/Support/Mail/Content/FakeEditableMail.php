<?php

declare(strict_types=1);

namespace Tests\Support\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Domain\Mail\Content\MailButton;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * An editable mail for tests: tests extend it in anonymous classes and override what they need.
 * It offers every slot, the placeholders `name` and `event_url` (a link) and two original lines.
 */
abstract class FakeEditableMail implements EditableMailInterface
{
    public function key(): string
    {
        return 'example-module.reminder';
    }

    public function label(): string
    {
        return 'Recordatorio de ejemplo';
    }

    public function description(): string
    {
        return 'Un correo para las pruebas.';
    }

    public function placeholders(): array
    {
        return [
            new MailPlaceholderDTO('name', 'Nombre de la persona'),
            new MailPlaceholderDTO('event_url', 'Enlace al evento', isLink: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: true, extraButtons: true);
    }

    public function defaultSubject(): string
    {
        return 'Recordatorio para {{name}}';
    }

    public function defaultBody(): string
    {
        return '<p>Primera línea genérica.</p><p>Segunda línea genérica.</p>';
    }

    public function defaultSignOff(): string
    {
        return 'Hasta pronto.';
    }

    public function defaultMainButton(): ?MailButton
    {
        return new MailButton('Ver el evento', '{{event_url}}');
    }

    public function variants(): array
    {
        return [];
    }

    public function preview(ResolvedMailContentDTO $content, ?string $variant): MailMessage
    {
        return (new MailMessage)
            ->subject($content->subject ?? 'Recordatorio para Ana')
            ->line('Línea con datos.');
    }
}
