<?php

declare(strict_types=1);

namespace Tests\Unit\Modules;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Mockery;
use ReflectionMethod;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class ModuleLoaderEditableMailsTest extends TestCase
{
    public function test_module_mails_are_registered_under_the_module(): void
    {
        $mail = new class extends FakeEditableMail
        {
            public function key(): string
            {
                return 'example-module.reminder';
            }
        };

        $provider = new class($this->app) extends ModuleServiceProvider
        {
            /** @var list<class-string<EditableMailInterface>> */
            public static array $mails = [];

            public function moduleName(): string
            {
                return 'example-module';
            }

            public function registerEditableMails(): array
            {
                return self::$mails;
            }
        };
        $provider::$mails = [$mail::class];

        $this->registerEditableMails($provider);

        $registry = $this->app->make(EditableMailRegistryInterface::class);
        $this->assertSame('example-module', $registry->find('example-module.reminder')?->module);
    }

    public function test_a_module_without_editable_mails_registers_nothing(): void
    {
        $provider = new class($this->app) extends ModuleServiceProvider
        {
            public function moduleName(): string
            {
                return 'example-module';
            }
        };

        $this->assertSame([], $provider->registerEditableMails());
        $this->registerEditableMails($provider);

        $modules = array_map(static fn ($registration): ?string => $registration->module, $this->app->make(EditableMailRegistryInterface::class)->all());
        $this->assertNotContains('example-module', $modules);
    }

    private function registerEditableMails(ModuleServiceProvider $provider): void
    {
        $loader = new ModuleLoader(
            $this->app,
            Mockery::mock(EnabledModulesResolverInterface::class),
        );

        (new ReflectionMethod($loader, 'registerProviderEditableMails'))->invoke($loader, $provider, 'example-module');
    }
}
