<?php

use Mibtech\AggregateBundle\Aggregate\AggregateDeclarations;
use Mibtech\AggregateBundle\Aggregate\AggregateQueryParser;
use Mibtech\AggregateBundle\Aggregate\ServedFields;
use Mibtech\AggregateBundle\Extension\FieldPolicyInterface;
use Mibtech\AggregateBundle\Extension\GroupByExpanderInterface;
use Mibtech\AggregateBundle\Metadata\AggregateOperationDecorator;
use Mibtech\AggregateBundle\Serializer\AggregatePageNormalizer;
use Mibtech\AggregateBundle\Serializer\AggregateRowNormalizer;
use Mibtech\AggregateBundle\State\AggregateProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ServedFields::class)
        ->args([service('serializer.mapping.class_metadata_factory')]);

    $services->set(AggregateDeclarations::class)
        ->args([
            service('doctrine'),
            service(ServedFields::class),
            tagged_iterator(FieldPolicyInterface::TAG),
            tagged_iterator(GroupByExpanderInterface::TAG),
            service('api_platform.filter_locator'),
        ]);

    // Priority 100 puts it outside the factories that build parameters, links and filters.
    $services->set(AggregateOperationDecorator::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory', priority: 100)
        ->args([service('.inner'), service(AggregateDeclarations::class)]);

    $services->set(AggregateQueryParser::class)
        ->args([service('translator')]);

    $services->set(AggregateProvider::class)
        ->args([
            service('doctrine'),
            tagged_iterator('api_platform.doctrine.orm.query_extension.collection'),
            service(AggregateQueryParser::class),
            service('api_platform.pagination'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
            service('api_platform.iri_converter'),
            service('api_platform.metadata.property.metadata_factory'),
            service('api_platform.security.resource_access_checker')->nullOnInvalid(),
        ])
        ->tag('api_platform.state_provider');

    $services->set(AggregateRowNormalizer::class)->tag('serializer.normalizer');
    $services->set(AggregatePageNormalizer::class)->tag('serializer.normalizer');
};
