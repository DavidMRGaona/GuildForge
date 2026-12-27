<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Legal;

use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\Policy\ProcessPolicyAssemblyRunner;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\Support\Legal\WritesPolicyModules;
use Tests\TestCase;

final class AssemblePolicyCommandTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesPolicyModules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useModulesFolder();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_it_prints_the_very_policy_the_assembler_gives_and_saves_nothing(): void
    {
        $this->writeModule('1.0.0');
        $this->startAgain();
        $this->manager()->discover();
        $this->manager()->enable(new ModuleName('book-club'));
        $expected = $this->assembly();
        $settings = SettingModel::query()->count();

        $this->assertSame(0, Artisan::call('privacy-policy:assemble'));
        $printed = PolicyAssemblyOutput::fromOutput(Artisan::output());

        $this->assertEquals($expected, $printed);
        $this->assertSame($expected->fingerprint(), $printed?->fingerprint());
        $this->assertSame($settings, SettingModel::query()->count());

        $texts = array_filter($expected->moduleTexts, static fn (PolicyModuleTextDTO $text): bool => $text->module === 'book-club' && $text->origin === PolicyTextOrigin::Own && $text->version === '1.0.0');
        $this->assertCount(1, $texts, 'The answer says whose text it is and of which version');
    }

    public function test_the_policy_is_put_together_in_a_process_of_its_own(): void
    {
        $line = PolicyAssemblyOutput::toLine($this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble());
        Process::fake(['*' => Process::result("un módulo dice algo\n".$line."\n")]);

        $this->assertNotNull((new ProcessPolicyAssemblyRunner)->assemble());

        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command)
            && in_array('privacy-policy:assemble', $process->command, true)
            && $process->timeout < 60);
    }

    public function test_a_process_that_ends_badly_is_no_policy_and_the_log_never_says_what_it_printed(): void
    {
        $log = Log::spy();
        $line = PolicyAssemblyOutput::toLine($this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble());

        // A fatal error after printing it, nothing readable, and a process that cannot even start
        Process::fake(['*' => Process::sequence()->push(Process::result($line, 'PHP Fatal error: secreto', 255))->push(Process::result('secreto'))]);
        $this->assertNull((new ProcessPolicyAssemblyRunner)->assemble());
        $this->assertNull((new ProcessPolicyAssemblyRunner)->assemble());
        Process::fake(static fn () => throw new RuntimeException('secreto'));
        $this->assertNull((new ProcessPolicyAssemblyRunner)->assemble());

        $log->shouldHaveReceived('warning')->times(3)->withArgs(static fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'secreto'));
    }
}
