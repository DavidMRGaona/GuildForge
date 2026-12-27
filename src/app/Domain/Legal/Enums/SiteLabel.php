<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The labels of the legal pages that say what this site does (core#1307): its cookies, what it keeps in
 * the browser, the services it embeds, how to change the choice of cookies and where to report. A legal
 * text holds the token; the public page works it out when it is shown, from the modules running now.
 */
enum SiteLabel: string
{
    /** The table of the cookies the site may set (block) */
    case Cookies = 'tabla_cookies';

    /** The table of what is kept in the browser without being a cookie (block) */
    case BrowserStorage = 'tabla_almacenamiento';

    /** Sentences: the services whose content the site may embed, or that there is none */
    case EmbeddedContent = 'contenido_incrustado';

    /** Sentences: how to change the choice of cookies, or that the site asks for none */
    case ChangeCookies = 'cambiar_cookies';

    /** Sentences: where a message can be reported from the site itself. Nothing when there is nowhere */
    case ReportContent = 'denunciar_contenido';

    /** Sentences: the decisions of the moderation whose reason is told without asking for it, forum included when it tells them */
    case DecisionReasons = 'motivo_decisiones';

    /**
     * Written as people type it: spaces, capitals, the editor's tags or non-breaking spaces inside the
     * braces, like RetentionLabel::PATTERN. The first group is the name.
     */
    public const string PATTERN = '/\{\{(?:\s|&nbsp;|<[^>]*>)*([a-z_]+)(?:\s|&nbsp;|<[^>]*>)*\}\}/i';

    public function token(): string
    {
        return '{{'.$this->value.'}}';
    }

    /**
     * Whether it is a block of its own, which cannot go inside a paragraph.
     */
    public function isBlock(): bool
    {
        return in_array($this, [self::Cookies, self::BrowserStorage], true);
    }

    public static function fromName(string $name): ?self
    {
        return self::tryFrom(strtolower($name));
    }

    /**
     * @return list<string>
     */
    public static function tokens(): array
    {
        return array_map(static fn (self $label): string => $label->token(), self::cases());
    }
}
