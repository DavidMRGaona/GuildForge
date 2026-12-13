<?php

declare(strict_types=1);

namespace Tests\Support\Messaging;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\DTOs\ConversationContextDTO;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\SiteBlocks\LinkTargetRule;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * What every conversation context must do (core#905). Extend ConversationContextTestCase, which
 * enables the module before each test, and say how to build the context and a thing with
 * participants:
 *
 *     final class CampaignRequestContextTest extends ConversationContextTestCase
 *     {
 *         protected ?string $moduleName = 'game-tables';
 *
 *         protected function conversationContext(): ConversationContextInterface
 *         {
 *             return $this->app->make(CampaignRequestContext::class);
 *         }
 *
 *         protected function createConversationContextId(): string
 *         {
 *             return $this->pendingRequest()->id;
 *         }
 *     }
 *
 * The test methods start with `test_conversation_context_` so they never clash with the class's own.
 */
trait ConversationContextContractTests
{
    /** The context under test, built from the container as the core builds it */
    abstract protected function conversationContext(): ConversationContextInterface;

    /** The module that registers the context */
    abstract protected function conversationContextOwner(): string;

    /** Creates a thing with at least one account participant and returns its id */
    abstract protected function createConversationContextId(): string;

    public function test_conversation_context_type_belongs_to_its_owner(): void
    {
        $context = $this->conversationContext();
        $key = SiteBlockKey::tryFrom($context->type());

        $this->assertInstanceOf(SiteBlockKey::class, $key, 'The type must be `<module>.<thing>`.');
        $this->assertSame($this->conversationContextOwner(), $key->owner(), 'The type must start with the module that registers it.');
        $this->assertLessThanOrEqual(ParticipantRef::MAX_PARTY_TYPE_LENGTH, strlen($context->type()));
        $this->assertNotSame('', trim($context->label()), 'The context needs a label.');
    }

    public function test_conversation_context_is_registered_with_the_core(): void
    {
        $context = $this->conversationContext();

        $this->assertSame(
            $context::class,
            $this->app->make(ConversationContextRegistryInterface::class)->classFor($context->type()),
            'Return the class from registerConversationContexts().',
        );
    }

    public function test_conversation_context_limits_stay_within_the_cores(): void
    {
        $context = $this->conversationContext();

        $this->assertGreaterThan(0, $context->maxBodyLength());
        $this->assertLessThanOrEqual(MessagingRules::MAX_BODY_LENGTH, $context->maxBodyLength());
        $this->assertTrue($context->maxMessages() === null || $context->maxMessages() > 0);
    }

    public function test_conversation_context_names_its_participants_and_describes_the_thing_to_them(): void
    {
        $context = $this->conversationContext();
        $id = $this->createConversationContextId();
        $participants = $context->participants($id);

        $this->assertNotSame([], $participants, 'A thing with participants must name them.');
        $categories = $this->app->make(MailCategoryRegistryInterface::class);
        $accounts = 0;
        foreach ($participants as $participant) {
            $this->assertInstanceOf(MailCategoryDTO::class, $categories->find($context->mailCategory($participant)), 'mailCategory() must give a registered category.');

            if (! $participant->isAccount()) {
                continue;
            }

            $accounts++;
            $described = $context->describe($id, $participant->id);
            $this->assertInstanceOf(ConversationContextDTO::class, $described, 'A participant must see the thing described.');
            $this->assertTrue($described->url === null || LinkTargetRule::normalize($described->url) !== null, 'The link must be a site path or https.');
        }

        $this->assertGreaterThan(0, $accounts, 'Use a thing with at least one account participant.');
    }
}
