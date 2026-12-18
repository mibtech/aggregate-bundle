<?php

namespace Mibtech\FoundryBundle\Chat;

final readonly class ChatSettings
{
    /**
     * @param non-empty-string                    $model
     * @param non-empty-string                    $titleModel
     * @param 'low'|'medium'|'high'|'xhigh'|'max' $effort
     * @param array<string, string>               $languages  the language name of each locale an answer may be written in
     */
    public function __construct(
        public string $model,
        public string $titleModel,
        public string $effort,
        public bool $webSearch,
        public bool $webFetch,
        public int $webMaxUses,
        public bool $codeExecution,
        public string $systemPrompt,
        public array $languages,
        public int $maxMessageChars,
        public int $maxOutputTokens,
        public int $contextThreshold,
        public int $verbatimTurns,
        public string $summaryInstruction,
        public int $retentionDays,
        public int $purgeDays,
        public int $budgetPerPersonMonth,
        public int $budgetPerMonth,
        public CostWeights $costWeights,
        public ?int $statementTimeoutMs,
    ) {
    }

    public function languageOf(?string $locale): string
    {
        return $this->languages[$locale ?? ''] ?? $locale ?? array_values($this->languages)[0];
    }
}
