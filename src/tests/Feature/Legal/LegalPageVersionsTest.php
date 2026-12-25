<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

final class LegalPageVersionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'politica-de-privacidad';

    private function versions(): LegalPageVersionsInterface
    {
        return $this->app->make(LegalPageVersionsInterface::class);
    }

    public function test_a_change_keeps_a_version_with_who_and_how_the_page_showed_it(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_name', 'Asociación Dados');
        $actor = UserModel::factory()->admin()->create();

        $written = $this->versions()->recordChange(
            self::PAGE,
            new LegalPageSnapshotDTO('', false),
            new LegalPageSnapshotDTO('<p>Somos {{nombre}}</p><script>alert(1)</script>', true),
            (string) $actor->id,
        );

        $this->assertTrue($written);
        $version = $this->versions()->forPage(self::PAGE)[0];
        $this->assertSame('<p>Somos {{nombre}}</p><script>alert(1)</script>', $version->content);
        $this->assertStringContainsString('Somos Asociación Dados', $version->rendered);
        $this->assertStringNotContainsString('<script>', $version->rendered);
        $this->assertSame((string) $actor->id, $version->changedBy);
        $this->assertSame(LegalVersionReason::Saved, $version->reason);
        $this->assertSame(LegalTextKind::Own, $version->kind);
        $this->assertTrue($version->published);
    }

    public function test_saving_without_changes_keeps_nothing_and_line_endings_are_no_change(): void
    {
        $this->assertFalse($this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO("<p>a</p>\r\n", false), new LegalPageSnapshotDTO("<p>a</p>\n", true), null));
        $this->assertSame(0, LegalPageVersionModel::query()->count());
    }

    public function test_the_text_from_before_the_history_is_the_first_version_once(): void
    {
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('<p>Antiguo</p>', true), new LegalPageSnapshotDTO('<p>Nuevo</p>', true), null);
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('<p>Nuevo</p>', true), new LegalPageSnapshotDTO('<p>Otro</p>', true), null);

        $reasons = array_map(static fn ($v): string => $v->reason->value.':'.$v->content, array_reverse($this->versions()->forPage(self::PAGE)));

        $this->assertSame(['before_history:<p>Antiguo</p>', 'saved:<p>Nuevo</p>', 'saved:<p>Otro</p>'], $reasons);
        $this->assertNull($this->versions()->forPage(self::PAGE)[2]->changedBy, 'The old text names nobody');
    }

    public function test_an_empty_text_before_has_no_first_version(): void
    {
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('  ', false), new LegalPageSnapshotDTO('<p>Nuevo</p>', false), null);

        $this->assertCount(1, $this->versions()->forPage(self::PAGE));
    }

    public function test_pages_keep_their_own_history(): void
    {
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>Uno</p>', false), null);
        $this->versions()->recordChange('aviso-legal', new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>Dos</p>', false), null);

        $this->assertCount(1, $this->versions()->forPage(self::PAGE));
        $this->assertCount(1, $this->versions()->forPage('aviso-legal'));
    }

    public function test_the_restoring_reason_is_kept(): void
    {
        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('<p>a</p>', false), new LegalPageSnapshotDTO('<p>b</p>', false), null, LegalVersionReason::Restored);

        $this->assertSame(LegalVersionReason::Restored, $this->versions()->forPage(self::PAGE)[0]->reason);
    }

    public function test_it_refuses_while_impersonating_in_any_mode(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->expectException(LegalHistoryNotWritableException::class);

        try {
            $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>x</p>', false), null);
        } finally {
            $this->assertSame(0, LegalPageVersionModel::query()->count());
        }
    }

    public function test_when_the_version_cannot_be_written_it_throws_and_leaves_nothing(): void
    {
        Schema::drop('legal_page_versions');

        $this->expectException(LegalHistoryNotWritableException::class);

        $this->versions()->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), new LegalPageSnapshotDTO('<p>x</p>', false), null);
    }
}
