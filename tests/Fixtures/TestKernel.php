<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Mibtech\FoundryBundle\MibtechFoundryBundle;
use Mibtech\FoundryBundle\Tests\Fixtures\Chat\ScriptedAnthropic;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;
use Mibtech\FoundryBundle\Tests\Fixtures\Security\HeaderAuthenticator;
use Mibtech\FoundryBundle\Tests\Fixtures\Worker\ChatTurn;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /** The environment whose chat may not write. */
    public const string WRITES_OFF = 'test_writes_off';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new ApiPlatformBundle();
        yield new MibtechFoundryBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'serializer' => ['enabled' => true],
            'property_info' => ['enabled' => true],
            'translator' => ['fallbacks' => ['en']],
            'default_locale' => 'en',
            'enabled_locales' => ['en', 'fr', 'ar'],
            'set_locale_from_accept_language' => true,
            'messenger' => [
                'transports' => ['chat' => 'doctrine://default?queue_name=chat'],
                'routing' => [ChatTurn::class => 'chat'],
            ],
        ]);
        $container->extension('security', [
            'password_hashers' => ['Symfony\Component\Security\Core\User\InMemoryUser' => 'plaintext'],
            'role_hierarchy' => ['ROLE_ADMIN' => ['ROLE_USER', 'ROLE_TICKETS']],
            'providers' => [
                'users' => ['memory' => ['users' => [
                    'user' => ['password' => 'user', 'roles' => ['ROLE_USER']],
                    'admin' => ['password' => 'admin', 'roles' => ['ROLE_ADMIN']],
                ]]],
                'chat_users' => ['entity' => ['class' => User::class, 'property' => 'email']],
            ],
            'firewalls' => [
                'chat' => ['pattern' => '^/conversation', 'stateless' => true, 'provider' => 'chat_users', 'custom_authenticators' => [HeaderAuthenticator::class]],
                'main' => ['stateless' => true, 'provider' => 'users', 'http_basic' => true],
            ],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(resolve:DATABASE_URL)%'],
            'orm' => [
                'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                'mappings' => ['Fixtures' => [
                    'type' => 'attribute',
                    'dir' => '%kernel.project_dir%/Entity',
                    'prefix' => 'Mibtech\FoundryBundle\Tests\Fixtures\Entity',
                ]],
            ],
        ]);
        $container->extension('mibtech_foundry', ['chat' => [
            'user_class' => User::class,
            'access_expression' => "is_granted('ROLE_USER')",
            'model' => ScriptedAnthropic::CHAT_MODEL,
            'title_model' => ScriptedAnthropic::TITLE_MODEL,
            'web_search' => true,
            'web_fetch' => true,
            'budget' => ['per_person_month' => 100_000],
            'context_threshold' => 3000,
            'verbatim_turns' => 1,
            'worker' => ['transport' => 'chat', 'statement_timeout_ms' => 25_000],
            'tools' => ['reading_bound' => 3, 'writes_enabled' => self::WRITES_OFF !== $this->environment],
        ]]);
        $container->extension('api_platform', [
            'title' => 'Aggregate bundle test',
            'mapping' => ['paths' => ['%kernel.project_dir%/Entity']],
            'formats' => ['jsonld' => ['application/ld+json']],
            'docs_formats' => ['jsonopenapi' => ['application/vnd.openapi+json']],
            'enable_swagger_ui' => false,
            'enable_re_doc' => false,
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set('logger', NullLogger::class);
        $services->set(ScriptedAnthropic::class);
        $services->set(HeaderAuthenticator::class);
        $services->load('Mibtech\FoundryBundle\Tests\Fixtures\Extension\\', __DIR__.'/Extension');
        $services->load('Mibtech\FoundryBundle\Tests\Fixtures\State\\', __DIR__.'/State');
        $services->load('Mibtech\FoundryBundle\Tests\Fixtures\Worker\\', __DIR__.'/Worker')->exclude(__DIR__.'/Worker/ChatTurn.php');
        $services->set('test.orders_status_filter', SearchFilter::class)->arg('$properties', ['orders.status' => 'exact'])->tag('api_platform.filter');
    }

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('mibtech_foundry.chat.anthropic_client')
            ->setArgument('$apiKey', 'test-key')
            ->setArgument('$requestOptions', ['maxRetries' => 0, 'transporter' => new Reference(ScriptedAnthropic::class)]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'api_platform');
    }
}
