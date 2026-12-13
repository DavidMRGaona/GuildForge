<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Messaging;

use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationTitle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConversationTitleTest extends TestCase
{
    #[Test]
    public function whitespace_and_line_breaks_collapse_into_one_line(): void
    {
        $this->assertSame('Partida del sábado', ConversationTitle::fromInput("  Partida \n del\t\tsábado  ")?->value);
    }

    #[Test]
    public function nothing_written_means_no_title(): void
    {
        $this->assertNull(ConversationTitle::fromInput(null));
        $this->assertNull(ConversationTitle::fromInput(" \n\u{202E} "));
    }

    #[Test]
    public function it_has_a_limit(): void
    {
        $this->assertNotNull(ConversationTitle::fromInput(str_repeat('é', MessagingRules::MAX_TITLE_LENGTH)));

        $this->expectExceptionObject(InvalidMessageException::titleTooLong());
        ConversationTitle::fromInput(str_repeat('é', MessagingRules::MAX_TITLE_LENGTH + 1));
    }
}
