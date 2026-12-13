<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Messaging;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Messaging\ConversationContextContractTests;
use Tests\Support\Messaging\FakeConversationContext;
use Tests\TestCase;

/**
 * The contract checks modules run (core#905), run here against the core's own double so they are
 * known to pass for a context that does what the contract says.
 */
final class ConversationContextContractTest extends TestCase
{
    use ConversationContextContractTests;
    use LazilyRefreshDatabase;

    private FakeConversationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = new FakeConversationContext;
        $this->app->instance(FakeConversationContext::class, $this->context);
        app(ConversationContextRegistryInterface::class)->register(FakeConversationContext::class, 'example');
        app(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.requests', section: 'Example', label: 'Requests', description: 'D'),
            'example',
        );
    }

    protected function conversationContext(): ConversationContextInterface
    {
        return $this->context;
    }

    protected function conversationContextOwner(): string
    {
        return 'example';
    }

    protected function createConversationContextId(): string
    {
        $this->context->participants['r1'] = [ParticipantRef::account((string) UserModel::factory()->create()->id)];

        return 'r1';
    }
}
