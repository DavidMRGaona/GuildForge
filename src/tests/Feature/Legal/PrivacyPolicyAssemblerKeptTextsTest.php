<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\Legal\OwnAlphaPieces;
use Tests\Support\Legal\OwnForumPieces;
use Tests\TestCase;

/**
 * Whose text each module has in the assembled policy (core#1288): its own, the copy kept of what it said, the
 * core's reserve or nobody's, in that order. `forum` has a reserve and `alpha-club` has none.
 */
final class PrivacyPolicyAssemblerKeptTextsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_copy_goes_before_the_reserve(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'forum', 'version' => '1.4.0', 'installed_at' => now()]);
        $this->keep('forum', OwnForumPieces::class, '1.4.0');

        $assembly = $this->assemble(new ModulesNotRunningDTO(['forum'], []));

        $this->assertSame(['forum' => '1.4.0'], $assembly->keptTextModules);
        $this->assertSame([], $assembly->reserveModules);
        $this->assertStringContainsString('Conversaciones del foro', $assembly->html);
        $this->assertStringNotContainsString('<h3>Foro</h3>', $assembly->html);
        $this->assertTrue($assembly->isComplete());
    }

    public function test_what_the_module_says_now_goes_before_the_copy(): void
    {
        $this->keep('alpha-club', OwnAlphaPieces::class, '1.4.0');
        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->register(OwnAlphaPieces::class, 'alpha-club');

        $assembly = $this->assemble(new ModulesNotRunningDTO([], []));

        $this->assertSame(['alpha-club'], $assembly->ownTextModules);
        $this->assertSame([], $assembly->keptTextModules);
    }

    public function test_without_a_copy_the_reserve_is_used_and_without_a_reserve_the_module_is_named(): void
    {
        $assembly = $this->assemble(new ModulesNotRunningDTO(['alpha-club', 'forum'], []));

        $this->assertSame(['forum'], $assembly->reserveModules);
        $this->assertSame([], $assembly->keptTextModules);
        $this->assertEquals([new PolicyGapDTO('alpha-club', PolicyGapReason::NoText, false)], $assembly->gaps);
    }

    public function test_a_module_that_did_not_load_says_what_was_kept_and_stays_listed(): void
    {
        $this->keep('alpha-club', OwnAlphaPieces::class, '1.4.0');

        $assembly = $this->assemble(new ModulesNotRunningDTO([], ['alpha-club']));

        $this->assertSame(['alpha-club' => '1.4.0'], $assembly->keptTextModules);
        $this->assertEquals([new PolicyGapDTO('alpha-club', PolicyGapReason::NotLoaded, false, keptTextUsed: true)], $assembly->gaps);
        $this->assertFalse($assembly->isComplete());
    }

    public function test_a_copy_that_cannot_be_read_leaves_the_policy_incomplete_even_with_a_reserve(): void
    {
        $this->keep('forum', OwnForumPieces::class, '1.4.0');
        KeptPolicyPiecesModel::query()->update(['pieces' => '{}']);

        $assembly = $this->assemble(new ModulesNotRunningDTO(['forum'], []));

        $this->assertFalse($assembly->isComplete());
        $this->assertEquals([new PolicyGapDTO('forum', PolicyGapReason::KeptTextUnreadable, true)], $assembly->gaps);
        $this->assertSame([], $assembly->withoutText());
        $this->assertStringContainsString('<h3>Foro</h3>', $assembly->html);
    }

    public function test_a_copy_that_cannot_be_read_of_a_module_without_a_reserve_is_said_and_the_module_has_no_text(): void
    {
        $this->keep('alpha-club', OwnAlphaPieces::class, '1.4.0');
        KeptPolicyPiecesModel::query()->update(['pieces' => '{}']);

        $assembly = $this->assemble(new ModulesNotRunningDTO(['alpha-club'], []));

        $this->assertEquals([
            new PolicyGapDTO('alpha-club', PolicyGapReason::KeptTextUnreadable, false),
            new PolicyGapDTO('alpha-club', PolicyGapReason::NoText, false),
        ], $assembly->gaps);
        $this->assertCount(1, $assembly->withoutText());
        $this->assertStringNotContainsString('Club alfa', $assembly->html);
    }

    public function test_copies_that_cannot_be_read_at_all_are_said_of_every_module_that_needed_one(): void
    {
        Schema::drop('kept_policy_pieces');
        $registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);
        $registry->register(OwnAlphaPieces::class, 'alpha-club');
        $registry->markUndeclared('contacts');

        $assembly = $this->assemble(new ModulesNotRunningDTO(['forum'], []));

        $this->assertFalse($assembly->isComplete());
        $this->assertSame(['contacts', 'forum'], array_map(static fn (PolicyGapDTO $gap): string => $gap->module, $assembly->gaps));
        $this->assertSame(['alpha-club'], $assembly->ownTextModules);
    }

    private function assemble(ModulesNotRunningDTO $running): PolicyAssemblyDTO
    {
        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn($running);
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        return $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();
    }

    /**
     * @param  class-string  $class
     */
    private function keep(string $module, string $class, string $version): void
    {
        $this->app->make(KeptPolicyPiecesInterface::class)->keep((new PiecesBuilder($this->app))->build($module, [$class]), $version);
    }
}
