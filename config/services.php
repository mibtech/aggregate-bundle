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
use Mibtech\FoundryBundle\Chat\ChatIdentity;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Filter\IriTreeParameterProvider;
use Mibtech\FoundryBundle\Filter\PseudonymExactFilter;
use Mibtech\FoundryBundle\Filter\QueryParameterDecorator;
use Mibtech\FoundryBundle\Filter\SearchParameterProvider;
use Mibtech\FoundryBundle\Filter\SelfIriFilter;
use Mibtech\FoundryBundle\Security\FieldReadAccess;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldPolicy;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\SensitivityApplier;
use Mibtech\FoundryBundle\Sensitivity\Serializer\CallerContextBuilder;
use Mibtech\FoundryBundle\Sensitivity\Serializer\SensitivityNormalizer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(FieldReadAccess::class)
        ->args([service('doctrine'), service('api_platform.metadata.property.metadata_factory'), service('api_platform.metadata.property.name_collection_factory'), service('api_platform.security.resource_access_checker')->nullOnInvalid()]);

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
            service(FieldReadAccess::class),
        ])
        ->tag('api_platform.state_provider');

    // Runs before API Platform's parameter factory (1000), which needs `property` set to join a dotted path.
    $services->set(QueryParameterDecorator::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory', priority: 1001)
        ->args([service('.inner'), service('doctrine'), service(FieldReadAccess::class)]);

    $services->set(IriTreeParameterProvider::class)
        ->args([service('api_platform.state_provider.parameter.iri_converter'), service('validator')])
        ->tag('api_platform.parameter_provider', ['key' => IriTreeParameterProvider::class]);

    $services->set(SearchParameterProvider::class)
        ->args([service(FieldReadAccess::class)])
        ->tag('api_platform.parameter_provider', ['key' => SearchParameterProvider::class]);

    $services->set(SelfIriFilter::class)
        ->args([service('api_platform.iri_converter')])
        ->tag('api_platform.filter');

    $services->set(AggregateRowNormalizer::class)->tag('serializer.normalizer');
    $services->set(AggregatePageNormalizer::class)->tag('serializer.normalizer');

    // A project replaces it to identify the chat another way.
    $services->set(ChatIdentityInterface::class, ChatIdentity::class)
        ->args([service('security.token_storage')]);

    $services->set(DirectCaller::class)
        ->args([service('security.token_storage'), service(ChatIdentityInterface::class)]);

    $services->set(CallerContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args([service('.inner'), service(DirectCaller::class)]);

    $services->set(PseudonymService::class)
        ->args([param('mibtech_foundry.pseudonym_key')]);

    $services->set(SensitiveFieldResolver::class);

    $services->set(SensitiveFieldPolicy::class)
        ->args([service(SensitiveFieldResolver::class)])
        ->tag(FieldPolicyInterface::TAG);

    $services->set(SensitivityApplier::class)
        ->args([service(PseudonymService::class)]);

    // Above API Platform's normalizers, so it wraps the array they build.
    $services->set(SensitivityNormalizer::class)
        ->args([service(SensitivityApplier::class), service(SensitiveFieldResolver::class), service('api_platform.name_converter')->nullOnInvalid()])
        ->tag('serializer.normalizer', ['priority' => 128]);

    $services->set(PseudonymExactFilter::class)
        ->args([service('doctrine.orm.entity_manager'), service(PseudonymService::class), service(DirectCaller::class)])
        ->tag('api_platform.filter');
};
