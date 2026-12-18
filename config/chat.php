<?php

use Anthropic\Client;
use Mibtech\FoundryBundle\Chat\AnswerEvents;
use Mibtech\FoundryBundle\Chat\AnswerLauncher;
use Mibtech\FoundryBundle\Chat\AnswerTail;
use Mibtech\FoundryBundle\Chat\ChatAfterAnswer;
use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\ChatJobFailedListener;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\ChatSpend;
use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Chat\Claude;
use Mibtech\FoundryBundle\Chat\ContextBuilder;
use Mibtech\FoundryBundle\Chat\ContextTrimmer;
use Mibtech\FoundryBundle\Chat\ConversationLock;
use Mibtech\FoundryBundle\Chat\ConversationTitler;
use Mibtech\FoundryBundle\Chat\Doctrine\ConversationOwnerExtension;
use Mibtech\FoundryBundle\Chat\Doctrine\WriteProposalSchemaListener;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Extension\WriteExclusionProviderInterface;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Mibtech\FoundryBundle\Chat\LostAnswers;
use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Mibtech\FoundryBundle\Chat\MessageHandler\WriteAnswerHandler;
use Mibtech\FoundryBundle\Chat\Repository\ConversationFileRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\Scheduler\PurgeConversations;
use Mibtech\FoundryBundle\Chat\Scheduler\ReapLostAnswers;
use Mibtech\FoundryBundle\Chat\Security\ChatAccessVoter;
use Mibtech\FoundryBundle\Chat\Serializer\ConversationMessageNormalizer;
use Mibtech\FoundryBundle\Chat\ShownThread;
use Mibtech\FoundryBundle\Chat\State\ApplyProposalProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationDeleteProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationFileProvider;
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
use Mibtech\FoundryBundle\Chat\Tool\IriRouteMatcher;
use Mibtech\FoundryBundle\Chat\Tool\ListParameters;
use Mibtech\FoundryBundle\Chat\Tool\ListResourcesTool;
use Mibtech\FoundryBundle\Chat\Tool\ProposeTool;
use Mibtech\FoundryBundle\Chat\Tool\QueryCollectionTool;
use Mibtech\FoundryBundle\Chat\Tool\ResourceCatalog;
use Mibtech\FoundryBundle\Chat\Tool\SubRequestReader;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolError;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Mibtech\FoundryBundle\Chat\Tool\TreatedParameters;
use Mibtech\FoundryBundle\Chat\TurnRecord;
use Mibtech\FoundryBundle\Chat\UserRightsWritePolicy;
use Mibtech\FoundryBundle\Chat\Validator\ChatFileValidator;
use Mibtech\FoundryBundle\Chat\Validator\ChatLanguageValidator;
use Mibtech\FoundryBundle\Chat\Validator\ChatMessageLengthValidator;
use Mibtech\FoundryBundle\Chat\Validator\ClientToolsValidator;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Mibtech\FoundryBundle\Chat\Write\DryRun;
use Mibtech\FoundryBundle\Chat\Write\DryRunContextBuilder;
use Mibtech\FoundryBundle\Chat\Write\WriteCatalog;
use Mibtech\FoundryBundle\Chat\Write\WriteExclusions;
use Mibtech\FoundryBundle\Chat\Write\WriteProposalStore;
use Mibtech\FoundryBundle\Chat\Write\WriteRouteResolver;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\SensitivityApplier;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    foreach ([ConversationRepository::class, ConversationMessageRepository::class, ConversationMessageEventRepository::class, ConversationFileRepository::class] as $repository) {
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
        ->args([service('http_kernel'), service('request_stack'), service('translator'), service('doctrine.orm.entity_manager')]);

    $services->set(IriRouteMatcher::class)
        ->args([service('router')]);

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
            service('validator'),
        ]);

    $services->set(FilterDescriber::class)
        ->args([service(TreatedParameters::class)]);

    $services->set(WriteExclusions::class)
        ->args([tagged_iterator(WriteExclusionProviderInterface::TAG)]);

    $services->set(WriteCatalog::class)
        ->args([
            service('api_platform.metadata.resource.name_collection_factory'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
            service(FieldDescriber::class),
            service(WritePolicyInterface::class),
            service(WriteExclusions::class),
            service('security.token_storage'),
            service('api_platform.security.resource_access_checker')->nullOnInvalid(),
            param('mibtech_foundry.chat.tools.writes_enabled'),
        ]);

    $services->set(WriteRouteResolver::class)
        ->args([service(IriRouteMatcher::class)]);

    $services->set(WriteProposalStore::class)
        ->args([service('doctrine.orm.entity_manager'), service('clock'), param('mibtech_foundry.chat.tools.proposal_ttl')]);

    $services->set(ChatProposals::class)
        ->args([service(WriteProposalStore::class), service('clock'), service('translator')]);

    $services->set(DryRun::class)
        ->decorate('api_platform.state_processor.locator')
        ->args([service('.inner')]);

    $services->set(DryRunContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args([service('.inner')]);

    $services->set(ConversationMessageNormalizer::class)
        ->args([service(ChatProposals::class)])
        ->tag('serializer.normalizer', ['priority' => 64]);

    $services->set(ListResourcesTool::class)
        ->args([service(ResourceCatalog::class), service(FieldDescriber::class), service(FilterDescriber::class), service(TreatedParameters::class), service(WriteCatalog::class), service(ToolError::class)])
        ->tag(ToolInterface::TAG);

    $services->set(GetItemTool::class)
        ->args([service(ResourceCatalog::class), service(IriRouteMatcher::class), service(SubRequestReader::class), service(ToolError::class)])
        ->tag(ToolInterface::TAG);

    $services->set(ProposeTool::class)
        ->args([service(WriteCatalog::class), service(WriteRouteResolver::class), service(WriteProposalStore::class), service(SubRequestReader::class), service(ToolError::class)])
        ->tag(ToolInterface::TAG);

    $services->set(QueryCollectionTool::class)
        ->args([service(ResourceCatalog::class), service(ListParameters::class), service(FieldDescriber::class), service(SubRequestReader::class), service(ToolError::class), param('mibtech_foundry.chat.tools.reading_bound')])
        ->tag(ToolInterface::TAG);

    $services->set(AggregateTool::class)
        ->args([service(ResourceCatalog::class), service(ListParameters::class), service(SubRequestReader::class), service(ToolError::class), param('mibtech_foundry.chat.tools.reading_bound')])
        ->tag(ToolInterface::TAG);

    $services->set(Toolbox::class)
        ->args([tagged_iterator(ToolInterface::TAG), service('security.token_storage'), service(ChatIdentityInterface::class), service(ToolError::class), service('logger')]);

    // The chat retries a call itself, only while nothing of the answer has streamed.
    $services->set('mibtech_foundry.chat.anthropic_client', Client::class)
        ->args(['$apiKey' => env('ANTHROPIC_API_KEY'), '$requestOptions' => ['maxRetries' => 0]]);

    $services->set(ChatAccessVoter::class)
        ->args([service('security.authorization_checker'), service(DirectCaller::class), param('mibtech_foundry.chat.access_expression')])
        ->tag('security.voter');

    $services->set(ConversationOwnerExtension::class)
        ->args([service('security.token_storage')])
        ->tag('api_platform.doctrine.orm.query_extension.collection')
        ->tag('api_platform.doctrine.orm.query_extension.item');

    foreach ([ChatMessageLengthValidator::class, ChatLanguageValidator::class, ChatFileValidator::class] as $validator) {
        $services->set($validator)->args([service(ChatSettings::class)])->tag('validator.constraint_validator');
    }
    $services->set(ClientToolsValidator::class)->args([service(Toolbox::class)])->tag('validator.constraint_validator');

    $services->set(ChatSpend::class)
        ->args([service(ConversationMessageRepository::class), service(ChatSettings::class), service('clock')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(TurnRecord::class);

    $services->set(Claude::class)
        ->args([service('mibtech_foundry.chat.anthropic_client'), service(ChatSpend::class), service(ChatSettings::class)]);

    $services->set(ContextBuilder::class)
        ->args([service(TurnRecord::class), service(ChatSettings::class), service('clock'), service('api_platform.iri_converter'), service('property_accessor'), service(SensitiveFieldResolver::class), service(SensitivityApplier::class)]);

    $services->set(ChatFiles::class)
        ->args([service(Claude::class), service(ConversationFileRepository::class), service('api_platform.iri_converter'), service('clock'), service('logger')]);

    $services->set(ContextTrimmer::class)
        ->args([service(Claude::class), service(TurnRecord::class), service(ChatSettings::class), service('logger')]);

    $services->set(ConversationTitler::class)
        ->args([service(Claude::class), service(ChatSettings::class)]);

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
        ->args([service(ChatProposals::class), service('translator')]);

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
            service(Claude::class),
            service(Toolbox::class),
            service(StopSignal::class),
            service(ChatSpend::class),
            service(ContextBuilder::class),
            service(ChatFiles::class),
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
        ->args([service(ConversationRepository::class), service(ConversationMessageEventRepository::class), service(ConversationFileRepository::class), service(Claude::class), service(ChatSettings::class), service('clock'), service('logger')])
        ->tag('scheduler.task', ['trigger' => 'every', 'frequency' => '1 day', 'schedule' => 'chat']);

    $services->set(ReapLostAnswers::class)
        ->args([service(LostAnswers::class)])
        ->tag('scheduler.task', ['trigger' => 'every', 'frequency' => 60, 'schedule' => 'chat']);

    $services->set(ConversationStreamProvider::class)
        ->args([service('api_platform.doctrine.orm.state.item_provider'), service(AnswerTail::class)])
        ->tag('api_platform.state_provider');

    $services->set(ConversationFileProvider::class)
        ->args([service('api_platform.doctrine.orm.state.item_provider')])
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
            service(ChatFiles::class),
            service(ChatProposals::class),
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
            service(ChatProposals::class),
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

    $services->set(ApplyProposalProcessor::class)
        ->args([
            service(WriteProposalStore::class),
            service(WriteCatalog::class),
            service(WriteRouteResolver::class),
            service(SubRequestReader::class),
            service(ChatProposals::class),
            service(ChatIdentityInterface::class),
            service('security.token_storage'),
            service('translator'),
            service('clock'),
        ])
        ->tag('api_platform.state_processor');

    $services->set(StopMessageProcessor::class)
        ->args([service('doctrine.orm.entity_manager'), service('clock'), service('translator'), service(ConversationRepository::class), service(AnswerEvents::class)])
        ->tag('api_platform.state_processor');
};
