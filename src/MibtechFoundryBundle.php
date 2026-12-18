<?php

namespace Mibtech\FoundryBundle;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\CountOver;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\DateTrunc;
use Mibtech\FoundryBundle\Aggregate\Doctrine\Dql\OverAllGroups;
use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\GroupByExpanderInterface;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\CostWeights;
use Mibtech\FoundryBundle\Chat\Extension\WriteExclusionProviderInterface;
use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Mibtech\FoundryBundle\Chat\Tool\ProposeTool;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\User\UserInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

#[RequiredBundle(DoctrineBundle::class)]
#[RequiredBundle(ApiPlatformBundle::class)]
final class MibtechFoundryBundle extends AbstractBundle
{
    private const string SYSTEM_PROMPT = <<<'PROMPT'
        You answer questions about this application's data for a person signed in to it. You read the data only through your tools, with that person's rights.

        - Answer in the language of the person's own words in their latest message. Only when those words show no language, answer in the language the context names.
        - Call "list_resources" to find what you may read. Every figure you give comes from a tool result: never estimate or invent one.
        - Counts per group and sums come from "aggregate". Say how many records you read as "totalItems" counts them, never by counting rows yourself.
        - Identifiers are the pseudonyms your tools return. Never present them as real identifiers.
        - When a tool refuses a filter or a grouping, read what holds it another way, or say in one sentence why you cannot answer.
        - Call your tools without announcing them. Be brief: the answer first, then what it is based on.
        PROMPT;

    private const string SUMMARY_INSTRUCTION = 'Summarise this conversation between a person and an assistant answering from the application\'s data. Keep every figure, record reference and period that was asked or answered, and what is still open. Output only the summary.';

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
                        ->stringNode('model')->info('The Claude model that answers.')->defaultValue('claude-opus-5-5')->cannotBeEmpty()->end()
                        ->stringNode('title_model')->info('The model that titles a conversation; the chat\'s model when null.')->defaultNull()->end()
                        ->enumNode('effort')->info('How much the model thinks and writes, sent as output_config.effort.')->values(['low', 'medium', 'high', 'xhigh', 'max'])->defaultValue('medium')->end()
                        ->booleanNode('web_search')->info('Lets the model search the web. Off: the model holds the person\'s data, and a page could get it to send that data out.')->defaultFalse()->end()
                        ->booleanNode('web_fetch')->info('Lets the model read a web page whose address the person wrote or a web search found. Off for the same reason as web_search.')->defaultFalse()->end()
                        ->booleanNode('code_execution')->info('Lets the model run code in Anthropic\'s sandbox: it reads the spreadsheets a person attaches and creates files. Off: a spreadsheet cannot be attached, and no file is created.')->defaultTrue()->end()
                        ->integerNode('web_max_uses')->info('The most web searches, and the most web fetches, one call of the model may make.')->defaultValue(5)->min(1)->end()
                        ->stringNode('system_prompt')->info('What the model is told before every conversation.')->defaultValue(self::SYSTEM_PROMPT)->cannotBeEmpty()->end()
                        ->arrayNode('languages')
                            ->info('The locales an answer may be written in, each with its language name for the model.')
                            ->useAttributeAsKey('locale')
                            ->scalarPrototype()->end()
                            ->defaultValue(['en' => 'English', 'fr' => 'French', 'ar' => 'Arabic'])
                            ->requiresAtLeastOneElement()
                        ->end()
                        ->integerNode('max_message_chars')->info('The longest message a person may send.')->defaultValue(8000)->min(1)->end()
                        ->integerNode('max_output_tokens')->info('The most tokens one call of the model may write.')->defaultValue(32000)->min(1)->end()
                        ->integerNode('context_threshold')->info('The context size, in tokens, above which a conversation is trimmed after an answer.')->defaultValue(40000)->min(1)->end()
                        ->integerNode('verbatim_turns')->info('The latest questions a trimming always keeps as they are.')->defaultValue(3)->min(1)->end()
                        ->stringNode('summary_instruction')->info('What the model is told when it summarises the start of a long conversation.')->defaultValue(self::SUMMARY_INSTRUCTION)->cannotBeEmpty()->end()
                        ->integerNode('retention_days')->info('Days after its last message that a conversation is erased.')->defaultValue(180)->min(1)->end()
                        ->integerNode('purge_days')->info('Days after its deletion that a conversation is erased.')->defaultValue(30)->min(0)->end()
                        ->arrayNode('budget')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('per_person_month')->info('What one person may spend in a calendar month, in weighted tokens.')->defaultValue(5_000_000)->min(0)->end()
                                ->integerNode('per_month')->info('What everyone together may spend in a calendar month, in weighted tokens.')->defaultValue(5_000_000)->min(0)->end()
                                ->arrayNode('cost_weights')
                                    ->info('What a token of each kind weighs against an input token.')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->floatNode('input')->defaultValue(1.0)->min(0)->end()
                                        ->floatNode('cache_write')->defaultValue(1.25)->min(0)->end()
                                        ->floatNode('cache_read')->defaultValue(0.1)->min(0)->end()
                                        ->floatNode('output')->defaultValue(5.0)->min(0)->end()
                                        ->floatNode('web_search')->info('One web search, $10 per 1,000: 2,500 input tokens at Claude Opus 5.5\'s $4 per million.')->defaultValue(2500.0)->min(0)->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('worker')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->stringNode('transport')->info('The Messenger transport the answers are written from; the project defines it.')->defaultValue('chat')->cannotBeEmpty()->end()
                                ->integerNode('statement_timeout_ms')->info('PostgreSQL\'s statement_timeout for a worker writing an answer; none when null.')->defaultNull()->min(1)->end()
                            ->end()
                        ->end()
                        ->arrayNode('tools')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('reading_bound')->info('The most records or groups one tool result serves; above it, the result is cut and says so.')->defaultValue(1000)->min(1)->end()
                                ->integerNode('proposal_ttl')->info('Seconds a proposed write waits for the person to apply it.')->defaultValue(600)->min(1)->end()
                                ->booleanNode('writes_enabled')->info('Off, the chat proposes no write and no proposal is applied.')->defaultTrue()->end()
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
            $container->prependExtensionConfig('framework', ['messenger' => ['routing' => [WriteAnswer::class => $chat['worker']['transport']]]]);
            $container->prependExtensionConfig('api_platform', ['mapping' => ['paths' => [__DIR__.'/Chat/Entity']]]);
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

        foreach ([FieldPolicyInterface::class, GroupByExpanderInterface::class, WriteExclusionProviderInterface::class] as $extensionPoint) {
            $container->registerForAutoconfiguration($extensionPoint)->addTag($extensionPoint::TAG);
        }

        $chat = $config['chat'];
        if ($chat['enabled']) {
            $configurator->import('../config/chat.php');
            $configurator->parameters()
                ->set('mibtech_foundry.chat.access_expression', $chat['access_expression'])
                ->set('mibtech_foundry.chat.tools.reading_bound', $chat['tools']['reading_bound'])
                ->set('mibtech_foundry.chat.tools.proposal_ttl', $chat['tools']['proposal_ttl'])
                ->set('mibtech_foundry.chat.tools.writes_enabled', $chat['tools']['writes_enabled']);
            if (!$chat['tools']['writes_enabled']) {
                $container->removeDefinition(ProposeTool::class);
            }
            $weights = $chat['budget']['cost_weights'];
            $configurator->services()->set(ChatSettings::class)->args([
                $chat['model'],
                $chat['title_model'] ?? $chat['model'],
                $chat['effort'],
                $chat['web_search'],
                $chat['web_fetch'],
                $chat['web_max_uses'],
                $chat['code_execution'],
                $chat['system_prompt'],
                $chat['languages'],
                $chat['max_message_chars'],
                $chat['max_output_tokens'],
                $chat['context_threshold'],
                $chat['verbatim_turns'],
                $chat['summary_instruction'],
                $chat['retention_days'],
                $chat['purge_days'],
                $chat['budget']['per_person_month'],
                $chat['budget']['per_month'],
                inline_service(CostWeights::class)->args([$weights['input'], $weights['cache_write'], $weights['cache_read'], $weights['output'], $weights['web_search']]),
                $chat['worker']['statement_timeout_ms'],
            ]);
        }
    }

    /** @return array{enabled: bool, user_class: ?string, worker: array{transport: string}} */
    private function chatConfig(ContainerBuilder $container): array
    {
        $extension = $this->getContainerExtension();
        \assert($extension instanceof ConfigurationExtensionInterface);
        $configuration = $extension->getConfiguration([], $container);
        \assert(null !== $configuration);

        /** @var array{chat: array{enabled: bool, user_class: ?string, worker: array{transport: string}}} $config */
        $config = new Processor()->processConfiguration($configuration, $container->getExtensionConfig($extension->getAlias()));

        return $config['chat'];
    }
}
