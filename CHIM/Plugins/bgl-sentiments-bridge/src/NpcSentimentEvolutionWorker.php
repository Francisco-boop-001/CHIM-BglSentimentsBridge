<?php

/**
 * Deselectable background worker that evolves directed NPC -> NPC sentiments inside
 * core_npc_sentiment_snapshot (target_kind = 'npc') using CHIM 4's native SentimentEngine,
 * SentimentEvaluator, reply cache, and hourly request budget — with zero custom tables.
 */
declare(strict_types=1);

namespace BglSentimentsBridge;

use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\ModelDeferred;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\PhysicalFact;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\SentimentManager\SentimentEngine;
use Chim\Managers\SentimentManager\SentimentEvaluator;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Workers\Sentiments\SentimentWorker;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use Throwable;

final class NpcSentimentEvolutionWorker implements WorkerInterface
{
    public const NAME = 'npc-sentiments';
    public const UNIT_NAMESPACE = 'bgl-sentiments-bridge:npc-sentiments';

    private const DIRECT_EVENT_SCAN = 1500;
    private const REFLECTION_SCAN = 500;

    /**
     * Never touches the database here; WorkerRegistry::create() runs before Database::boot().
     *
     * @param (Closure(int): DecisionModelDriver)|null $driverFor
     * @param (Closure(): int)|null $clock Unix timestamp supplier for chain settle checks.
     */
    public function __construct(
        private readonly PluginContext $context,
        private readonly ?Closure $driverFor = null,
        private readonly ?ConfigManager $config = null,
        private readonly ?Closure $clock = null,
        private readonly bool $cache = true,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Evolves NPC-to-NPC sentiments from dialogue, BGL conversations, thoughts, diaries, combat, and trades.';
    }

    /**
     * Deterministic signed 32-bit advisory lock ID safe for PostgreSQL pg_try_advisory_lock().
     */
    public static function lockId(int $sourceId, int $targetId): int
    {
        return (int) (crc32("{$sourceId}:{$targetId}") & 0x7fffffff);
    }

    /**
     * Counts pending NPC -> NPC pairs without calling an LLM or writing anything.
     */
    public function pendingUnits(): int
    {
        if (!$this->isEnabled()) {
            return 0;
        }
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return 0;
        }
        $config = $this->config ?? new ConfigManager();

        return count($this->pendingPairs($playthroughId, $config));
    }

    /**
     * Evolves pending NPC -> NPC pairs up to unit, pair, time, and hourly-budget limits.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        if (!$this->isEnabled()) {
            return WorkerReport::idle(self::NAME, 'disabled');
        }
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no_active_playthrough');
        }
        $config = $this->config ?? new ConfigManager();
        $pending = $this->pendingPairs($playthroughId, $config);
        if ($pending === []) {
            return (new WorkerReport(self::NAME))->finish(0);
        }
        $budget = SentimentWorker::remainingBudget($config);
        if ($budget === 0) {
            return WorkerReport::idle(self::NAME, 'hourly_request_budget_used');
        }
        $connectorId = SentimentWorker::connectorId($config);
        if ($connectorId === null) {
            return WorkerReport::idle(self::NAME, 'no_decision_connector');
        }
        try {
            $driver = ($this->driverFor ?? static fn (int $id): DecisionModelDriver => LLMWrapper::forDecisionConnectorId($id))($connectorId);
        } catch (DriverConfigurationException) {
            return WorkerReport::failed(self::NAME, 'decision_connector_unusable');
        }

        $maxPairsPerRun = max(1, min(20, (int) $this->context->setting('max_pairs_per_run')));
        $maxEvaluationsPerPair = max(1, min(20, (int) $this->context->setting('max_evaluations_per_pair')));
        $evolveFromReflections = (bool) $this->context->setting('evolve_from_reflections');

        $evaluator = new SentimentEvaluator($driver, $this->cache);
        $report = new WorkerReport(self::NAME);
        $waiting = WorkerUnit::findWaitingKeys(self::UNIT_NAMESPACE);
        $attempted = 0;

        foreach ($pending as $pair) {
            if ($attempted >= $maxPairsPerRun || $limits->reached($attempted) || $limits->stopRequested()) {
                break;
            }
            $remaining = $budget === null ? null : SentimentWorker::remainingBudget($config);
            $pairLimit = $remaining === null ? $maxEvaluationsPerPair : min($maxEvaluationsPerPair, $remaining);
            if ($pairLimit <= 0) {
                break;
            }

            $sourceId = $pair['source_id'];
            $targetId = $pair['target_id'];
            $unitKey = "{$sourceId}:{$targetId}";
            if (in_array($unitKey, $waiting, true) || !WorkerUnit::tryLock(SentimentWorker::NAME, $sourceId)) {
                $report->unitsSkipped++;
                continue;
            }

            try {
                $attempted++;
                $done = $this->runPair($playthroughId, $sourceId, $targetId, $evaluator, $config, $pairLimit, $evolveFromReflections);
                if ($done) {
                    $report->unitsDone++;
                } else {
                    $report->unitsSkipped++;
                }
                WorkerUnit::clear(self::UNIT_NAMESPACE, $unitKey);
            } catch (ModelDeferred) {
                return $report->deferred();
            } catch (Throwable $exception) {
                // Only the class name is recorded: provider or SQL errors may contain dialogue text.
                WorkerUnit::recordFailure(self::UNIT_NAMESPACE, $unitKey, $exception::class);
                $report->addFailure("pair {$unitKey}", $exception::class);
            } finally {
                WorkerUnit::unlock(SentimentWorker::NAME, $sourceId);
            }
        }

        $remainingPending = count($this->pendingPairs($playthroughId, $config));

        return $report->finish(max(0, $remainingPending - count($waiting)));
    }

    /**
     * Checks both the master plugin toggle and the dedicated NPC evolution toggle without touching the DB.
     */
    private function isEnabled(): bool
    {
        return (bool) $this->context->setting('enabled')
            && (bool) $this->context->setting('evolve_npc_sentiments');
    }

    /**
     * Evaluates one directed (source -> target) pair and appends a standard SentimentEngine v1 snapshot.
     */
    private function runPair(
        string $playthroughId,
        int $sourceId,
        int $targetId,
        SentimentEvaluator $evaluator,
        ConfigManager $config,
        int $pairLimit,
        bool $evolveFromReflections,
    ): bool {
        $captured = Playthrough::captureWorkerControl(static function (array $control) use ($playthroughId, $sourceId, $targetId, $config): ?array {
            if ($control['playthrough_id'] !== $playthroughId) {
                return null;
            }
            $snapshot = NpcSentimentDAO::latest($playthroughId, $sourceId, $targetId);
            $state = $snapshot['state'] ?? SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));

            return ['state' => $state] + SentimentWorker::inputsAfter($playthroughId, $sourceId, $state['cursor']);
        });
        $input = $captured['input'] ?? null;
        if (!is_array($input)) {
            return false;
        }

        $sourceName = Npc::findByCharacterId($sourceId)?->getCanonicalName() ?: "NPC #{$sourceId}";
        $targetName = Npc::findByCharacterId($targetId)?->getCanonicalName() ?: "NPC #{$targetId}";
        $now = ($this->clock ?? time(...))();
        $items = (new NpcPairSources($sourceId, $sourceName, $targetId, $targetName, $evolveFromReflections))
            ->items($input['events'], $input['diaries'], $now);

        if (!NpcPairSources::hasActionableItems($items)) {
            return false;
        }

        $parameters = SentimentParameters::forCharacter($config, $sourceId);
        $state = SentimentWorker::evaluate(
            new SentimentEngine($evaluator, $parameters),
            $evaluator,
            $input['state'],
            $items,
            $sourceName,
            $targetName,
            $pairLimit
        );

        $state['bsb_evaluated'] = true;
        foreach (['mp_applied_ids', 'mp_applied_deltas'] as $metaKey) {
            if (array_key_exists($metaKey, $input['state']) && !array_key_exists($metaKey, $state)) {
                $state[$metaKey] = $input['state'][$metaKey];
            }
        }

        $snapshot = SentimentWorker::snapshotOf($playthroughId, $sourceId, $state, $parameters);
        $snapshot['target_character_id'] = $targetId;
        if ($snapshot['cursor_event_id'] === null && $snapshot['cursor_diary_id'] === null) {
            return false;
        }

        $published = Playthrough::withCurrentWorkerCapture($captured, static fn (): int => NpcSentiment::append($snapshot));

        return ($published['outcome'] ?? null) === 'accepted';
    }

    /**
     * Discovers directed NPC -> NPC pairs with new actionable interactions or reflections.
     *
     * @return list<array{source_id: int, target_id: int, is_direct: bool, last_snapshot_id: int}>
     */
    private function pendingPairs(string $playthroughId, ConfigManager $config): array
    {
        $conn = Database::getEntityManager()->getConnection();
        $evolveUnseeded = (bool) $this->context->setting('evolve_unseeded_npc_pairs');
        $evolveFromReflections = (bool) $this->context->setting('evolve_from_reflections');
        $now = ($this->clock ?? time(...))();

        // Step A: eligible source NPCs (active in core_npc.metadata or bgl.enabled, with sentiments enabled).
        $eligibleRows = $conn->fetchAllAssociative(
            "SELECT character_id, canonical_name FROM core_npc "
            . "WHERE jsonb_typeof(metadata) = 'object' "
            . "AND (metadata->>'active' = 'true' OR (metadata->'settings'->>'bgl.enabled') IN ('true', '1')) "
            . 'ORDER BY character_id'
        );
        $eligibleSources = [];
        foreach ($eligibleRows as $row) {
            $id = (int) $row['character_id'];
            if (SentimentManager::enabledFor($config, $id)) {
                $eligibleSources[$id] = (string) $row['canonical_name'];
            }
        }
        if ($eligibleSources === []) {
            return [];
        }

        // Step B: latest target_kind = 'npc' snapshots for eligible sources.
        $sourceIds = array_keys($eligibleSources);
        $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
        $snapshotRows = $conn->fetchAllAssociative(
            'SELECT DISTINCT ON (s.source_character_id, s.target_character_id) '
            . 's.id, s.source_character_id, s.target_character_id, s.cursor_gamets, s.cursor_gametm, '
            . 's.cursor_event_id, s.cursor_diary_id, s.state, n.canonical_name AS target_name '
            . 'FROM core_npc_sentiment_snapshot s '
            . 'JOIN core_npc n ON n.character_id = s.target_character_id '
            . "WHERE s.playthrough_id = ? AND s.target_kind = 'npc' "
            . "AND s.source_character_id IN ({$placeholders}) "
            . 'ORDER BY s.source_character_id, s.target_character_id, s.id DESC',
            [$playthroughId, ...$sourceIds]
        );

        $snapshotsByPair = [];
        $snapshotsBySource = [];
        $minEventGamets = null;
        $minDiaryGamets = null;
        foreach ($snapshotRows as $row) {
            $src = (int) $row['source_character_id'];
            $dst = (int) $row['target_character_id'];
            if ($src === $dst || $dst <= 0) {
                continue;
            }
            $state = json_decode((string) $row['state'], true);
            $evCur = is_array($state['cursor']['event'] ?? null)
                ? [(int) ($state['cursor']['event']['gamets'] ?? 0), (int) ($state['cursor']['event']['gametm'] ?? 0), (int) ($state['cursor']['event']['id'] ?? 0)]
                : [(int) $row['cursor_gamets'], (int) $row['cursor_gametm'], (int) ($row['cursor_event_id'] ?? 0)];
            $diCur = is_array($state['cursor']['diary'] ?? null)
                ? [(int) ($state['cursor']['diary']['gamets'] ?? 0), (int) ($state['cursor']['diary']['gametm'] ?? 0), (int) ($state['cursor']['diary']['id'] ?? 0)]
                : [(int) $row['cursor_gamets'], (int) $row['cursor_gametm'], (int) ($row['cursor_diary_id'] ?? 0)];

            $entry = [
                'id' => (int) $row['id'],
                'source_id' => $src,
                'target_id' => $dst,
                'target_name' => (string) $row['target_name'],
                'event_cursor' => $evCur,
                'diary_cursor' => $diCur,
            ];
            $snapshotsByPair["{$src}:{$dst}"] = $entry;
            $snapshotsBySource[$src][] = $entry;

            $minEventGamets = $minEventGamets === null ? $evCur[0] : min($minEventGamets, $evCur[0]);
            $minDiaryGamets = $minDiaryGamets === null ? $diCur[0] : min($minDiaryGamets, $diCur[0]);
        }

        $backfillStart = $evolveUnseeded ? SentimentManager::backfillStart($config, $playthroughId) : null;
        $defaultEventCursor = $backfillStart !== null
            ? [(int) $backfillStart['gamets'], (int) $backfillStart['gametm'], (int) $backfillStart['id']]
            : [0, 0, 0];

        $pending = [];
        $markPending = static function (int $src, int $dst, bool $isDirect) use (&$pending, $snapshotsByPair): void {
            $key = "{$src}:{$dst}";
            if (!isset($pending[$key])) {
                $pending[$key] = [
                    'source_id' => $src,
                    'target_id' => $dst,
                    'is_direct' => $isDirect,
                    'last_snapshot_id' => (int) ($snapshotsByPair[$key]['id'] ?? 0),
                ];
            } elseif ($isDirect) {
                $pending[$key]['is_direct'] = true;
            }
        };

        $admitDirect = static function (int $src, int $dst, array $evKey) use ($eligibleSources, $snapshotsByPair, $evolveUnseeded, $defaultEventCursor, $markPending): void {
            if ($src === $dst || $src <= 0 || $dst <= 0 || !isset($eligibleSources[$src])) {
                return;
            }
            $pairKey = "{$src}:{$dst}";
            $hasSeed = isset($snapshotsByPair[$pairKey]);
            if (!$hasSeed && (!$evolveUnseeded || !isset($eligibleSources[$dst]))) {
                return;
            }
            $cursor = $hasSeed ? $snapshotsByPair[$pairKey]['event_cursor'] : $defaultEventCursor;
            if ($evKey > $cursor) {
                $markPending($src, $dst, true);
            }
        };

        // Step C: bounded scan of recent direct NPC <-> NPC interactions.
        $eventRows = $conn->fetchAllAssociative(
            'SELECT id, event_type, gamets, gametm, recorded_at, chain_id, characters_present, payload '
            . 'FROM core_context_event '
            . "WHERE playthrough_id = ? AND expires_gamets IS NULL "
            . "AND (dialogue_status IS NULL OR dialogue_status = 'spoken') "
            . "AND event_type IN ('dialogue', 'menu_dialogue', 'bgl.conversation', 'npc.action') "
            . "AND (payload->>'source' IS NULL OR payload->>'source' NOT IN ('companion_comment', 'combat_bark', 'npc_greeting')) "
            . 'ORDER BY gamets DESC, gametm DESC, id DESC '
            . 'LIMIT ' . self::DIRECT_EVENT_SCAN,
            [$playthroughId]
        );

        // Find newest recorded_at per dialogue chain so in-flight chains wait SETTLE_SECONDS.
        $chainLatestRecorded = [];
        foreach ($eventRows as $row) {
            if (!in_array($row['event_type'], ['dialogue', 'menu_dialogue', 'bgl.conversation'], true)) {
                continue;
            }
            $chainKey = $row['chain_id'] ?? ('event:' . $row['id']);
            $ts = strtotime((string) $row['recorded_at']);
            if ($ts !== false && (!isset($chainLatestRecorded[$chainKey]) || $ts > $chainLatestRecorded[$chainKey])) {
                $chainLatestRecorded[$chainKey] = $ts;
            }
        }

        foreach ($eventRows as $row) {
            $type = (string) $row['event_type'];
            $present = json_decode((string) $row['characters_present'], true);
            if (!is_array($present)) {
                continue;
            }
            $evKey = [(int) $row['gamets'], (int) $row['gametm'], (int) $row['id']];

            if (in_array($type, ['dialogue', 'menu_dialogue', 'bgl.conversation'], true)) {
                $chainKey = $row['chain_id'] ?? ('event:' . $row['id']);
                $recorded = $chainLatestRecorded[$chainKey] ?? 0;
                if ($recorded > 0 && $now - $recorded < NpcPairSources::SETTLE_SECONDS) {
                    continue;
                }
                $speaker = NpcPairSources::side($present, 'speaker');
                $listener = NpcPairSources::side($present, 'listener');
                if (is_int($speaker) && is_int($listener)) {
                    $admitDirect($speaker, $listener, $evKey);
                }
                continue;
            }

            if ($type === 'npc.action') {
                $payload = json_decode((string) $row['payload'], true);
                if (!is_array($payload)) {
                    continue;
                }
                $action = $payload['action'] ?? null;
                $actor = NpcPairSources::side($present, 'actor');
                $target = NpcPairSources::side($present, 'target');
                if (!is_int($actor) || !is_int($target)) {
                    continue;
                }
                if ($action === 'combat_start') {
                    $admitDirect($actor, $target, $evKey);
                } elseif ($action === PhysicalFact::ITEMS_TRANSFERRED && self::isTradeOrGold($payload)) {
                    $admitDirect($actor, $target, $evKey);
                    $admitDirect($target, $actor, $evKey);
                }
            }
        }

        // Step D: reflections (bgl.thought and core_npc_diary) for already-seeded pairs.
        if ($evolveFromReflections && $snapshotsBySource !== []) {
            $seededSources = array_keys($snapshotsBySource);
            $sPlaceholders = implode(',', array_fill(0, count($seededSources), '?'));

            $thoughtRows = $conn->fetchAllAssociative(
                'SELECT id, gamets, gametm, characters_present, payload '
                . 'FROM core_context_event '
                . "WHERE playthrough_id = ? AND event_type = 'bgl.thought' AND expires_gamets IS NULL "
                . 'AND gamets >= ? '
                . 'ORDER BY gamets DESC, gametm DESC, id DESC '
                . 'LIMIT ' . self::REFLECTION_SCAN,
                [$playthroughId, $minEventGamets ?? 0]
            );
            foreach ($thoughtRows as $row) {
                $present = json_decode((string) $row['characters_present'], true);
                $payload = json_decode((string) $row['payload'], true);
                if (!is_array($present) || !is_array($payload)) {
                    continue;
                }
                $actor = NpcPairSources::side($present, 'actor');
                if (!is_int($actor) || !isset($snapshotsBySource[$actor])) {
                    continue;
                }
                $text = trim((string) ($payload['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $evKey = [(int) $row['gamets'], (int) $row['gametm'], (int) $row['id']];
                foreach ($snapshotsBySource[$actor] as $snap) {
                    if ($evKey > $snap['event_cursor'] && NpcPairSources::mentionsTarget($text, $snap['target_name'])) {
                        $markPending($actor, $snap['target_id'], false);
                    }
                }
            }

            $diaryRows = $conn->fetchAllAssociative(
                'SELECT id, character_id, gamets, gametm, text '
                . 'FROM core_npc_diary '
                . "WHERE playthrough_id = ? AND status = 'written' AND text IS NOT NULL AND btrim(text) <> '' "
                . "AND character_id IN ({$sPlaceholders}) AND gamets >= ? "
                . 'ORDER BY gamets DESC, gametm DESC, id DESC '
                . 'LIMIT ' . self::REFLECTION_SCAN,
                [$playthroughId, ...$seededSources, $minDiaryGamets ?? 0]
            );
            foreach ($diaryRows as $row) {
                $src = (int) $row['character_id'];
                if (!isset($snapshotsBySource[$src])) {
                    continue;
                }
                $text = trim((string) $row['text']);
                if ($text === '') {
                    continue;
                }
                $diKey = [(int) $row['gamets'], (int) $row['gametm'], (int) $row['id']];
                foreach ($snapshotsBySource[$src] as $snap) {
                    if ($diKey > $snap['diary_cursor'] && NpcPairSources::mentionsTarget($text, $snap['target_name'])) {
                        $markPending($src, $snap['target_id'], false);
                    }
                }
            }
        }

        // Step E: direct interactions first, then least recently updated, then deterministic ID order.
        $list = array_values($pending);
        usort(
            $list,
            static fn (array $a, array $b): int => ($b['is_direct'] <=> $a['is_direct'])
                ?: ($a['last_snapshot_id'] <=> $b['last_snapshot_id'])
                ?: ($a['source_id'] <=> $b['source_id'])
                ?: ($a['target_id'] <=> $b['target_id'])
        );

        return $list;
    }

    /**
     * Checks whether an items_transferred payload is a trade or moves Gold.
     *
     * @param array<string, mixed> $payload
     */
    private static function isTradeOrGold(array $payload): bool
    {
        if (($payload['trade'] ?? false) === true) {
            return true;
        }
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (is_array($item) && ($item['form_id'] ?? null) === PhysicalFact::GOLD_FORM_ID) {
                return true;
            }
        }

        return false;
    }
}
