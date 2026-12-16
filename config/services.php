<?php

use Mibtech\FoundryBundle\Aggregate\AggregateDeclarations;
use Mibtech\FoundryBundle\Aggregate\AggregateQueryParser;
use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\GroupByExpanderInterface;
use Mibtech\FoundryBundle\Aggregate\Metadata\AggregateOperationDecorator;
use Mibtech\FoundryBundle\Aggregate\Serializer\AggregatePageNormalizer;
use Mibtech\FoundryBundle\Aggregate\Serializer\AggregateRowNormalizer;
use Mibtech\FoundryBundle\Aggregate\ServedFields;
use Mibtech\FoundryBundle\Aggregate\State\AggregateProvider;
use Mibtech\FoundryBundle\Filter\IriTreeParameterProvider;
use Mibtech\FoundryBundle\Filter\QueryParameterDecorator;
use Mibtech\FoundryBundle\Filter\SelfIriFilter;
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

    // Runs before API Platform's parameter factory (1000), which needs `property` set to join a dotted path.
    $services->set(QueryParameterDecorator::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory', priority: 1001)
        ->args([service('.inner'), service('doctrine')]);

    $services->set(IriTreeParameterProvider::class)
        ->args([service('api_platform.state_provider.parameter.iri_converter'), service('validator')])
        ->tag('api_platform.parameter_provider', ['key' => IriTreeParameterProvider::class]);

    $services->set(SelfIriFilter::class)
        ->args([service('api_platform.iri_converter')])
        ->tag('api_platform.filter');

    $services->set(AggregateRowNormalizer::class)->tag('serializer.normalizer');
    $services->set(AggregatePageNormalizer::class)->tag('serializer.normalizer');
};
