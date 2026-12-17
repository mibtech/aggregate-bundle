<?php

use Mibtech\FoundryBundle\Chat\AnswerEvents;
use Mibtech\FoundryBundle\Chat\AnswerLauncher;
use Mibtech\FoundryBundle\Chat\AnswerTail;
use Mibtech\FoundryBundle\Chat\ChatAfterAnswer;
use Mibtech\FoundryBundle\Chat\ChatAgentFactory;
use Mibtech\FoundryBundle\Chat\ChatJobFailedListener;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\ChatSpend;
use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Chat\ContextBuilder;
use Mibtech\FoundryBundle\Chat\ContextTrimmer;
use Mibtech\FoundryBundle\Chat\ConversationLock;
use Mibtech\FoundryBundle\Chat\ConversationTitler;
use Mibtech\FoundryBundle\Chat\Doctrine\ConversationOwnerExtension;
use Mibtech\FoundryBundle\Chat\Doctrine\WriteProposalSchemaListener;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Mibtech\FoundryBundle\Chat\LostAnswers;
use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Mibtech\FoundryBundle\Chat\MessageHandler\WriteAnswerHandler;
use Mibtech\FoundryBundle\Chat\MeteredPlatform;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\Scheduler\PurgeConversations;
use Mibtech\FoundryBundle\Chat\Scheduler\ReapLostAnswers;
use Mibtech\FoundryBundle\Chat\Security\ChatAccessVoter;
use Mibtech\FoundryBundle\Chat\ShownThread;
use Mibtech\FoundryBundle\Chat\State\ConversationDeleteProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationRenameProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationStreamProvider;
use Mibtech\FoundryBundle\Chat\State\RegenerateProcessor;
use Mibtech\FoundryBundle\Chat\State\SelectMessageProcessor;
use Mibtech\FoundryBundle\Chat\State\SendMessageProcessor;
use Mibtech\FoundryBundle\Chat\State\StopMessageProcessor;
use Mibtech\FoundryBundle\Chat\StopSignal;
use Mibtech\FoundryBundle\Chat\Tool\AggregateTool;
use Mibtech\FoundryBundle\Chat\Tool\FieldDescriber;
use Mibtech\FoundryBundle\Chat\Tool\FilterDescriber;
use Mibtech\FoundryBundle\Chat\Tool\GetItemTool;
use Mibtech\FoundryBundle\Chat\Tool\ListParameters;
use Mibtech\FoundryBundle\Chat\Tool\ListResourcesTool;
use Mibtech\FoundryBundle\Chat\Tool\QueryCollectionTool;
use Mibtech\FoundryBundle\Chat\Tool\ResourceCatalog;
use Mibtech\FoundryBundle\Chat\Tool\SubRequestReader;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolError;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Mibtech\FoundryBundle\Chat\Tool\TreatedParameters;
use Mibtech\FoundryBundle\Chat\TurnRecord;
use Mibtech\FoundryBundle\Chat\UserRightsWritePolicy;
use Mibtech\FoundryBundle\Chat\Validator\ChatLanguageValidator;
use Mibtech\FoundryBundle\Chat\Validator\ChatMessageLengthValidator;
use Mibtech\FoundryBundle\Chat\Validator\ClientToolsValidator;
use Mibtech\FoundryBundle\MibtechFoundryBundle;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Platform;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    foreach ([ConversationRepository::class, ConversationMessageRepository::class, ConversationMessageEventRepository::class] as $repository) {
        $services->set($repository)
            ->args([service('doctrine')])
            ->tag('doctrine.repository_service');
    }

    $services->set(WriteProposalSchemaListener::class)
        ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);

    // Replaced by a project that limits what the chat may propose.
    $services->set(WritePolicyInterface::class, UserRightsWritePolicy::class);

    $services->set(ToolError::class);

    $services->set(SubRequestReader::class)
        ->args([service('http_kernel'), service('request_stack'), service('translator')]);

    $services->set(ResourceCatalog::class)
        ->args([
            service('api_platform.metadata.resource.name_collection_factory'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
            service('router'),
            service('api_platform.security.resource_access_checker')->nullOnInvalid(),
        ]);

    $services->set(TreatedParameters::class)
        ->args([service(SensitiveFieldResolver::class), service('doctrine')]);

    $services->set(ListParameters::class)
        ->args([service(TreatedParameters::class), service(ToolError::class)]);

    $services->set(FieldDescriber::class)
        ->args([
            service('serializer.mapping.class_metadata_factory'),
            service('property_info'),
            service(SensitiveFieldResolver::class),
            service(ResourceCatalog::class),
            service('doctrine'),
        ]);

    $services->set(FilterDescriber::class)
        ->args([service(TreatedParameters::class)]);

    $services->set(ListResourcesTool::class)
        ->args([service(ResourceCatalog::class), service(FieldDescriber::class), service(FilterDescriber::class), service(TreatedParameters::class), service(ToolError::class)])
        ->tag(ToolInterface::TAG);

    $services->set(GetItemTool::class)
        ->args([service(ResourceCatalog::class), service('router'), service(SubRequestReader::class), service(ToolError::class)])
        ->tag(ToolInterface::TAG);

    $services->set(QueryCollectionTool::class)
        ->args([service(ResourceCatalog::class), service(ListParameters::class), service(FieldDescriber::class), service(SubRequestReader::class), service(ToolError::class), param('mibtech_foundry.chat.tools.reading_bound')])
        ->tag(ToolInterface::TAG);

    $services->set(AggregateTool::class)
        ->args([service(ResourceCatalog::class), service(ListParameters::class), service(SubRequestReader::class), service(ToolError::class), param('mibtech_foundry.chat.tools.reading_bound')])
        ->tag(ToolInterface::TAG);

    $services->set(Toolbox::class)
        ->args([tagged_iterator(ToolInterface::TAG), service('security.token_storage'), service(ChatIdentityInterface::class), service(ToolError::class), service('logger')]);

    $services->set(MibtechFoundryBundle::ANTHROPIC_PLATFORM, Platform::class)
        ->factory([AnthropicFactory::class, 'createPlatform'])
        ->args([env('ANTHROPIC_API_KEY'), service('http_client')->nullOnInvalid()]);

    $services->set(ChatAccessVoter::class)
        ->args([service('security.authorization_checker'), service(DirectCaller::class), param('mibtech_foundry.chat.access_expression')])
        ->tag('security.voter');

    $services->set(ConversationOwnerExtension::class)
        ->args([service('security.token_storage')])
        ->tag('api_platform.doctrine.orm.query_extension.collection')
        ->tag('api_platform.doctrine.orm.query_extension.item');

    foreach ([ChatMessageLengthValidator::class, ChatLanguageValidator::class] as $validator) {
        $services->set($validator)->args([service(ChatSettings::class)])->tag('validator.constraint_validator');
    }
    $services->set(ClientToolsValidator::class)->args([service(Toolbox::class)])->tag('validator.constraint_validator');

    $services->set(ChatSpend::class)
        ->args([service(ConversationMessageRepository::class), service(ChatSettings::class), service('clock')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(TurnRecord::class);

    $services->set(ChatAgentFactory::class)
        ->args([service(MeteredPlatform::class), service(ChatSettings::class)]);

    $services->set(ContextBuilder::class)
        ->args([service(TurnRecord::class), service(ChatSettings::class), service('clock')]);

    $services->set(ContextTrimmer::class)
        ->args([service(ChatAgentFactory::class), service(TurnRecord::class), service(ChatSettings::class)]);

    $services->set(ConversationTitler::class)
        ->args([service(ChatAgentFactory::class), service(ChatSettings::class)]);

    $services->set(StopSignal::class)
        ->args([service('doctrine.orm.entity_manager'), service('clock')]);

    $services->set(AnswerEvents::class)
        ->args([service(ConversationMessageEventRepository::class), service(ConversationMessageRepository::class), service('clock')]);

    $services->set(AnswerTail::class)
        ->args([service(ConversationMessageEventRepository::class), service(ConversationMessageRepository::class), service('clock')]);

    $services->set(LostAnswers::class)
        ->args([
            service(ConversationMessageRepository::class),
            service(ConversationRepository::class),
            service(AnswerEvents::class),
            service(ConversationMessageEventRepository::class),
            service('doctrine.orm.entity_manager'),
            service('translator'),
            service('clock'),
            service('logger'),
        ]);

    $services->set(ConversationLock::class)
        ->args([service(LostAnswers::class), service('clock')]);

    $services->set(ShownThread::class)
        ->args([service('translator')]);

    $services->set(AnswerLauncher::class)
        ->args([
            service(AnswerTail::class),
            service(ChatSpend::class),
            service(ConversationMessageEventRepository::class),
            service('messenger.default_bus'),
            service('doctrine.orm.entity_manager'),
            service('api_platform.iri_converter'),
            service('security.token_storage'),
            service('translator'),
            service('clock'),
        ]);

    $services->set(ChatStream::class)
        ->args([
            service(ChatAgentFactory::class),
            service(Toolbox::class),
            service(StopSignal::class),
            service(ChatSpend::class),
            service(ContextBuilder::class),
            service(TurnRecord::class),
            service(ConversationRepository::class),
            service('doctrine.orm.entity_manager'),
            service('request_stack'),
            service('translator'),
            service('clock'),
            service('logger'),
        ]);

    $services->set(ChatAfterAnswer::class)
        ->args([service(ConversationTitler::class), service(ContextTrimmer::class), service(ChatSpend::class), service('doctrine.orm.entity_manager'), service('logger')]);

    $services->set(WriteAnswerHandler::class)
        ->args([
            service(ChatStream::class),
            service(ChatIdentityInterface::class),
            service(AnswerEvents::class),
            service(ChatAfterAnswer::class),
            service(ConversationMessageRepository::class),
            service(ChatSettings::class),
            service('doctrine.orm.entity_manager'),
            service('clock'),
        ])
        ->tag('messenger.message_handler', ['handles' => WriteAnswer::class]);

    $services->set(ChatJobFailedListener::class)
        ->args([service(LostAnswers::class)])
        ->tag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class]);

    $services->set(PurgeConversations::class)
        ->args([service(ConversationRepository::class), service(ConversationMessageEventRepository::class), service(ChatSettings::class), service('clock'), service('logger')])
        ->tag('scheduler.task', ['trigger' => 'every', 'frequency' => '1 day', 'schedule' => 'chat']);

    $services->set(ReapLostAnswers::class)
        ->args([service(LostAnswers::class)])
        ->tag('scheduler.task', ['trigger' => 'every', 'frequency' => 60, 'schedule' => 'chat']);

    $services->set(ConversationStreamProvider::class)
        ->args([service('api_platform.doctrine.orm.state.item_provider'), service(AnswerTail::class)])
        ->tag('api_platform.state_provider');

    $services->set(ConversationRenameProcessor::class)
        ->args([service('doctrine.orm.entity_manager')])
        ->tag('api_platform.state_processor');

    $services->set(ConversationDeleteProcessor::class)
        ->args([service('doctrine.orm.entity_manager'), service('clock')])
        ->tag('api_platform.state_processor');

    $services->set(SendMessageProcessor::class)
        ->args([
            service(AnswerLauncher::class),
            service(ContextBuilder::class),
            service(ConversationLock::class),
            service(ConversationRepository::class),
            service(ConversationMessageRepository::class),
            service('doctrine.orm.entity_manager'),
            service('security.token_storage'),
            service('translator'),
            service('clock'),
        ])
        ->tag('api_platform.state_processor');

    $services->set(RegenerateProcessor::class)
        ->args([
            service(AnswerLauncher::class),
            service(ContextBuilder::class),
            service(ConversationLock::class),
            service(ShownThread::class),
            service(ConversationRepository::class),
            service('doctrine.orm.entity_manager'),
            service('clock'),
        ])
        ->tag('api_platform.state_processor');

    $services->set(SelectMessageProcessor::class)
        ->args([
            service(AnswerLauncher::class),
            service(ConversationLock::class),
            service(ShownThread::class),
            service(ConversationRepository::class),
            service('doctrine.orm.entity_manager'),
            service('translator'),
        ])
        ->tag('api_platform.state_processor');

    $services->set(StopMessageProcessor::class)
        ->args([service('doctrine.orm.entity_manager'), service('clock'), service('translator'), service(ConversationRepository::class), service(AnswerEvents::class)])
        ->tag('api_platform.state_processor');
};
