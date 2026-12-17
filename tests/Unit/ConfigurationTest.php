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
        $chat = self::process([])['chat'];
        self::assertFalse($chat['enabled']);
        self::assertSame("is_granted('chat:use')", $chat['access_expression']);
        self::assertArrayNotHasKey('platform', $chat);
        self::assertSame(['claude-opus-5-5', null, 'medium', false, false], [$chat['model'], $chat['title_model'], $chat['effort'], $chat['web_search'], $chat['web_fetch']]);
        self::assertSame(['en' => 'English', 'fr' => 'French', 'ar' => 'Arabic'], $chat['languages']);
        self::assertSame([8000, 32000, 40000, 3, 180, 30], [$chat['max_message_chars'], $chat['max_output_tokens'], $chat['context_threshold'], $chat['verbatim_turns'], $chat['retention_days'], $chat['purge_days']]);
        self::assertSame(['per_person_month' => 5_000_000, 'per_month' => 5_000_000, 'cost_weights' => ['input' => 1.0, 'cache_write' => 1.25, 'cache_read' => 0.1, 'output' => 5.0, 'web_search' => 2500.0]], $chat['budget']);
        self::assertSame(['transport' => 'chat', 'statement_timeout_ms' => null], $chat['worker']);
        self::assertSame(['reading_bound' => 1000, 'proposal_ttl' => 600, 'writes_enabled' => true], $chat['tools']);
        self::assertSame('%env(default::FOUNDRY_PSEUDONYM_KEY)%', self::process([])['pseudonym_key']);

        $doctrine = self::prepend([]);
        self::assertArrayNotHasKey('mappings', $doctrine['orm']);
        self::assertArrayNotHasKey('resolve_target_entities', $doctrine['orm']);
    }

    public function testAnEnabledChatNeedsTheUserClass(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('user_class');
        self::process(['chat' => ['enabled' => true, 'model' => 'a-model']]);
    }

    public function testTheEffortIsOneOfTheApisLevels(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('effort');
        self::process(['chat' => ['effort' => 'extreme']]);
    }

    public function testTheReadingBoundIsAtLeastOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('reading_bound');
        self::process(['chat' => ['tools' => ['reading_bound' => 0]]]);
    }

    public function testAProposalLivesAtLeastOneSecond(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('proposal_ttl');
        self::process(['chat' => ['tools' => ['proposal_ttl' => 0]]]);
    }

    public function testAnEnabledChatServesItsResourcesAndSendsItsAnswersToTheWorkerTransport(): void
    {
        $container = self::prepended(['chat' => ['user_class' => 'App\Entity\User', 'model' => 'a-model', 'worker' => ['transport' => 'answers']]]);

        self::assertSame(['Mibtech\FoundryBundle\Chat\Message\WriteAnswer' => 'answers'], $container->getExtensionConfig('framework')[0]['messenger']['routing']);
        self::assertStringEndsWith('/src/Chat/Entity', $container->getExtensionConfig('api_platform')[0]['mapping']['paths'][0]);
    }

    public function testAnEnabledChatMapsItsEntitiesAndResolvesTheUser(): void
    {
        $doctrine = self::prepend(['chat' => ['user_class' => 'App\Entity\User', 'model' => 'a-model']]);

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
        /* @var array{orm: array<string, mixed>} */
        return array_replace_recursive(...self::prepended($config)->getExtensionConfig('doctrine'));
    }

    /** @param array<string, mixed> $config */
    private static function prepended(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->prependExtensionConfig('mibtech_foundry', $config);
        $extension = new MibtechFoundryBundle()->getContainerExtension();
        \assert($extension instanceof PrependExtensionInterface);
        $extension->prepend($container);

        return $container;
    }
}
