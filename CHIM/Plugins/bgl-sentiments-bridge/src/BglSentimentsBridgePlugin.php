<?php

/**
 * Injects live CHIM 4 17-dimension Sentiments (NPC-to-player and strongest NPC-to-NPC ties)
 * into Background Life thought and conversation prompts without patching CHIM 4 core.
 */
declare(strict_types=1);

namespace BglSentimentsBridge;

use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\SentimentManager\SentimentManager;
use Throwable;

final class BglSentimentsBridgePlugin implements PluginInterface
{
    private const SECTION_NAME = 'bgl_sentiments';
    private const MAX_TOTAL_LINES = 6;
    private const MAX_FEELINGS_PER_NPC = 3;
    private const MAX_LABELS_PER_NPC = 3;
    private const NPC_GUIDANCE_LINE = 'Let these feelings colour your thoughts, words, and actions; never name these labels or numbers.';

    /** @var array{playthroughId: string, characterId: int, gamets: int, npcName: string}|null */
    private ?array $pendingConversation = null;

    /**
     * Registers Background Life prompt hooks without touching the database.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();
        $registrar->filter(
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            fn (ContextSectionsPayload $payload): ContextSectionsPayload => $this->onContextSections($context, $payload),
            turnKinds: [TurnKind::BGL_THOUGHT, TurnKind::BGL_CONVERSATION],
        );
        $registrar->filter(
            Hooks::DIALOGUE_PROMPT_MESSAGES,
            fn (PromptMessagesPayload $payload): PromptMessagesPayload => $this->onPromptMessages($context, $payload),
            turnKinds: [TurnKind::BGL_CONVERSATION],
        );
    }

    /**
     * Extracts the conversation partner's display name from BglConversation::prompt() user messages.
     *
     * @param list<array{role: string, content: string}> $messages
     */
    public static function extractConversationPartnerName(array $messages, string $firstName): ?string
    {
        $firstKey = mb_strtolower(trim($firstName));
        foreach ($messages as $message) {
            if (($message['role'] ?? null) !== 'user' || !is_string($message['content'] ?? null)) {
                continue;
            }
            if (preg_match('/\A#\s+([^\r\n]+)/u', ltrim($message['content']), $matches) !== 1) {
                continue;
            }
            $candidate = trim($matches[1]);
            $key = mb_strtolower($candidate);
            if ($candidate === '' || $key === 'the scene' || $key === $firstKey) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Formats strongest non-neutral NPC-to-NPC sentiment rows into compact lines without database IDs.
     *
     * @param list<array<string, mixed>> $rows Rows from NpcSentimentDAO::latestTowardNpcs().
     * @return list<string>
     */
    public static function formatNpcSentimentLines(
        array $rows,
        string $npcName,
        int $minFeeling,
        int $maxTargets,
        ?string $priorityPartnerName = null,
    ): array {
        if ($maxTargets <= 0) {
            return [];
        }

        $priorityKey = $priorityPartnerName !== null ? mb_strtolower(trim($priorityPartnerName)) : '';
        $candidates = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $targetName = is_string($row['target_name'] ?? null) ? trim($row['target_name']) : '';
            $rawVector = $row['vector'] ?? null;
            if ($targetName === '' || !is_array($rawVector) || $rawVector === []) {
                continue;
            }

            $feelings = [];
            $maxValue = 0;
            $sumAboveMin = 0;
            foreach ($rawVector as $dimension => $rawValue) {
                if (!is_string($dimension) || (!is_int($rawValue) && !is_float($rawValue) && !is_numeric($rawValue))) {
                    continue;
                }
                $value = (int) $rawValue;
                if ($value > $maxValue) {
                    $maxValue = $value;
                }
                if ($value > 0 && $value >= $minFeeling) {
                    $sumAboveMin += $value;
                    $feelings[] = ['dimension' => strtolower(trim($dimension)), 'value' => $value];
                }
            }

            if ($maxValue < $minFeeling || $feelings === []) {
                continue;
            }

            usort(
                $feelings,
                static fn (array $a, array $b): int => $b['value'] <=> $a['value']
                    ?: strcmp($a['dimension'], $b['dimension'])
            );
            $topFeelings = array_slice($feelings, 0, self::MAX_FEELINGS_PER_NPC);
            $feelingParts = array_map(
                static fn (array $entry): string => sprintf('%s %d/100', $entry['dimension'], $entry['value']),
                $topFeelings
            );

            $labelNames = [];
            $rawLabels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
            foreach ($rawLabels as $label) {
                if (!is_array($label)) {
                    continue;
                }
                $displayName = is_string($label['displayName'] ?? null) ? trim($label['displayName']) : '';
                $type = is_string($label['type'] ?? null) ? trim($label['type']) : '';
                if ($displayName === '' && $type === '') {
                    continue;
                }
                $formatted = match (true) {
                    $displayName === '' => $type,
                    $type === '' || $displayName === $type => $displayName,
                    default => "{$displayName} ({$type})",
                };
                if (!in_array($formatted, $labelNames, true)) {
                    $labelNames[] = $formatted;
                }
                if (count($labelNames) >= self::MAX_LABELS_PER_NPC) {
                    break;
                }
            }

            $candidates[] = [
                'targetName' => $targetName,
                'targetKey' => mb_strtolower($targetName),
                'isPriority' => $priorityKey !== '' && mb_strtolower($targetName) === $priorityKey ? 1 : 0,
                'maxValue' => $maxValue,
                'sumAboveMin' => $sumAboveMin,
                'line' => $labelNames !== []
                    ? sprintf('%s toward %s (%s): %s.', $npcName, $targetName, implode(', ', $labelNames), implode(', ', $feelingParts))
                    : sprintf('%s toward %s: %s.', $npcName, $targetName, implode(', ', $feelingParts)),
            ];
        }

        if ($candidates === []) {
            return [];
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => $b['isPriority'] <=> $a['isPriority']
                ?: $b['maxValue'] <=> $a['maxValue']
                ?: $b['sumAboveMin'] <=> $a['sumAboveMin']
                ?: strcmp($a['targetKey'], $b['targetKey'])
        );

        return array_column(array_slice($candidates, 0, $maxTargets), 'line');
    }

    /**
     * Injects sentiment lines directly for BGL_THOUGHT or captures turn metadata for BGL_CONVERSATION.
     */
    private function onContextSections(PluginContext $context, ContextSectionsPayload $payload): ContextSectionsPayload
    {
        $this->pendingConversation = null;

        try {
            if (
                !(bool) $context->setting('enabled')
                || $payload->npcCharacterId === null
                || $payload->npcCharacterId <= 0
                || trim($payload->playthroughId) === ''
            ) {
                return $payload;
            }

            $npcName = trim((string) ($payload->npcName ?? ''));
            if ($npcName === '') {
                return $payload;
            }

            $turnKind = $payload->turnKind();
            if ($turnKind === TurnKind::BGL_THOUGHT) {
                if (!(bool) $context->setting('include_in_bgl_thought')) {
                    return $payload;
                }
                $lines = $this->buildLines(
                    $context,
                    $payload->playthroughId,
                    $payload->npcCharacterId,
                    $payload->gamets,
                    $npcName,
                    null,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::SECTION_NAME, $lines, 'character');
            }

            if ($turnKind === TurnKind::BGL_CONVERSATION) {
                if (!(bool) $context->setting('include_in_bgl_conversation')) {
                    return $payload;
                }
                $this->pendingConversation = [
                    'playthroughId' => $payload->playthroughId,
                    'characterId' => $payload->npcCharacterId,
                    'gamets' => $payload->gamets,
                    'npcName' => $npcName,
                ];
            }

            return $payload;
        } catch (Throwable) {
            return $payload;
        }
    }

    /**
     * Resolves the conversation partner from BGL_CONVERSATION messages and splices one system note before the final message.
     */
    private function onPromptMessages(PluginContext $context, PromptMessagesPayload $payload): PromptMessagesPayload
    {
        $pending = $this->pendingConversation;
        $this->pendingConversation = null;

        try {
            if (
                $pending === null
                || $payload->turnKind() !== TurnKind::BGL_CONVERSATION
                || !(bool) $context->setting('enabled')
                || !(bool) $context->setting('include_in_bgl_conversation')
                || $payload->messages === []
            ) {
                return $payload;
            }

            if ($payload->requestId !== '' && $payload->requestId !== "npc:{$pending['characterId']}") {
                return $payload;
            }

            $secondName = self::extractConversationPartnerName($payload->messages, $pending['npcName']);
            $lines = $this->buildLines(
                $context,
                $pending['playthroughId'],
                $pending['characterId'],
                $pending['gamets'],
                $pending['npcName'],
                $secondName,
            );
            if ($lines === []) {
                return $payload;
            }

            $sectionText = $this->renderSectionText($lines);
            if ($sectionText === '') {
                return $payload;
            }

            $messages = $payload->messages;
            array_splice($messages, count($messages) - 1, 0, [[
                'role' => 'system',
                'content' => "Notes from plugins for this task.\n" . $sectionText,
            ]]);

            return $payload->withMessages($messages);
        } catch (Throwable) {
            return $payload;
        }
    }

    /**
     * Builds up to MAX_TOTAL_LINES compact sentiment lines for an NPC, or [] when disabled or empty.
     *
     * @return list<string>
     */
    private function buildLines(
        PluginContext $context,
        string $playthroughId,
        int $characterId,
        int $gamets,
        string $npcName,
        ?string $priorityPartnerName,
    ): array {
        if (!class_exists(ConfigManager::class) || !class_exists(SentimentManager::class)) {
            return [];
        }

        try {
            $config = new ConfigManager();
            if (!SentimentManager::enabledFor($config, $characterId)) {
                return [];
            }

            $playerLine = null;
            $playerNames = SentimentManager::playerNamesFor($playthroughId);
            $playerName = is_string($playerNames['display'] ?? null) && trim($playerNames['display']) !== ''
                ? trim($playerNames['display'])
                : 'Player';
            $rawPlayer = SentimentManager::promptBlock($config, $playthroughId, $characterId, $gamets, $npcName, $playerName);
            if (is_string($rawPlayer)) {
                $normalized = trim(preg_replace('/\s+/u', ' ', $rawPlayer) ?? '');
                if ($normalized !== '') {
                    $playerLine = $normalized;
                }
            }

            $npcLines = [];
            if ((bool) $context->setting('include_npc_sentiments') && class_exists(NpcSentimentDAO::class)) {
                $maxNpcTargets = max(0, min(8, (int) $context->setting('max_npc_targets')));
                $minNpcFeeling = max(15, min(80, (int) $context->setting('min_npc_feeling')));
                $npcBudget = min($maxNpcTargets, self::MAX_TOTAL_LINES - 1);
                if ($npcBudget > 0) {
                    try {
                        $rows = NpcSentimentDAO::latestTowardNpcs($playthroughId, $characterId);
                        if (is_array($rows)) {
                            $npcLines = self::formatNpcSentimentLines(
                                $rows,
                                $npcName,
                                $minNpcFeeling,
                                $npcBudget,
                                $priorityPartnerName,
                            );
                        }
                    } catch (Throwable) {
                        $npcLines = [];
                    }
                }
            }

            if ($playerLine === null && $npcLines === []) {
                return [];
            }

            $lines = $playerLine !== null
                ? [$playerLine, ...$npcLines]
                : [...$npcLines, self::NPC_GUIDANCE_LINE];

            return array_slice($lines, 0, self::MAX_TOTAL_LINES);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Renders lines in the same XML section format used by DialogueTurnHooks::prompt().
     *
     * @param list<string> $lines
     */
    private function renderSectionText(array $lines): string
    {
        if (class_exists(PromptManager::class) && method_exists(PromptManager::class, 'pluginSectionsText')) {
            return PromptManager::pluginSectionsText([
                ['name' => self::SECTION_NAME, 'after' => 'character', 'lines' => $lines],
            ]);
        }

        $escaped = array_map(
            static fn (string $line): string => htmlspecialchars($line, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $lines
        );

        return '<' . self::SECTION_NAME . ">\n" . implode("\n", $escaped) . "\n</" . self::SECTION_NAME . '>';
    }
}
