<?php

declare(strict_types=1);

namespace Tests\Unit\Filament\Support;

use App\Filament\Support\PlainLabel;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\TestCase;

/**
 * Filament labels may be strings or Htmlable since Filament 5.11; menus and option lists need text.
 */
final class PlainLabelTest extends TestCase
{
    public function test_a_string_stays_as_it_is(): void
    {
        $this->assertSame('Sitio web', PlainLabel::of('Sitio web'));
    }

    public function test_an_htmlable_label_loses_its_tags(): void
    {
        $this->assertSame('Pie de página', PlainLabel::of(new HtmlString('<span class="x">Pie de página</span>')));
    }

    public function test_no_label_is_an_empty_text(): void
    {
        $this->assertSame('', PlainLabel::of(null));
    }
}
