<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Messaging;

use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\MessageBody;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MessageBodyTest extends TestCase
{
    #[Test]
    public function it_keeps_plain_text_with_its_line_breaks(): void
    {
        $body = MessageBody::fromInput("Hola,\n¿quedamos el sábado?\n\nUn saludo");

        $this->assertSame("Hola,\n¿quedamos el sábado?\n\nUn saludo", $body->text);
    }

    #[Test]
    public function at_most_two_line_breaks_follow_each_other_and_the_ends_are_trimmed(): void
    {
        $body = MessageBody::fromInput("  \n\nHola   \n\n\n\n\nadiós\t \n\n ");

        $this->assertSame("Hola\n\nadiós", $body->text);
    }

    #[Test]
    public function control_characters_and_direction_marks_are_dropped(): void
    {
        $body = MessageBody::fromInput("ho\u{0007}la \u{202E}moc.evil\u{202C} y\r\nfin");

        $this->assertSame("hola moc.evil y\nfin", $body->text);
    }

    #[Test]
    public function html_stays_text(): void
    {
        $body = MessageBody::fromInput('<script>alert(1)</script>');

        $this->assertSame('<script>alert(1)</script>', $body->text);
    }

    #[Test]
    public function an_empty_text_is_refused(): void
    {
        $this->expectExceptionObject(InvalidMessageException::blankBody());

        MessageBody::fromInput(" \n\t\u{200E}\n ");
    }

    #[Test]
    public function invalid_utf8_counts_as_empty(): void
    {
        $this->expectException(InvalidMessageException::class);

        MessageBody::fromInput("\xC3\x28");
    }

    #[Test]
    public function the_length_is_counted_in_characters_up_to_the_core_limit(): void
    {
        $this->assertSame(MessagingRules::MAX_BODY_LENGTH, mb_strlen(MessageBody::fromInput(str_repeat('ñ', MessagingRules::MAX_BODY_LENGTH))->text));

        try {
            MessageBody::fromInput(str_repeat('ñ', MessagingRules::MAX_BODY_LENGTH + 1));
            $this->fail('A text over the limit was kept.');
        } catch (InvalidMessageException $e) {
            $this->assertSame(InvalidMessageException::BODY_TOO_LONG, $e->reason);
            $this->assertSame(MessagingRules::MAX_BODY_LENGTH, $e->limit);
        }
    }

    #[Test]
    public function a_context_may_lower_the_limit_but_never_raise_it(): void
    {
        try {
            MessageBody::fromInput(str_repeat('a', 501), 500);
            $this->fail('A text over the lowered limit was kept.');
        } catch (InvalidMessageException $e) {
            $this->assertSame(500, $e->limit);
        }

        $this->expectException(InvalidMessageException::class);
        MessageBody::fromInput(str_repeat('a', MessagingRules::MAX_BODY_LENGTH + 1), 10_000);
    }

    #[Test]
    public function links_are_split_on_the_server_with_the_profile_rules(): void
    {
        $lines = MessageBody::linesOf("Mira https://example.com/a.\nhttps://bank.example@evil.example no");

        $this->assertSame([
            [['text' => 'Mira ', 'href' => null], ['text' => 'https://example.com/a', 'href' => 'https://example.com/a'], ['text' => '.', 'href' => null]],
            [['text' => 'https://bank.example@evil.example no', 'href' => null]],
        ], $lines);
    }
}
