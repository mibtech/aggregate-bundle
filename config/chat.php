<?php

use Mibtech\FoundryBundle\Chat\Doctrine\WriteProposalSchemaListener;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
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
use Mibtech\FoundryBundle\Chat\UserRightsWritePolicy;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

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
        ->args([service('http_kernel'), service('request_stack')]);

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
};
