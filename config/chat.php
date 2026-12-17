<?php

use Mibtech\FoundryBundle\Chat\Doctrine\WriteProposalSchemaListener;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\UserRightsWritePolicy;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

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
};
