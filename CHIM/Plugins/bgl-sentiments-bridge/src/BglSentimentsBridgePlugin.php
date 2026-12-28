<?php

/**
 * Injects live CHIM 4 17-dimension Sentiments (NPC-to-player where core omits it, and
 * present or strongest NPC-to-NPC ties) into foreground dialogue turns and Background Life
 * thought and conversation prompts without patching CHIM 4 core.
 */
declare(strict_types=1);

namespace BglSentimentsBridge;

use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\DbManager\Database;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\SentimentManager\SentimentEngine;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Throwable;

final class BglSentimentsBridgePlugin implements PluginInterface
{
    private const BGL_SECTION_NAME = 'bgl_sentiments';
    private const LIVE_SECTION_NAME = 'sentiments_bridge';
    private const MAX_TOTAL_LINES = 6;
    private const DEFAULT_MAX_FEELINGS_PER_NPC = 8;
    private const MAX_FEELINGS_CAP = 17;
    private const MAX_LABELS_PER_NPC = 6;
    /** @var array<string, int> High-salience romantic, hostile, betrayal, and intense labels shown first. */
    private const LABEL_PRIORITY_TIERS = [
        'lover' => 3,
        'romantic attachment' => 3,
        'crush' => 3,
        'secret admirer' => 3,
        'shared intimacy' => 3,
        'bedmate' => 3,
        'ex-lover' => 3,
        'nemesis' => 3,
        'enemy' => 3,
        'foe' => 3,
        'traitor' => 3,
        'betrayed' => 3,
        'estranged' => 3,
        'rival' => 3,
        'obsessed' => 3,
        'enthralled' => 3,
        'fanatical' => 3,
        'familial' => 2,
        'family-like' => 2,
        'best friend' => 2,
        'confidant' => 2,
        'mentor' => 2,
        'student' => 2,
        'former master' => 2,
        'former student' => 2,
        'accomplice' => 2,
        'indebted' => 2,
        'hirer' => 2,
        'patron' => 2,
        'servant' => 2,
        'client' => 2,
        'colleague' => 2,
        'professional' => 2,
    ];
    private const NPC_GUIDANCE_LINE = 'Let these feelings colour your thoughts, words, and actions; never name these labels or numbers.';
    private const DIALOGUE_CONTEXT_TURN_KINDS = [
        TurnKind::PLAYER,
        TurnKind::RECHAT,
        TurnKind::BORED,
        TurnKind::EVENT_COMMENT,
        TurnKind::COMPANION,
        TurnKind::PLUGIN_TURN,
        TurnKind::BGL_THOUGHT,
        TurnKind::BGL_CONVERSATION,
    ];

    /** @var array{playthroughId: string, characterId: int, gamets: int, npcName: string}|null */
    private ?array $pendingConversation = null;

    /**
     * Registers live dialogue and Background Life prompt hooks without touching the database.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();
        $registrar->filter(
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            fn (ContextSectionsPayload $payload): ContextSectionsPayload => $this->onContextSections($context, $payload),
            turnKinds: self::DIALOGUE_CONTEXT_TURN_KINDS,
        );
        $registrar->filter(
            Hooks::DIALOGUE_PROMPT_MESSAGES,
            fn (PromptMessagesPayload $payload): PromptMessagesPayload => $this->onPromptMessages($context, $payload),
            turnKinds: [TurnKind::BGL_CONVERSATION],
        );
        $registrar->worker(new NpcSentimentEvolutionWorker($context));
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
     * Resolves live faded vector and labels from a sentiment snapshot row when state['anchor'] exists,
     * falling back to stored top-level vector/labels for synthetic or fixture rows.
     *
     * @param array<string, mixed> $row
     * @return array{vector: array<string, mixed>, labels: list<mixed>}
     */
    public static function resolveRowSentiment(
        array $row,
        int $gamets = 0,
        ?SentimentParameters $parameters = null,
    ): array {
        $state = $row['state'] ?? null;
        if (is_array($state) && is_array($state['anchor'] ?? null) && class_exists(SentimentEngine::class)) {
            $at = max($gamets, (int) ($row['cursor_gamets'] ?? 0));
            $vector = SentimentEngine::vectorAt($state, $at, $parameters);
            $labels = SentimentEngine::labelsAt($state, $at, 0, $parameters);

            return [
                'vector' => is_array($vector) ? $vector : [],
                'labels' => is_array($labels) ? array_values($labels) : [],
            ];
        }

        return [
            'vector' => is_array($row['vector'] ?? null) ? $row['vector'] : [],
            'labels' => is_array($row['labels'] ?? null) ? array_values($row['labels']) : [],
        ];
    }

    /**
     * Collects deduplicated non-creature present NPC names (excluding self) from speaker, nearbyActors, and party.
     *
     * @return list<string>
     */
    public static function extractPresentActorNames(ContextSectionsPayload $payload, string $npcName): array
    {
        $selfKey = mb_strtolower(trim($npcName));
        $seen = [];

        $addName = static function (mixed $raw) use (&$seen, $selfKey): void {
            if (!is_string($raw)) {
                return;
            }
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return;
            }
            $key = mb_strtolower($trimmed);
            if ($key === $selfKey || isset($seen[$key])) {
                return;
            }
            $seen[$key] = $trimmed;
        };

        $turnKind = $payload->turnKind();
        if ($turnKind === TurnKind::RECHAT || ($payload->speakerCharacterId !== null && $payload->speakerCharacterId > 0)) {
            $addName($payload->speakerName);
        }

        $nearbyActors = $payload->sections['nearbyActors'] ?? null;
        if (is_array($nearbyActors)) {
            foreach ($nearbyActors as $entry) {
                if (is_array($entry)) {
                    if (($entry['is_creature'] ?? false) === true) {
                        continue;
                    }
                    $addName($entry['name'] ?? null);
                } elseif (is_string($entry)) {
                    $addName($entry);
                }
            }
        }

        $party = $payload->sections['party'] ?? null;
        if (is_array($party)) {
            foreach ($party as $entry) {
                $addName($entry);
            }
        }

        return array_values($seen);
    }

    /**
     * Evaluates a core_dialogue_request row to tell whether CHIM 4 core skipped NPC-to-player sentiment on TurnKind::PLAYER.
     *
     * @param array<string, mixed>|null $row
     */
    public static function evaluateCoreSkippedPlayerRow(?array $row): bool
    {
        if ($row === null) {
            return false;
        }
        if (($row['input_mode'] ?? null) === 'continue') {
            return true;
        }
        if (trim((string) ($row['obs'] ?? '')) !== '') {
            return true;
        }
        $rawBook = $row['book'] ?? null;
        if ($rawBook !== null) {
            $bookText = trim((string) $rawBook);
            if ($bookText !== '' && strtolower($bookText) !== 'null' && $bookText !== '{}' && $bookText !== '[]') {
                return true;
            }
        }

        return false;
    }

    /**
     * Looks up the newest core_dialogue_request row for a chain to detect continue/observation/book turns.
     * Fails safe to false so standard player turns never duplicate core's NPC-to-player sentiment block.
     */
    private static function coreSkippedPlayerSentiment(?string $chainId): bool
    {
        $trimmed = trim((string) ($chainId ?? ''));
        if ($trimmed === '' || !class_exists(Database::class)) {
            return false;
        }

        try {
            $row = Database::getEntityManager()->getConnection()->fetchAssociative(
                "SELECT input_mode, request_payload->'dialogue'->>'observation' AS obs, request_payload->'book' AS book "
                . 'FROM core_dialogue_request WHERE chain_id = :chainId ORDER BY id DESC LIMIT 1',
                ['chainId' => $trimmed]
            );

            return self::evaluateCoreSkippedPlayerRow(is_array($row) ? $row : null);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Formats strongest non-neutral NPC-to-NPC sentiment rows into compact lines without database IDs.
     *
     * @param list<array<string, mixed>> $rows Rows from NpcSentimentDAO::latestTowardNpcs().
     * @param list<string>|null $allowedTargetNames Optional present-actor whitelist (case-insensitive).
     * @return list<string>
     */
    public static function formatNpcSentimentLines(
        array $rows,
        string $npcName,
        int $minFeeling,
        int $maxTargets,
        ?string $priorityPartnerName = null,
        int $gamets = 0,
        ?SentimentParameters $parameters = null,
        ?array $allowedTargetNames = null,
        ?int $priorityTargetId = null,
        int $maxFeelingsPerNpc = self::DEFAULT_MAX_FEELINGS_PER_NPC,
    ): array {
        if ($maxTargets <= 0) {
            return [];
        }

        $hasPriorityId = $priorityTargetId !== null && $priorityTargetId > 0;
        $allowedLookup = null;
        if ($allowedTargetNames !== null) {
            $allowedLookup = [];
            foreach ($allowedTargetNames as $name) {
                if (!is_string($name)) {
                    continue;
                }
                $key = mb_strtolower(trim($name));
                if ($key !== '') {
                    $allowedLookup[$key] = true;
                }
            }
            if ($allowedLookup === [] && !$hasPriorityId) {
                return [];
            }
        }

        $selfKey = mb_strtolower(trim($npcName));
        $priorityKey = $priorityPartnerName !== null ? mb_strtolower(trim($priorityPartnerName)) : '';
        $feelingsCap = max(1, $maxFeelingsPerNpc);
        $candidates = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $targetName = is_string($row['target_name'] ?? null) ? trim($row['target_name']) : '';
            if ($targetName === '') {
                continue;
            }
            $targetKey = mb_strtolower($targetName);
            if ($targetKey === $selfKey) {
                continue;
            }

            $rawTargetId = $row['target_character_id'] ?? null;
            $targetId = (is_int($rawTargetId) || is_numeric($rawTargetId)) ? (int) $rawTargetId : null;
            $isPriority = ($hasPriorityId && $targetId === $priorityTargetId)
                || ($priorityKey !== '' && $targetKey === $priorityKey);

            if ($allowedLookup !== null && !isset($allowedLookup[$targetKey]) && !$isPriority) {
                continue;
            }

            $resolved = self::resolveRowSentiment($row, $gamets, $parameters);
            $rawVector = $resolved['vector'];
            if (!is_array($rawVector) || $rawVector === []) {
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
            $topFeelings = array_slice($feelings, 0, $feelingsCap);
            $feelingParts = array_map(
                static fn (array $entry): string => sprintf('%s %d/100', $entry['dimension'], $entry['value']),
                $topFeelings
            );

            $labelEntries = [];
            $rawLabels = $resolved['labels'];
            foreach ($rawLabels as $labelIndex => $label) {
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
                $strength = is_numeric($label['strength'] ?? null) ? (int) $label['strength'] : 0;
                $tierKey = strtolower($type !== '' ? $type : $displayName);
                $labelEntries[] = [
                    'formatted' => $formatted,
                    'tier' => self::LABEL_PRIORITY_TIERS[$tierKey] ?? 1,
                    'strength' => $strength,
                    'index' => (int) $labelIndex,
                ];
            }
            usort(
                $labelEntries,
                static fn (array $a, array $b): int => $b['tier'] <=> $a['tier']
                    ?: $b['strength'] <=> $a['strength']
                    ?: $a['index'] <=> $b['index']
            );
            $labelNames = [];
            foreach ($labelEntries as $entry) {
                if (!in_array($entry['formatted'], $labelNames, true)) {
                    $labelNames[] = $entry['formatted'];
                }
                if (count($labelNames) >= self::MAX_LABELS_PER_NPC) {
                    break;
                }
            }

            $candidates[] = [
                'targetName' => $targetName,
                'targetKey' => $targetKey,
                'isPriority' => $isPriority ? 1 : 0,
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
     * Injects sentiment lines directly for live dialogue and BGL_THOUGHT, or captures turn metadata for BGL_CONVERSATION.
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
                    true,
                    null,
                    null,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::BGL_SECTION_NAME, $lines, 'character');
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

                return $payload;
            }

            $nearbyOnly = (bool) $context->setting('nearby_only_in_dialogue');
            $allowedTargets = $nearbyOnly ? self::extractPresentActorNames($payload, $npcName) : null;

            if ($turnKind === TurnKind::PLAYER) {
                if (!(bool) $context->setting('include_in_player_dialogue')) {
                    return $payload;
                }
                // Core injects NPC->Player sentiment on standard TurnKind::PLAYER turns, but skips it on
                // continue/observation/book turns; re-inject only when core skipped it (fail-safe false).
                $includePlayer = (bool) $context->setting('include_player_in_unprompted_and_rechat')
                    && self::coreSkippedPlayerSentiment($payload->chainId);
                $lines = $this->buildLines(
                    $context,
                    $payload->playthroughId,
                    $payload->npcCharacterId,
                    $payload->gamets,
                    $npcName,
                    null,
                    $includePlayer,
                    $allowedTargets,
                    null,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::LIVE_SECTION_NAME, $lines, 'character');
            }

            if ($turnKind === TurnKind::RECHAT) {
                if (!(bool) $context->setting('include_in_rechat')) {
                    return $payload;
                }
                $lines = $this->buildLines(
                    $context,
                    $payload->playthroughId,
                    $payload->npcCharacterId,
                    $payload->gamets,
                    $npcName,
                    $payload->speakerName,
                    (bool) $context->setting('include_player_in_unprompted_and_rechat'),
                    $allowedTargets,
                    $payload->speakerCharacterId,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::LIVE_SECTION_NAME, $lines, 'character');
            }

            if ($turnKind === TurnKind::BORED) {
                if (!(bool) $context->setting('include_in_bored')) {
                    return $payload;
                }
                $priorityName = ($payload->speakerCharacterId !== null && $payload->speakerCharacterId > 0)
                    ? $payload->speakerName
                    : null;
                $lines = $this->buildLines(
                    $context,
                    $payload->playthroughId,
                    $payload->npcCharacterId,
                    $payload->gamets,
                    $npcName,
                    $priorityName,
                    (bool) $context->setting('include_player_in_unprompted_and_rechat'),
                    $allowedTargets,
                    $payload->speakerCharacterId,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::LIVE_SECTION_NAME, $lines, 'character');
            }

            if (
                $turnKind === TurnKind::EVENT_COMMENT
                || $turnKind === TurnKind::COMPANION
                || $turnKind === TurnKind::PLUGIN_TURN
            ) {
                if (!(bool) $context->setting('include_in_event_and_companion')) {
                    return $payload;
                }
                $priorityName = ($payload->speakerCharacterId !== null && $payload->speakerCharacterId > 0)
                    ? $payload->speakerName
                    : null;
                $lines = $this->buildLines(
                    $context,
                    $payload->playthroughId,
                    $payload->npcCharacterId,
                    $payload->gamets,
                    $npcName,
                    $priorityName,
                    (bool) $context->setting('include_player_in_unprompted_and_rechat'),
                    $allowedTargets,
                    $payload->speakerCharacterId,
                );
                if ($lines === []) {
                    return $payload;
                }

                return $payload->withPluginSection(self::LIVE_SECTION_NAME, $lines, 'character');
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
                true,
                null,
                null,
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
     * @param list<string>|null $allowedTargetNames
     * @return list<string>
     */
    private function buildLines(
        PluginContext $context,
        string $playthroughId,
        int $characterId,
        int $gamets,
        string $npcName,
        ?string $priorityPartnerName,
        bool $includePlayer = true,
        ?array $allowedTargetNames = null,
        ?int $priorityTargetId = null,
    ): array {
        if (!class_exists(ConfigManager::class) || !class_exists(SentimentManager::class)) {
            return [];
        }

        try {
            $config = new ConfigManager();
            if (!SentimentManager::enabledFor($config, $characterId)) {
                return [];
            }

            $parameters = class_exists(SentimentParameters::class)
                ? SentimentParameters::forCharacter($config, $characterId)
                : null;

            $playerLine = null;
            if ($includePlayer) {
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
            }

            $npcLines = [];
            $hasPriorityId = $priorityTargetId !== null && $priorityTargetId > 0;
            $skipNpcRead = $allowedTargetNames !== null && $allowedTargetNames === [] && !$hasPriorityId;
            if (
                !$skipNpcRead
                && (bool) $context->setting('include_npc_sentiments')
                && class_exists(NpcSentimentDAO::class)
            ) {
                $maxNpcTargets = max(0, min(8, (int) $context->setting('max_npc_targets')));
                $minNpcFeeling = max(15, min(80, (int) $context->setting('min_npc_feeling')));
                $effectiveMinFeeling = $parameters !== null
                    ? max($minNpcFeeling, $parameters->promptMinFeeling)
                    : $minNpcFeeling;
                $maxFeelingsPerNpc = ($parameters !== null && $parameters->promptFeelings > 0)
                    ? max(1, min(self::MAX_FEELINGS_CAP, $parameters->promptFeelings))
                    : self::DEFAULT_MAX_FEELINGS_PER_NPC;
                $npcBudget = min($maxNpcTargets, self::MAX_TOTAL_LINES - 1);
                if ($npcBudget > 0) {
                    try {
                        $rows = NpcSentimentDAO::latestTowardNpcs($playthroughId, $characterId);
                        if (is_array($rows)) {
                            $npcLines = self::formatNpcSentimentLines(
                                $rows,
                                $npcName,
                                $effectiveMinFeeling,
                                $npcBudget,
                                $priorityPartnerName,
                                $gamets,
                                $parameters,
                                $allowedTargetNames,
                                $priorityTargetId,
                                $maxFeelingsPerNpc,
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
     * Renders BGL lines in the same XML section format used by DialogueTurnHooks::prompt().
     *
     * @param list<string> $lines
     */
    private function renderSectionText(array $lines): string
    {
        if (class_exists(PromptManager::class) && method_exists(PromptManager::class, 'pluginSectionsText')) {
            return PromptManager::pluginSectionsText([
                ['name' => self::BGL_SECTION_NAME, 'after' => 'character', 'lines' => $lines],
            ]);
        }

        $escaped = array_map(
            static fn (string $line): string => htmlspecialchars($line, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $lines
        );

        return '<' . self::BGL_SECTION_NAME . ">\n" . implode("\n", $escaped) . "\n</" . self::BGL_SECTION_NAME . '>';
    }
}
