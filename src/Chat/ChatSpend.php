<?php

namespace Mibtech\FoundryBundle\Chat;

use Anthropic\Beta\Messages\BetaMessage;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

final class ChatSpend implements ResetInterface
{
    /** @var list<TokenSpend> */
    private array $calls = [];

    private int $spentThisMonth = 0;

    private int $personSpentThisMonth = 0;

    public function __construct(
        private readonly ConversationMessageRepository $messages,
        private readonly ChatSettings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    public function start(UserInterface $person): void
    {
        $this->calls = [];
        $monthStart = $this->clock->now()->modify('first day of this month midnight');
        $this->spentThisMonth = $this->messages->costSince($monthStart, $this->settings->costWeights);
        $this->personSpentThisMonth = $this->messages->costSince($monthStart, $this->settings->costWeights, $person);
    }

    /**
     * @throws ChatBudgetExhausted
     */
    public function assertAvailable(): void
    {
        $exhausted = $this->exhausted();
        if (null !== $exhausted) {
            throw $exhausted;
        }
    }

    public function exhausted(): ?ChatBudgetExhausted
    {
        $spent = $this->settings->costWeights->costOf($this->total());

        return match (true) {
            $this->personRemaining() <= 0 => new ChatBudgetExhausted(ChatBudgetExhausted::PERSON, \sprintf('The person\'s monthly chat budget is spent: %d this answer, %d this month.', $spent, $this->personSpentThisMonth)),
            $this->monthRemaining() <= 0 => new ChatBudgetExhausted(ChatBudgetExhausted::MONTH, \sprintf('The monthly chat budget is spent: %d this answer, %d this month.', $spent, $this->spentThisMonth)),
            default => null,
        };
    }

    public function remaining(): int
    {
        return max(0, min($this->personRemaining(), $this->monthRemaining()));
    }

    public function meter(BetaMessage $call): void
    {
        $this->calls[] = TokenSpend::of($call);
    }

    public function total(): TokenSpend
    {
        $total = new TokenSpend();
        foreach ($this->calls as $spend) {
            $total = $total->addCost($spend)->withContext($spend->context);
        }

        return $total;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->spentThisMonth = 0;
        $this->personSpentThisMonth = 0;
    }

    private function personRemaining(): int
    {
        return $this->settings->budgetPerPersonMonth - $this->personSpentThisMonth - $this->settings->costWeights->costOf($this->total());
    }

    private function monthRemaining(): int
    {
        return $this->settings->budgetPerMonth - $this->spentThisMonth - $this->settings->costWeights->costOf($this->total());
    }
}
