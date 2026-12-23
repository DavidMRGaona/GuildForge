<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Mail\Preferences;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\Mail\FakeMailSubjectTitleSource;
use Tests\Support\Mail\MailSubjectTitleSourceContractTests;
use Tests\TestCase;

/** The contract checks module sources run, against a source that keeps it */
final class FakeMailSubjectTitleSourceContractTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MailSubjectTitleSourceContractTests;

    private FakeMailSubjectTitleSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = new FakeMailSubjectTitleSource;
        $this->app->instance(FakeMailSubjectTitleSource::class, $this->source);
        $this->app->make(MailSubjectTitleSourceRegistryInterface::class)->register(FakeMailSubjectTitleSource::class, 'example-module');
    }

    protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
    {
        return $this->source;
    }

    protected function mailSubjectTitleSourceOwner(): string
    {
        return 'example-module';
    }

    protected function createTitledSubject(UserModel $account): string
    {
        $id = (string) Str::uuid7();
        $this->source->set($id, 'Los ecos', $account);

        return $id;
    }

    protected function createTitledSubjectHiddenFrom(UserModel $account): string
    {
        return $this->createTitledSubject(UserModel::factory()->create());
    }

    protected function changeSubjectTitle(string $id): string
    {
        $this->source->set($id, 'Los ecos del norte');

        return 'Los ecos del norte';
    }
}
