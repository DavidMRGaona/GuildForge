<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Modules;

use App\Application\Modules\DTOs\ModuleRemovalWarningsDTO;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Modules\Services\ModuleRemovalWarningsInterface;
use App\Domain\Modules\Enums\ModuleRemoval;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\WritesModuleFiles;
use Tests\TestCase;

/**
 * What a module leaves pending or takes with it, asked before turning it off or uninstalling it (core#1379).
 */
final class ModuleRemovalWarningsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesModuleFiles;

    protected function tearDown(): void
    {
        $this->deleteWrittenModules();

        parent::tearDown();
    }

    public function test_a_module_that_says_nothing_has_no_warnings(): void
    {
        $this->installModuleOnDisk('newsletter', '');

        $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask('newsletter'));
    }

    /** Turned off is how it is uninstalled: it answers without being started, in its own words */
    public function test_a_module_that_is_off_answers_with_its_own_translations_and_without_being_started(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return [__('newsletter::messages.pending_'.$removal->value, ['count' => 3])];
            }
            PHP, messages: ['pending_disable' => 'Quedan :count por borrar.', 'pending_uninstall_deleting_data' => 'Se pierden :count.']);

        $this->assertSame(['Quedan 3 por borrar.'], $this->ask('newsletter')->texts);
        $this->assertSame(['Se pierden 3.'], $this->ask('newsletter', ModuleRemoval::UninstallDeletingData)->texts);
    }

    public function test_the_texts_are_kept_to_a_few_plain_lines(): void
    {
        $this->installModuleOnDisk('newsletter', <<<'PHP'
            public function warningsBeforeRemoval(\App\Domain\Modules\Enums\ModuleRemoval $removal): array
            {
                return ["  Dos\n líneas ", '', str_repeat('a', 900), ...array_fill(0, 20, 'otra')];
            }
            PHP);

        $warnings = $this->ask('newsletter');

        $this->assertTrue($warnings->checked);
        $this->assertCount(ModuleRemovalWarningsDTO::MAX_TEXTS, $warnings->texts);
        $this->assertSame('Dos líneas', $warnings->texts[0]);
        $this->assertSame(ModuleRemovalWarningsDTO::MAX_LENGTH, mb_strlen($warnings->texts[1]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenAnswers(): iterable
    {
        yield 'it throws' => ["throw new \\RuntimeException('secret of ana@example.org');", '>=2.0'];
        yield 'it fails as PHP does' => ['return $this->missing();', '>=2.0'];
        yield 'something that is not a text' => ["return ['Texto', 3];", '>=2.0'];
        yield 'it cannot run on this core' => ["return ['Texto'];", '>=900.0'];
    }

    /** It never stops anybody: they are told that nobody could check */
    #[DataProvider('brokenAnswers')]
    public function test_an_answer_that_cannot_be_had_is_told_apart_from_no_warnings(string $body, string $core): void
    {
        $log = Log::spy();
        $this->installModuleOnDisk('newsletter', "public function warningsBeforeRemoval(\\App\\Domain\\Modules\\Enums\\ModuleRemoval \$removal): array { {$body} }", core: $core);

        $this->assertEquals(ModuleRemovalWarningsDTO::unchecked(), $this->ask('newsletter'));

        $log->shouldNotHaveReceived('warning', static fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), 'ana@example.org'));
    }

    public function test_a_module_without_its_files_could_not_be_checked(): void
    {
        ModuleModel::factory()->enabled()->create(['name' => 'gone', 'installed_at' => now()]);

        $this->assertFalse($this->ask('gone')->checked);
    }

    public function test_a_module_never_turned_on_has_nothing_pending(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'found', 'installed_at' => null]);

        $this->assertEquals(ModuleRemovalWarningsDTO::of([]), $this->ask('found'));
    }

    private function ask(string $name, ModuleRemoval $removal = ModuleRemoval::Disable): ModuleRemovalWarningsDTO
    {
        $module = $this->app->make(ModuleManagerServiceInterface::class)->find(new ModuleName($name));
        $this->assertNotNull($module);

        return $this->app->make(ModuleRemovalWarningsInterface::class)->of($module, $removal);
    }
}
