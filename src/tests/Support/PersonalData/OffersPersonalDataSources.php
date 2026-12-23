<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use Mockery;

/**
 * Chooses which personal data sources the core offers and which modules are not running, for tests of
 * whoever consumes them (core#1058). Each source gets a container id of its own, in the
 * container, since the registry keeps classes, owned by the module its key names.
 */
trait OffersPersonalDataSources
{
    /**
     * Only these sources, in place of the core's.
     */
    protected function offerPersonalData(PersonalDataSourceInterface ...$sources): void
    {
        $registry = new PersonalDataSourceRegistry($this->app);

        foreach (array_values($sources) as $index => $source) {
            $id = 'tests.personal-data-source.'.$index;
            $this->app->bind($id, static fn (): PersonalDataSourceInterface => $source);
            $owner = explode('.', $source->key())[0];
            $registry->register($id, $owner === 'core' ? null : $owner);
        }

        $this->app->instance(PersonalDataSourceRegistryInterface::class, $registry);
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
    }

    /**
     * @param  list<string>  $modules
     * @param  list<string>  $uninstalled  those of them that left their data when they were uninstalled
     */
    protected function withInactiveModules(array $modules, array $uninstalled = []): void
    {
        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn(new ModulesNotRunningDTO($modules, [], $uninstalled));
        $inactive->shouldReceive('names')->andReturn($modules);
        $this->app->instance(InactiveModulesInterface::class, $inactive);
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
    }
}
