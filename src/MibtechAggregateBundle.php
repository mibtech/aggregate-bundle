<?php

namespace Mibtech\AggregateBundle;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Mibtech\AggregateBundle\Doctrine\Dql\CountOver;
use Mibtech\AggregateBundle\Doctrine\Dql\DateTrunc;
use Mibtech\AggregateBundle\Doctrine\Dql\OverAllGroups;
use Mibtech\AggregateBundle\Extension\FieldPolicyInterface;
use Mibtech\AggregateBundle\Extension\GroupByExpanderInterface;
use Mibtech\AggregateBundle\Extension\RelatedRecordScoperInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

#[RequiredBundle(DoctrineBundle::class)]
#[RequiredBundle(ApiPlatformBundle::class)]
final class MibtechAggregateBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'dql' => [
                    'string_functions' => [
                        'DATE_TRUNC' => DateTrunc::class,
                        'COUNT_OVER' => CountOver::class,
                        'SUM_OVER' => OverAllGroups::class,
                        'MIN_OVER' => OverAllGroups::class,
                        'MAX_OVER' => OverAllGroups::class,
                    ],
                ],
            ],
        ]);
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('../config/services.php');

        foreach ([FieldPolicyInterface::class, GroupByExpanderInterface::class, RelatedRecordScoperInterface::class] as $extensionPoint) {
            $container->registerForAutoconfiguration($extensionPoint)->addTag($extensionPoint::TAG);
        }
    }
}
