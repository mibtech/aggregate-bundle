<?php

namespace Mibtech\FoundryBundle\Chat\Extension;

/**
 * Writes the chat never proposes, whoever asks, each with its reason. A service implementing it is
 * tagged by autoconfiguration; several add up.
 */
interface WriteExclusionProviderInterface
{
    public const string TAG = 'mibtech_foundry.chat.write_exclusion_provider';

    /**
     * @return array<string, string> the write, named `<resource>.<operation>` as list_resources names
     *                               it, and why it is not offered, a sentence the model reads
     */
    public function exclusions(): array;
}
