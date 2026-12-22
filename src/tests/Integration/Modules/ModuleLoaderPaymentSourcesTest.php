<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleLoader;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Booting a module registers its payment sources under its name (core#1024) */
final class ModuleLoaderPaymentSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $modulesPath;

    private string $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Unique namespace per test: provider classes cannot be unloaded between tests
        $this->namespace = 'Modules\\PaymentBoot'.str_replace('.', '', uniqid('S', true));
        $this->modulesPath = sys_get_temp_dir().'/gf-payment-boot-'.bin2hex(random_bytes(8));
        config(['modules.path' => $this->modulesPath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->modulesPath);
        parent::tearDown();
    }

    public function test_booting_a_module_registers_its_payment_sources_under_its_name(): void
    {
        $this->writeModule(withSources: true);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        $registration = $this->app->make(PaymentSourceRegistryInterface::class)->find('payment-boot.fee');
        $this->assertNotNull($registration);
        $this->assertSame('payment-boot', $registration->module);
        $this->assertSame($this->namespace.'\\FeePaymentSource', $registration->class);
    }

    public function test_a_module_without_payment_sources_registers_none(): void
    {
        $this->writeModule(withSources: false);

        $this->app->make(ModuleLoader::class)->bootModule($this->module());

        // The core offers none of its own either
        $this->assertSame([], $this->app->make(PaymentSourceRegistryInterface::class)->all());
    }

    private function module(): Module
    {
        $module = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString('payment-boot'));
        $this->assertNotNull($module);

        return $module;
    }

    private function writeModule(bool $withSources): void
    {
        File::ensureDirectoryExists($this->modulesPath.'/payment-boot/src');

        $hook = $withSources ? <<<'PHP'

    public function registerPaymentSources(): array
    {
        return [FeePaymentSource::class];
    }
PHP : '';

        File::put($this->modulesPath.'/payment-boot/src/PaymentBootServiceProvider.php', <<<PHP
<?php

namespace {$this->namespace};

use App\\Modules\\ModuleServiceProvider;

class PaymentBootServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'payment-boot';
    }
{$hook}
}
PHP);

        File::put($this->modulesPath.'/payment-boot/src/FeePaymentSource.php', <<<PHP
<?php

namespace {$this->namespace};

use Tests\\Support\\Payments\\FakePaymentSource;

class FeePaymentSource extends FakePaymentSource
{
    public function type(): string
    {
        return 'payment-boot.fee';
    }
}
PHP);

        ModuleModel::factory()->enabled()->create([
            'name' => 'payment-boot',
            'path' => $this->modulesPath.'/payment-boot',
            'namespace' => $this->namespace,
            'provider' => 'PaymentBootServiceProvider',
            'installed_at' => now(),
        ]);
    }
}
