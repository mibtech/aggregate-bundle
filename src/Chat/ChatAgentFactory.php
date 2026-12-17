<?php

namespace Mibtech\FoundryBundle\Chat;

use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\InputProcessor\SystemPromptInputProcessor;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\EventDispatcher\EventDispatcher;

final readonly class ChatAgentFactory
{
    public function __construct(
        private MeteredPlatform $platform,
        private ChatSettings $settings,
    ) {
    }

    /**
     * @param MessageStoreInterface $progress keeps the tool rounds of a call, so an answer cut at the output limit goes on from them
     */
    public function chat(ChatToolbox $toolbox, MessageStoreInterface $progress): Agent
    {
        $pauseForTheClient = new EventDispatcher();
        $pauseForTheClient->addListener(ToolCallsExecuted::class, static function (ToolCallsExecuted $step) use ($toolbox): void {
            if ([] !== $toolbox->clientCalls()) {
                $step->setResult(new TextResult(''));
            }
        });

        return new Agent(
            $this->platform,
            $this->settings->model,
            [new SystemPromptInputProcessor($this->settings->systemPrompt)],
            name: 'chat',
            toolbox: $toolbox,
            maxToolCalls: null,
            eventDispatcher: $pauseForTheClient,
            messageStore: $progress,
        );
    }

    public function auxiliary(): Agent
    {
        return new Agent($this->platform, $this->settings->model, name: 'chat_auxiliary');
    }

    public function titler(): Agent
    {
        return new Agent($this->platform, $this->settings->titleModel, name: 'chat_title');
    }
}
