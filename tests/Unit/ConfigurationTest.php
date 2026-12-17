<?php

namespace Mibtech\FoundryBundle\Tests\Unit;

use Mibtech\FoundryBundle\MibtechFoundryBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class ConfigurationTest extends TestCase
{
    public function testTheChatIsOffByDefaultAndMapsNothing(): void
    {
        self::assertSame(
            ['enabled' => false, 'user_class' => null, 'access_expression' => "is_granted('chat:use')", 'tools' => ['reading_bound' => 1000]],
            self::process([])['chat'],
        );
        self::assertSame('%env(default::FOUNDRY_PSEUDONYM_KEY)%', self::process([])['pseudonym_key']);

        $doctrine = self::prepend([]);
        self::assertArrayNotHasKey('mappings', $doctrine['orm']);
        self::assertArrayNotHasKey('resolve_target_entities', $doctrine['orm']);
    }

    public function testAnEnabledChatNeedsTheUserClass(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('user_class');
        self::process(['chat' => ['enabled' => true]]);
    }

    public function testTheReadingBoundIsAtLeastOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('reading_bound');
        self::process(['chat' => ['tools' => ['reading_bound' => 0]]]);
    }

    public function testAnEnabledChatMapsItsEntitiesAndResolvesTheUser(): void
    {
        $doctrine = self::prepend(['chat' => ['user_class' => 'App\Entity\User']]);

        self::assertSame(['App\Entity\User'], array_values($doctrine['orm']['resolve_target_entities']));
        self::assertSame([UserInterface::class], array_keys($doctrine['orm']['resolve_target_entities']));
        self::assertSame('Mibtech\FoundryBundle\Chat\Entity', $doctrine['orm']['mappings']['MibtechFoundryChat']['prefix']);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function process(array $config): array
    {
        $extension = new MibtechFoundryBundle()->getContainerExtension();
        \assert(null !== $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        \assert(null !== $configuration);

        return new Processor()->processConfiguration($configuration, [$config]);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{orm: array<string, mixed>}
     */
    private static function prepend(array $config): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->prependExtensionConfig('mibtech_foundry', $config);
        $extension = new MibtechFoundryBundle()->getContainerExtension();
        \assert($extension instanceof PrependExtensionInterface);
        $extension->prepend($container);

        /* @var array{orm: array<string, mixed>} */
        return array_replace_recursive(...$container->getExtensionConfig('doctrine'));
    }
}
