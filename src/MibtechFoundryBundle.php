<?php

namespace Mibtech\FoundryBundle;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\CountOver;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\DateTrunc;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\OverAllGroups;
use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\GroupByExpanderInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\User\UserInterface;

#[RequiredBundle(DoctrineBundle::class)]
#[RequiredBundle(ApiPlatformBundle::class)]
final class MibtechFoundryBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->stringNode('pseudonym_key')
                    ->info('The secret behind every pseudonym. Changing it changes them all.')
                    ->defaultValue('%env(default::FOUNDRY_PSEUDONYM_KEY)%')
                ->end()
                ->arrayNode('chat')
                    ->canBeEnabled()
                    ->children()
                        ->stringNode('user_class')->info('The entity of the people who chat.')->defaultNull()->end()
                        ->stringNode('access_expression')->info('Who may use the chat.')->defaultValue("is_granted('chat:use')")->cannotBeEmpty()->end()
                        ->arrayNode('tools')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('reading_bound')->info('The most records or groups one tool result serves; above it, the result is cut and says so.')->defaultValue(1000)->min(1)->end()
                            ->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $chat): bool => $chat['enabled'] && null === $chat['user_class'])
                        ->thenInvalid('mibtech_foundry.chat.user_class is required when the chat is enabled.')
                    ->end()
                ->end()
            ->end();
    }

    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $orm = [
            'dql' => [
                'string_functions' => [
                    'DATE_TRUNC' => DateTrunc::class,
                    'COUNT_OVER' => CountOver::class,
                    'SUM_OVER' => OverAllGroups::class,
                    'MIN_OVER' => OverAllGroups::class,
                    'MAX_OVER' => OverAllGroups::class,
                ],
            ],
        ];

        $chat = $this->chatConfig($container);
        if ($chat['enabled']) {
            $orm['mappings']['MibtechFoundryChat'] = [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__.'/Chat/Entity',
                'prefix' => 'Mibtech\FoundryBundle\Chat\Entity',
            ];
            $orm['resolve_target_entities'][UserInterface::class] = $chat['user_class'];
        }

        $container->prependExtensionConfig('doctrine', ['orm' => $orm]);
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('../config/services.php');
        $configurator->parameters()->set('mibtech_foundry.pseudonym_key', $config['pseudonym_key']);

        foreach ([FieldPolicyInterface::class, GroupByExpanderInterface::class] as $extensionPoint) {
            $container->registerForAutoconfiguration($extensionPoint)->addTag($extensionPoint::TAG);
        }

        if ($config['chat']['enabled']) {
            $configurator->import('../config/chat.php');
            $configurator->parameters()
                ->set('mibtech_foundry.chat.access_expression', $config['chat']['access_expression'])
                ->set('mibtech_foundry.chat.tools.reading_bound', $config['chat']['tools']['reading_bound']);
        }
    }

    /** @return array{enabled: bool, user_class: ?string} */
    private function chatConfig(ContainerBuilder $container): array
    {
        $extension = $this->getContainerExtension();
        \assert($extension instanceof ConfigurationExtensionInterface);
        $configuration = $extension->getConfiguration([], $container);
        \assert(null !== $configuration);

        /** @var array{chat: array{enabled: bool, user_class: ?string}} $config */
        $config = new Processor()->processConfiguration($configuration, $container->getExtensionConfig($extension->getAlias()));

        return $config['chat'];
    }
}
