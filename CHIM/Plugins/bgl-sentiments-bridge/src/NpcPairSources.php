<?php

/**
 * Turns one NPC's stored events and diary entries into ordered SentimentEngine items
 * for a directed NPC -> NPC pair (mirroring CHIM 4's SentimentSources for Phase 2).
 */
declare(strict_types=1);

namespace BglSentimentsBridge;

use Chim\Managers\ContextManager\PhysicalFact;
use Chim\Managers\SentimentManager\SentimentSources;

final class NpcPairSources
{
    public const SETTLE_SECONDS = 30;

    /** @var list<string> Generic title/role words skipped when picking a distinguishing name token. */
    private const TITLE_STOPWORDS = [
        'the', 'of', 'and', 'sir', 'ser', 'mr', 'mrs', 'ms', 'dr', 'lord', 'lady',
        'king', 'queen', 'prince', 'princess', 'jarl', 'general', 'legate', 'captain',
        'commander', 'colonel', 'lieutenant', 'sergeant', 'steward', 'housecarl', 'thane',
        'arch-mage', 'master', 'brother', 'sister', 'father', 'mother', 'elder', 'high',
        'eternal', 'count', 'countess', 'baron', 'baroness', 'duke', 'duchess', 'dame',
        'chief', 'chieftain', 'priest', 'priestess', 'knight', 'guard', 'imperial',
        'stormcloak', 'bandit', 'soldier', 'leader', 'merchant', 'blacksmith', 'innkeeper',
    ];

    public function __construct(
        private readonly int $sourceCharacterId,
        private readonly string $sourceName,
        private readonly int $targetCharacterId,
        private readonly string $targetName,
        private readonly bool $evolveFromReflections = true,
    ) {
    }

    /**
     * Checks whether a reflection text mentions the target NPC by full name or distinguishing first token.
     */
    public static function mentionsTarget(string $text, string $targetName): bool
    {
        $trimmed = trim($targetName);
        if ($trimmed === '' || $text === '') {
            return false;
        }

        $candidates = [$trimmed];
        $tokens = preg_split('/\s+/u', $trimmed) ?: [];
        foreach ($tokens as $token) {
            $clean = trim($token, ".,;:!?\"'()[]{}");
            if (mb_strlen($clean) < 3) {
                continue;
            }
            if (in_array(mb_strtolower($clean), self::TITLE_STOPWORDS, true)) {
                continue;
            }
            if (mb_strtolower($clean) !== mb_strtolower($trimmed)) {
                $candidates[] = $clean;
            }
            break;
        }

        foreach ($candidates as $candidate) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($candidate, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when at least one item will advance the pair's learned state (not just skip rows).
     *
     * @param list<array<string, mixed>> $items
     */
    public static function hasActionableItems(array $items): bool
    {
        foreach ($items as $item) {
            $kind = $item['kind'] ?? null;
            if (in_array($kind, ['reflection', 'combat', 'transfer'], true)) {
                return true;
            }
            if ($kind === 'chain' && SentimentSources::chainInput($item) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the character ID of the only entry with a role, 'player' for the player, or null when none or several.
     *
     * @param list<array<string, mixed>> $present
     */
    public static function side(array $present, string $role): int|string|null
    {
        $found = [];
        foreach ($present as $entry) {
            if (!is_array($entry) || ($entry['role'] ?? null) !== $role) {
                continue;
            }
            if (!empty($entry['player'])) {
                $found[] = 'player';
            } elseif (is_int($entry['character_id'] ?? null)) {
                $found[] = $entry['character_id'];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Returns ordered items consumable by SentimentEngine::apply($state, $item, $sourceName, $targetName),
     * stopping before the first unsettled dialogue chain involving the target NPC.
     *
     * @param list<array<string, mixed>> $events Rows of ContextEventDAO::findSentimentSources(), oldest first.
     * @param list<array<string, mixed>> $diaries Rows of RequestedDiaryDAO::findWrittenAfter(), oldest first.
     * @return list<array<string, mixed>>
     */
    public function items(array $events, array $diaries, int $now): array
    {
        $chains = [];
        $items = [];
        foreach ($events as $row) {
            $kind = $this->kindOf($row);
            if ($kind === 'line') {
                $line = $this->line($row);
                if ($line === null) {
                    continue;
                }
                $involvesTarget = $line['_involves_target'];
                unset($line['_involves_target']);

                $chainKey = $row['chain_id'] ?? ('event:' . $row['id']);
                if (!isset($chains[$chainKey])) {
                    $chains[$chainKey] = count($items);
                    $items[] = ['kind' => 'chain', 'lines' => [], 'events' => [], '_has_target' => false];
                }
                $item = &$items[$chains[$chainKey]];
                $item['lines'][] = $line;
                $item['events'][] = $row;
                if ($involvesTarget) {
                    $item['_has_target'] = true;
                }
                unset($item);
                continue;
            }

            $item = match ($kind) {
                'thought' => $this->thought($row),
                'combat' => $this->combat($row),
                'transfer' => $this->transfer($row),
                default => null,
            };
            $items[] = $item ?? ['kind' => 'skip'];
            $items[array_key_last($items)]['events'] = [$row];
        }

        $ordered = [];
        foreach ($items as $item) {
            $last = $item['events'][array_key_last($item['events'])];
            $hasTarget = (bool) ($item['_has_target'] ?? false);
            unset($item['_has_target']);

            if ($item['kind'] === 'chain') {
                if (!$hasTarget) {
                    $item = ['kind' => 'skip', 'events' => $item['events']];
                } else {
                    $recordedAt = strtotime((string) $last['recorded_at']);
                    if ($recordedAt !== false && $now - $recordedAt < self::SETTLE_SECONDS) {
                        $first = $item['events'][0];
                        $ordered[] = [
                            'kind' => 'wait',
                            'gamets' => (int) $first['gamets'],
                            'gametm' => (int) $first['gametm'],
                            'order' => (int) $first['id'],
                        ];
                        break;
                    }
                }
            }

            $ordered[] = $item + [
                'gamets' => (int) $last['gamets'],
                'gametm' => (int) $last['gametm'],
                'order' => (int) $last['id'],
                'cursor' => [
                    'type' => 'event',
                    'id' => (int) $last['id'],
                    'gamets' => (int) $last['gamets'],
                    'gametm' => (int) $last['gametm'],
                ],
            ];
        }

        foreach ($diaries as $diary) {
            $text = trim((string) ($diary['text'] ?? ''));
            $isReflection = $this->evolveFromReflections && $text !== '' && self::mentionsTarget($text, $this->targetName);
            $ordered[] = [
                'kind' => $isReflection ? 'reflection' : 'skip',
                'thought' => false,
                'text' => $text,
                'gamets' => (int) $diary['gamets'],
                'gametm' => (int) $diary['gametm'],
                'order' => (int) $diary['id'],
                'id' => (int) $diary['id'],
                'cursor' => [
                    'type' => 'diary',
                    'id' => (int) $diary['id'],
                    'gamets' => (int) $diary['gamets'],
                    'gametm' => (int) $diary['gametm'],
                ],
            ];
        }

        // Events and diaries merged on game time; at the same time an event comes first.
        usort(
            $ordered,
            static fn (array $a, array $b): int => [$a['gamets'], $a['gametm'], isset($a['cursor']) && $a['cursor']['type'] === 'diary', $a['order']]
                <=> [$b['gamets'], $b['gametm'], isset($b['cursor']) && $b['cursor']['type'] === 'diary', $b['order']]
        );

        $result = [];
        foreach ($ordered as $item) {
            if ($item['kind'] === 'wait') {
                break;
            }
            unset($item['events'], $item['order']);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Tells which item a row becomes.
     *
     * @param array<string, mixed> $row
     */
    private function kindOf(array $row): string
    {
        $eventType = is_string($row['event_type'] ?? null) ? $row['event_type'] : '';
        if (str_starts_with($eventType, 'plugin.mind-poisoning.')) {
            return 'skip';
        }

        return match ($eventType) {
            'dialogue', 'menu_dialogue', 'bgl.conversation' => 'line',
            'bgl.thought' => 'thought',
            'npc.action' => match ($row['payload']['action'] ?? null) {
                'combat_start' => 'combat',
                PhysicalFact::ITEMS_TRANSFERRED => 'transfer',
                default => 'skip',
            },
            default => 'skip',
        };
    }

    /**
     * Converts a spoken row into a SentimentSources-compatible line array.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function line(array $row): ?array
    {
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $text = trim((string) ($payload['text'] ?? ''));
        if ($text === '' || (($row['event_type'] ?? null) === 'menu_dialogue' && preg_match('/\A[A-Z0-9_]+\z/', $text) === 1)) {
            return null;
        }
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        $speaker = self::side($present, 'speaker');
        $listener = self::side($present, 'listener');
        $mood = trim((string) ($payload['mood'] ?? ''));
        $topic = trim((string) ($payload['topic'] ?? ''));

        return [
            'speaker' => trim((string) ($payload['speaker_name'] ?? '')) ?: $this->nameOf($speaker),
            'listener' => trim((string) ($payload['listener_name'] ?? '')) ?: $this->nameOf($listener),
            'text' => $text,
            'mood' => $mood === '' ? null : $mood,
            'intensity' => $mood !== '' && isset($payload['emotion_intensity']) ? (string) $payload['emotion_intensity'] : null,
            // Exact key names required by SentimentSources::chainInput().
            'by_npc' => $speaker === $this->sourceCharacterId,
            'to_player' => $listener === $this->targetCharacterId,
            'voice' => ($payload['input_mode'] ?? null) === 'voice',
            'context' => match ($row['event_type'] ?? null) {
                'menu_dialogue' => 'Real in-game menu dialogue' . ($topic === '' ? '.' : ' (topic: ' . $topic . ').'),
                'bgl.conversation' => 'Real NPC-to-NPC conversation.',
                default => 'Real in-game dialogue.',
            },
            'gamets' => (int) $row['gamets'],
            '_involves_target' => $speaker === $this->targetCharacterId || $listener === $this->targetCharacterId,
        ];
    }

    /**
     * A bgl.thought by the source NPC naming the target NPC, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function thought(array $row): ?array
    {
        if (!$this->evolveFromReflections) {
            return null;
        }
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        $text = trim((string) ($payload['text'] ?? ''));
        if ($text === '' || self::side($present, 'actor') !== $this->sourceCharacterId || !self::mentionsTarget($text, $this->targetName)) {
            return null;
        }

        return ['kind' => 'reflection', 'thought' => true, 'text' => $text, 'id' => (int) $row['id']];
    }

    /**
     * A combat_start by the source NPC targeting the target NPC, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function combat(array $row): ?array
    {
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        if (self::side($present, 'actor') !== $this->sourceCharacterId
            || self::side($present, 'target') !== $this->targetCharacterId) {
            return null;
        }

        return ['kind' => 'combat', 'id' => (int) $row['id']];
    }

    /**
     * A trade or gold transfer between the source and target NPCs, else null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function transfer(array $row): ?array
    {
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        $actor = self::side($present, 'actor');
        $target = self::side($present, 'target');
        $matches = ($actor === $this->sourceCharacterId && $target === $this->targetCharacterId)
            || ($actor === $this->targetCharacterId && $target === $this->sourceCharacterId);
        if (!$matches) {
            return null;
        }

        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $gold = 0;
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (is_array($item) && ($item['form_id'] ?? null) === PhysicalFact::GOLD_FORM_ID) {
                $gold += max(1, (int) ($item['count'] ?? 1));
            }
        }
        $trade = ($payload['trade'] ?? false) === true;
        if (!$trade && $gold === 0) {
            return null;
        }

        $giver = ($payload['direction'] ?? null) === PhysicalFact::TAKE ? $target : $actor;
        $from = $giver === $this->targetCharacterId ? $this->targetName : $this->sourceName;
        $to = $giver === $this->targetCharacterId ? $this->sourceName : $this->targetName;
        $evidence = $trade
            ? sprintf('Recorded items_transferred event #%d records a trade between %s and %s.', $row['id'], $this->sourceName, $this->targetName)
            : sprintf('Recorded items_transferred event #%d records a transfer of %d Gold from %s to %s.', $row['id'], $gold, $from, $to);

        return ['kind' => 'transfer', 'id' => (int) $row['id'], 'evidence' => $evidence];
    }

    /**
     * Display fallback for a line side.
     */
    private function nameOf(int|string|null $side): string
    {
        return match (true) {
            $side === $this->sourceCharacterId => $this->sourceName,
            $side === $this->targetCharacterId => $this->targetName,
            default => 'Someone',
        };
    }
}
