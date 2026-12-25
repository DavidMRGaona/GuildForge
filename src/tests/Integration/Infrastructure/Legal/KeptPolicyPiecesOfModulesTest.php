<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyPiecesReviewDTO;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Application\Legal\Services\PolicyPiecesKeepRunnerInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyPiecesReviewOutcome;
use App\Domain\Modules\Exceptions\ModuleCannotUninstallException;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Legal\FakePolicyPiecesKeepRunner;
use Tests\Support\Legal\WritesPolicyModules;
use Tests\TestCase;

/**
 * What a real module says in the privacy policy outlives the module (core#1288): while it is off, after an
 * update that broke what it says, and once uninstalled, for as long as it may have left data.
 */
final class KeptPolicyPiecesOfModulesTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WritesPolicyModules;

    private const string BROKEN = 'public function uses(): array { throw new \RuntimeException("no"); }';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useModulesFolder();
        // As a process started now would do, but in this one, where the test's database is
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, new FakePolicyPiecesKeepRunner(function (string $module): bool {
            $this->startAgain();
            $this->app->make(PolicyPiecesKeeperInterface::class)->review($module);

            return true;
        }));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_a_module_turned_off_goes_on_saying_what_it_said(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $live = $this->assembly();
        $this->assertSame(['book-club'], $live->ownTextModules);

        $this->manager()->disable(ModuleName::fromString('book-club'));
        $off = $this->assembly();

        $this->assertSame($live->html, $off->html);
        $this->assertSame([], $off->ownTextModules);
        $this->assertSame(['book-club' => '1.0.0'], $off->keptTextModules);
        $this->assertTrue($off->isComplete());
    }

    public function test_turning_a_module_on_asks_a_new_process_to_keep_what_it_says(): void
    {
        $runner = new FakePolicyPiecesKeepRunner;
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, $runner);
        $this->writeModule('1.0.0');
        $this->manager()->discover();
        $this->assertSame([], $runner->modules, 'On the site, but never turned on');

        $this->manager()->enable(ModuleName::fromString('book-club'));

        $this->assertSame(['book-club'], $runner->modules);
    }

    public function test_an_update_replaces_the_copy_and_says_its_version(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->update('1.1.0', 'Las lecturas y las reseñas que escribe.');
        $this->manager()->disable(ModuleName::fromString('book-club'));
        $off = $this->assembly();

        $this->assertSame(['book-club' => '1.1.0'], $off->keptTextModules);
        $this->assertStringContainsString('Las lecturas y las reseñas que escribe.', $off->html);
        $this->assertStringNotContainsString('Las lecturas que apunta.', $off->html);
    }

    /**
     * @return iterable<string, array{array{text?: ?string, declares?: string, pieces?: ?string}, string}>
     */
    public static function brokenVersions(): iterable
    {
        yield 'a text that is not allowed' => [['text' => 'Las lecturas<script>alert(1)</script>.'], 'invalid'];
        yield 'a class that throws' => [['pieces' => 'public function uses(): array { throw new \RuntimeException("no"); }'], 'build'];
        yield 'a class that is not there' => [['text' => null, 'declares' => 'public function registerPrivacyPolicyPieces(): array { return [Missing::class]; }'], 'build'];
        yield 'a hook that throws' => [['text' => null, 'declares' => 'public function registerPrivacyPolicyPieces(): array { throw new \RuntimeException("no"); }'], 'hook'];
        yield 'pieces, and nothing kept about people' => [['declares' => 'public function keepsNoPersonalData(): bool { return true; }'], 'contradiction'];
    }

    /**
     * @param  array{text?: ?string, declares?: string, pieces?: ?string}  $broken
     */
    #[DataProvider('brokenVersions')]
    public function test_a_version_that_cannot_say_its_text_never_replaces_the_good_copy(array $broken, string $cause): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->update('2.0.0', ...$broken);
        $assembly = $this->assembly();

        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
        $this->assertStringContainsString('Las lecturas que apunta.', $assembly->html);
        $this->assertSame(['book-club' => '1.0.0'], $assembly->keptTextModules);
        $this->assertFalse($assembly->isComplete());
        $this->assertCount(1, $assembly->gaps);
        $this->assertSame(PolicyGapReason::Unreadable, $assembly->gaps[0]->reason);
        $this->assertSame($cause, $assembly->gaps[0]->cause);
        $this->assertTrue($assembly->gaps[0]->keptTextUsed);
        $this->assertFalse($assembly->gaps[0]->reserveUsed);
    }

    public function test_a_version_that_says_nothing_never_takes_the_good_copy_away(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        // It offers no piece and does not say it keeps nothing
        $this->update('2.0.0', text: null);
        $undeclared = $this->assembly();
        // It offers a class in which there is nothing
        $this->update('3.0.0', pieces: '');

        // Most likely it lost its declaration: its text goes on, and nobody takes it for good
        $this->assertSame(['book-club' => '1.0.0'], $undeclared->keptTextModules);
        $this->assertOutdated($undeclared);
        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
    }

    public function test_a_version_that_keeps_nothing_about_people_leaves_no_copy(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->update('2.0.0', text: null, declares: 'public function keepsNoPersonalData(): bool { return true; }');

        $this->assertDatabaseEmpty('kept_policy_pieces');
        $this->manager()->disable(ModuleName::fromString('book-club'));
        $this->assertSame([], $this->assembly()->keptTextModules);
    }

    public function test_a_module_uninstalled_keeping_its_data_goes_on_saying_what_it_said(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $live = $this->assembly();

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $gone = $this->assembly();

        $this->assertDirectoryDoesNotExist($this->modulesPath.'/book-club');
        $this->assertSame($live->html, $gone->html);
        $this->assertSame(['book-club' => '1.0.0'], $gone->keptTextModules);
        $this->assertTrue($gone->isComplete());
    }

    /**
     * The last chance: once its files are gone nobody can read it.
     */
    public function test_what_was_never_kept_is_kept_on_uninstalling_even_when_the_module_is_off(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->disable(ModuleName::fromString('book-club'));
        KeptPolicyPiecesModel::query()->delete();
        $this->startAgain();

        $this->manager()->uninstall(ModuleName::fromString('book-club'));

        $this->assertSame(['book-club' => '1.0.0'], $this->assembly()->keptTextModules);
    }

    public function test_uninstalling_a_broken_version_keeps_the_copy_of_the_last_good_one(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->update('2.0.0', pieces: 'public function uses(): array { throw new \RuntimeException("no"); }');

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $gone = $this->assembly();

        $this->assertSame(['book-club' => '1.0.0'], $gone->keptTextModules);
        $this->assertStringContainsString('Las lecturas que apunta.', $gone->html);
        $this->assertSame('2.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertOutdated($gone);
    }

    /**
     * It ran, so its data may be other than what the copy says.
     */
    public function test_a_broken_version_turned_off_is_not_described_by_the_copy_of_an_earlier_one(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->update('2.0.0', pieces: 'public function uses(): array { throw new \RuntimeException("no"); }');

        $this->manager()->disable(ModuleName::fromString('book-club'));
        $off = $this->assembly();

        $this->assertStringContainsString('Las lecturas que apunta.', $off->html);
        $this->assertOutdated($off);

        // Its files gone, it is no less true that it ran
        File::deleteDirectory($this->modulesPath.'/book-club');
        $this->assertOutdated($this->assembly());
    }

    public function test_losing_the_declaration_is_warned_only_for_a_module_that_had_one(): void
    {
        $log = Log::spy();
        $undeclared = static fn (string $message, array $context = []): bool => ($context['reason'] ?? null) === 'undeclared';

        $this->install('1.0.0', null);
        $log->shouldNotHaveReceived('warning', $undeclared);

        $this->update('1.1.0', 'Las lecturas que apunta.');
        $this->update('1.2.0', null);
        $log->shouldHaveReceived('warning')->withArgs($undeclared)->once();
    }

    /**
     * A deployment replaces the files with no update of the panel: module:discover finds the new version.
     */
    public function test_a_module_updated_while_it_is_off_is_not_left_behind_until_the_daily_review(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->disable(ModuleName::fromString('book-club'));

        $this->writeModule('1.1.0', 'Las reseñas que escribe.');
        $this->manager()->discover();
        $off = $this->assembly();

        $this->assertSame(['book-club' => '1.1.0'], $off->keptTextModules);
        $this->assertTrue($off->isComplete());
    }

    public function test_a_module_uninstalled_before_its_version_was_noted_counts_as_outdated(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        UninstalledModuleModel::query()->update(['version' => null]);

        $this->assertOutdated($this->assembly());
    }

    public function test_putting_it_back_and_taking_it_away_again_leaves_what_was_noted_the_first_time(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->writeModule('2.0.0');
        $this->manager()->discover();

        $this->manager()->uninstall(ModuleName::fromString('book-club'));

        $this->assertSame('1.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertTrue($this->assembly()->isComplete());
    }

    public function test_uninstalling_a_broken_version_that_never_said_anything_names_the_module(): void
    {
        $this->install('1.0.0', pieces: 'public function uses(): array { throw new \RuntimeException("no"); }');

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $gone = $this->assembly();

        $this->assertFalse($gone->isComplete());
        $this->assertSame('book-club', $gone->withoutText()[0]->module);
    }

    public function test_a_module_uninstalled_deleting_its_data_takes_its_text_with_it(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->manager()->uninstall(ModuleName::fromString('book-club'), deleteData: true);
        $gone = $this->assembly();

        $this->assertFalse(Schema::hasTable('bookclub_readers'));
        $this->assertDatabaseEmpty('kept_policy_pieces');
        $this->assertStringNotContainsString('Club de lectura', $gone->html);
        $this->assertTrue($gone->isComplete());
    }

    public function test_putting_it_back_only_to_delete_its_data_takes_the_text_away(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->writeModule('1.0.0');
        $this->manager()->discover();

        // On the site again but never turned on: its old data is still there, and so is its text
        $this->review();
        $this->assertSame(['book-club' => '1.0.0'], $this->assembly()->keptTextModules);

        $this->manager()->uninstall(ModuleName::fromString('book-club'), deleteData: true);

        $this->assertDatabaseEmpty('kept_policy_pieces');
    }

    /**
     * Nothing undone proves nothing: the note of the first uninstall stays, and so does the text.
     */
    public function test_deleting_the_data_with_a_version_without_the_old_migrations_keeps_the_text(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->writeModule('2.0.0', migration: false);
        $this->manager()->discover();

        $this->manager()->uninstall(ModuleName::fromString('book-club'), deleteData: true);

        $this->assertTrue(Schema::hasTable('bookclub_readers'));
        $this->assertSame(['book-club' => '1.0.0'], $this->assembly()->keptTextModules);
    }

    public function test_a_module_never_turned_on_leaves_no_copy(): void
    {
        $this->writeModule('1.0.0');
        $this->manager()->discover();

        $this->assertSame(PolicyPiecesReviewOutcome::NotInstalled, $this->review()->outcome);
        $this->assertSame([], $this->app->make(PolicyPiecesKeeperInterface::class)->modules());

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->assertDatabaseEmpty('kept_policy_pieces');
    }

    /**
     * How the sites of today get their copies: nothing fills them in but the daily review.
     */
    public function test_the_review_keeps_what_a_module_that_was_already_off_says(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->disable(ModuleName::fromString('book-club'));
        KeptPolicyPiecesModel::query()->delete();

        $review = $this->review();

        $this->assertSame(PolicyPiecesReviewOutcome::Kept, $review->outcome);
        $this->assertSame(['book-club' => '1.0.0'], $this->assembly()->keptTextModules);
        $this->assertSame(PolicyPiecesReviewOutcome::Unchanged, $this->review()->outcome);
    }

    public function test_a_module_no_longer_compatible_keeps_its_copy(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->writeModule('2.0.0', core: '^100.0');
        $this->manager()->discover();
        $this->review();
        $assembly = $this->assembly();

        $this->assertSame(['book-club' => '1.0.0'], $assembly->keptTextModules);
        $this->assertTrue($assembly->isComplete());

        // It never ran, so the data an uninstall leaves is that of the version before it
        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->assertSame('1.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertTrue($this->assembly()->isComplete());
    }

    /**
     * The core goes up under it: it is not compatible now, but it was, and its data is its own (core#1319).
     */
    public function test_a_broken_version_that_ran_and_stopped_being_compatible_is_still_outdated(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->update('2.0.0', pieces: self::BROKEN);

        $this->stopBeingCompatible('2.0.0');
        $this->assertOutdated($this->assembly());

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->assertSame('2.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertOutdated($this->assembly());
    }

    public function test_a_good_version_that_stopped_being_compatible_is_described_by_its_own_copy(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->update('2.0.0', 'Las reseñas que escribe.');

        $this->stopBeingCompatible('2.0.0');
        $this->assertTrue($this->assembly()->isComplete());

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->assertSame('2.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertTrue($this->assembly()->isComplete());
    }

    /**
     * Three versions, three states: the copy is of the first, the data of the second and the files of the third.
     */
    public function test_the_data_is_of_the_last_version_that_ran_and_not_of_the_one_that_never_did(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->update('2.0.0', pieces: self::BROKEN);

        $this->stopBeingCompatible('3.0.0');
        $this->assertOutdated($this->assembly());

        $this->manager()->uninstall(ModuleName::fromString('book-club'));
        $this->assertSame('2.0.0', UninstalledModuleModel::query()->sole()->version);
        $this->assertOutdated($this->assembly());
    }

    /**
     * It could run, so its data may be its own, whatever was noted: the process that notes it did not end well.
     */
    public function test_a_version_that_can_run_counts_even_when_nobody_noted_it(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->disable(ModuleName::fromString('book-club'));
        $this->app->instance(PolicyPiecesKeepRunnerInterface::class, new FakePolicyPiecesKeepRunner(static fn (): bool => false));
        $this->app->forgetInstance(ModuleManagerServiceInterface::class);

        $this->writeModule('2.0.0', pieces: self::BROKEN);
        $this->manager()->discover();

        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->ran_version);
        $this->assertOutdated($this->assembly());
    }

    public function test_without_knowing_which_version_ran_the_copy_counts_as_outdated(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->stopBeingCompatible('2.0.0');
        $this->assertTrue($this->assembly()->isComplete());

        KeptPolicyPiecesModel::query()->update(['ran_version' => null]);

        $this->assertOutdated($this->assembly());
    }

    /**
     * Before, because a class that does not fit the contract ends the process there.
     */
    public function test_the_version_that_runs_is_noted_before_its_pieces_are_asked(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->update('2.0.0', pieces: "public function uses(): array { config(['policy.seen' => \Illuminate\Support\Facades\DB::table('kept_policy_pieces')->value('ran_version')]); throw new \RuntimeException('no'); }");

        $this->assertSame('2.0.0', config('policy.seen'));
        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
    }

    public function test_a_version_that_runs_leaves_no_copy_of_a_module_that_never_said_anything(): void
    {
        $this->install('1.0.0', null);

        $this->assertDatabaseEmpty('kept_policy_pieces');
    }

    public function test_a_module_that_contradicts_itself_about_what_it_keeps_never_loses_its_copy(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->update('2.0.0', text: null, declares: 'public function keepsNoPersonalData(): bool { return true; } public function registerPersonalDataSources(): array { return [self::class]; }');

        $this->assertSame('sources_contradiction', $this->review()->reason);
        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);

        // Running, it is named, with what it said before in its place (core#1322)
        $assembly = $this->assembly();
        $this->assertFalse($assembly->isComplete());
        $this->assertEquals([new PolicyGapDTO('book-club', PolicyGapReason::Unreadable, false, 'sources_contradiction', '-', keptTextUsed: true)], $assembly->gaps);
        $this->assertStringContainsString('Las lecturas que apunta.', $assembly->html);

        // Off, it is not asked by the policy, and the copy is not of what it is now
        $this->manager()->disable(ModuleName::fromString('book-club'));
        $this->assertOutdated($this->assembly());
    }

    /**
     * Off, nobody marked it while loading: only the review itself stands between it and its copy.
     */
    public function test_a_module_that_is_off_and_contradicts_itself_never_loses_its_copy(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->manager()->disable(ModuleName::fromString('book-club'));

        $this->update('2.0.0', text: null, declares: 'public function keepsNoPersonalData(): bool { return true; } public function registerPersonalDataSources(): array { return [self::class]; }');

        $this->assertSame('sources_contradiction', $this->review()->reason);
        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
    }

    public function test_it_is_asked_in_spanish_whatever_the_language_of_the_process(): void
    {
        $this->app->setLocale('en');

        $this->install('1.0.0', pieces: "public function recipients(): array { return [new \\App\\Application\\Legal\\DTOs\\PolicyLineDTO('Lo que se lee en '.app()->getLocale().'.')]; }");

        $this->assertStringContainsString('Lo que se lee en es.', KeptPolicyPiecesModel::query()->sole()->pieces);
        $this->assertSame('en', $this->app->getLocale());
    }

    /**
     * What was asked is no longer what is installed: another process changed it meanwhile.
     */
    public function test_nothing_is_kept_of_a_version_that_changed_while_it_was_asked(): void
    {
        $this->install('1.0.0', pieces: "public function uses(): array { \\Illuminate\\Support\\Facades\\DB::table('modules')->update(['version' => '1.0.1']); ".$this->body(self::uses('Las lecturas que apunta.')).' }');

        $this->assertDatabaseEmpty('kept_policy_pieces');
    }

    /**
     * In the middle of an update the files are the new ones and the database still says the old version: if
     * it fails, the old files come back.
     */
    public function test_nothing_is_kept_while_the_files_and_the_database_say_different_versions(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');

        $this->writeModule('2.0.0', 'Otra cosa.');
        $review = $this->review();

        $this->assertSame(PolicyPiecesReviewOutcome::Refused, $review->outcome);
        $this->assertSame('changing', $review->reason);
        $this->assertSame('1.0.0', KeptPolicyPiecesModel::query()->sole()->version);
    }

    /**
     * Between a deployment and its migration, for example.
     */
    public function test_nothing_is_uninstalled_while_its_text_could_not_be_kept(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $unreadable = Mockery::mock(KeptPolicyPiecesInterface::class);
        $unreadable->shouldReceive('assertAvailable')->andThrow(new RuntimeException('no such table'));
        $this->app->instance(KeptPolicyPiecesInterface::class, $unreadable);
        $this->app->forgetInstance(ModuleManagerServiceInterface::class);

        foreach ([false, true] as $deleteData) {
            try {
                $this->manager()->uninstall(ModuleName::fromString('book-club'), $deleteData);
                $this->fail('The uninstall should have been refused.');
            } catch (ModuleCannotUninstallException $exception) {
                $this->assertSame(__('modules.errors.uninstalled_notes_unreadable'), $exception->getMessage());
            }
        }

        $this->assertDatabaseHas('modules', ['name' => 'book-club', 'status' => 'enabled']);
        $this->assertFileExists($this->modulesPath.'/book-club/module.json');
        $this->assertTrue(Schema::hasTable('bookclub_readers'));
    }

    public function test_an_uninstall_that_fails_halfway_leaves_the_text_as_it_was(): void
    {
        $this->install('1.0.0', 'Las lecturas que apunta.');
        $this->app->make('events')->listen('eloquent.saved: '.UninstalledModuleModel::class, static fn () => throw new RuntimeException('Lost in the middle'));

        try {
            $this->manager()->uninstall(ModuleName::fromString('book-club'));
            $this->fail('The uninstall should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Lost in the middle', $exception->getMessage());
        }

        $this->assertDatabaseHas('modules', ['name' => 'book-club']);
        $this->assertDatabaseCount('kept_policy_pieces', 1);
        $this->assertSame(0, UninstalledModuleModel::query()->count());
    }

    /**
     * The files say they need a later core, which is what a module sees when the core changes under it.
     */
    private function stopBeingCompatible(string $version): void
    {
        $this->writeModule($version, pieces: self::BROKEN, core: '^100.0');
        $this->startAgain();
        $this->manager()->discover();
        $this->review();
    }

    private function assertOutdated(PolicyAssemblyDTO $assembly): void
    {
        $this->assertFalse($assembly->isComplete());
        $this->assertEquals([new PolicyGapDTO('book-club', PolicyGapReason::KeptTextOutdated, false, keptTextUsed: true)], $assembly->gaps);
        $this->assertSame([], $assembly->withoutText());
    }

    /**
     * What is between the braces of a method.
     */
    private function body(string $method): string
    {
        return substr($method, (int) strpos($method, '{') + 1, (int) strrpos($method, '}') - (int) strpos($method, '{') - 1);
    }

    private function install(string $version, ?string $text = 'Las lecturas que apunta.', ?string $pieces = null): void
    {
        $this->writeModule($version, $text, pieces: $pieces);
        $this->manager()->discover();
        $this->manager()->enable(ModuleName::fromString('book-club'));
        $this->review();
    }

    private function update(string $version, ?string $text = 'Las lecturas que apunta.', string $declares = '', ?string $pieces = null): void
    {
        $this->writeModule($version, $text, $declares, $pieces);
        $this->startAgain();
        $this->manager()->discover();
        $this->review();
    }

    private function review(): PolicyPiecesReviewDTO
    {
        $this->startAgain();

        return $this->app->make(PolicyPiecesKeeperInterface::class)->review('book-club');
    }
}
