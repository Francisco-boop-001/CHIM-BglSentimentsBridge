# BGL Sentiments Bridge

*Because neither Background Life nor live dialogue should forget how an NPC actually feels.*

**CHIM 4 Plugin API `1.0.0` · v0.3.4 · Pure PHP, no ESP, no Papyrus.**

CHIM 4 tracks 17 dimensions of feelings during live dialogue, group willingness, and dynamic biography updates. Stock CHIM 4 core only injects NPC-to-player sentiments on `standard` `TurnKind::PLAYER` turns, and its Phase 1 worker only evolves `target_kind = 'player'` rows. This plugin bridges both gaps — prompt injection **and** deselectable live NPC-to-NPC sentiment evolution — without patching `/opt/chim` core PHP or adding custom database tables.

## What it does
### Prompt injection (`dialogue.context.sections` & `dialogue.prompt.messages`)
- **Player dialogue (`player`):** adds a `<sentiments_bridge>` section via `dialogue.context.sections` containing **NPC-to-NPC sentiments only** on normal `standard` turns (never duplicating core's NPC-to-player block). On `continue`, observation, and book turns — where CHIM 4 core skips NPC-to-player sentiment (`$bookContext === null && $observation === null`) — queries `core_dialogue_request` by `chain_id` (fail-safe to `false`) and re-injects NPC-to-player sentiment when `include_player_in_unprompted_and_rechat` is enabled. Returns the payload unchanged when neither applies.
- **NPC Rechat (`rechat`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties, prioritizing the active speaker first.
- **Bored, event, companion, and plugin turns (`bored`, `event_comment`, `companion`, `plugin_turn`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties when `nearbyActors`/`party` data is provided (on `companion` turns with empty sections, injects NPC-to-player only when `nearby_only_in_dialogue` is enabled).
- **Background Life thoughts (`bgl_thought`):** adds a `<bgl_sentiments>` section carrying the NPC's live player sentiment block (`SentimentManager::promptBlock()`) plus its strongest non-neutral NPC-to-NPC ties (`NpcSentimentDAO::latestTowardNpcs()`).
- **Background Life conversations (`bgl_conversation`):** captures turn metadata on `dialogue.context.sections` and consumes it on `dialogue.prompt.messages` (strictly scoped to `bgl_conversation`, so foreground private thoughts are never wiped), reads the partner's name from the `# <Name>` user message, puts the NPC's feelings toward that partner first, and splices one `system` note before the final message.
- **Live fade & lean prompts:** computes live vector and labels from `state['anchor']` via `SentimentEngine::vectorAt()` / `labelsAt()`, filters live dialogue NPC-to-NPC rows to non-creature present actors when `nearby_only_in_dialogue` is enabled, prioritizes high-salience relationship labels (romantic, hostile, betrayal, rivalry) then strength (up to 6 labels per NPC), honors CHIM 4's `sentiments.prompt_feelings` setting (up to 17, fallback 8), caps output at 6 lines total, and omits raw database IDs.
- **Explicit `TurnKind` opt-in & exclusions:** registers `dialogue.context.sections` explicitly for `player`, `rechat`, `bored`, `event_comment`, `companion`, `plugin_turn`, `bgl_thought`, and `bgl_conversation`. Skips `narrator`, `director`, `bark`, `greeting`, `quest_comment`, `memory_summary`, and `profile_update`.

### Deselectable NPC-to-NPC sentiment evolution (`bgl-sentiments-bridge:npc-sentiments`)
- **Native CHIM 4 worker (`interval_seconds: 60`):** evolves directed `target_kind = 'npc'` pairs in `core_npc_sentiment_snapshot` for active or BGL-enabled NPCs with `sentiments.enabled = true`.
- **Reuses CHIM 4 core untouched:** uses `SentimentEngine`, `SentimentEvaluator` (sharing `SentimentDecisionCacheDAO` and CHIM's global `sentiments.requests_per_hour` budget), `SentimentSources::chainInput()`, `NpcSentiment::append()` (retaining `KEEP = 50` and automatic save-load rewind via cursor foreign keys), and `Playthrough::captureWorkerControl()` / `withCurrentWorkerCapture()`.
- **Sources:** `dialogue`, `menu_dialogue`, `bgl.conversation` (with `SETTLE_SECONDS = 30`), `bgl.thought` & written `core_npc_diary` entries (whole-word target matcher that skips generic titles like `General` / `Legate` / `Jarl`), `npc.action` `combat_start`, and trade/gold `items_transferred`.
- **One-click deselectable for future CHIM core Phase 2:** flip `evolve_npc_sentiments` to `false` in **Server Plugins** (or via `bin/plugins.php settings bgl-sentiments-bridge evolve_npc_sentiments=false`) to disable the worker completely while keeping prompt injection active. Zero custom tables or schema changes — CHIM core can pick up directly from the latest `core_npc_sentiment_snapshot` cursor with zero migration.
- **Mind Poisoning `0.2.0-beta.2` coexistence (`v0.3.1`):** acquires CHIM Core's shared `SentimentWorker::NAME` advisory lock per source NPC (keeping pair-level backoff on `bgl-sentiments-bridge:npc-sentiments`), stamps `state.bsb_evaluated = true` and preserves `mp_applied_ids` / `mp_applied_deltas`, and skips `plugin.mind-poisoning.*` events (such as `plugin.mind-poisoning.solo_reflection`). When running both plugins together, turn off Mind Poisoning's **Inject NPC Feelings In Prompt** setting so `<sentiments_bridge>` is the single NPC→NPC prompt renderer.
- **Fails quiet:** guards hook and DB calls with `class_exists()` and `try / catch (Throwable)`, and records only exception class names in `core_worker_unit`.

## What it does not do
- It does not edit `/opt/chim` core PHP, add custom DB tables, add an ESP/ESL, or ship Papyrus scripts.
- It does not modify or delete existing player sentiment rows (`target_kind = 'player'`).
- It supplies context, not mind control. A language model may still choose how heavily to lean on those feelings.
- It is not a Legacy CHIM 3 plugin and does not integrate with the legacy PRISMA/Department suite.

## Settings (CHIM 4 UI → Server Plugins)
| Key | Group | Type | Default | Range | Label |
| --- | --- | --- | --- | --- | --- |
| `enabled` | Background Life | `boolean` | `true` | — | Enable BGL Sentiments Bridge |
| `include_in_bgl_thought` | Background Life | `boolean` | `true` | — | Inject Into BGL Thoughts |
| `include_in_bgl_conversation` | Background Life | `boolean` | `true` | — | Inject Into BGL Conversations |
| `include_in_player_dialogue` | Live Dialogue | `boolean` | `true` | — | Inject Present NPC Sentiments Into Player Dialogue |
| `include_in_rechat` | Live Dialogue | `boolean` | `true` | — | Inject Sentiments Into NPC Rechat |
| `include_in_bored` | Live Dialogue | `boolean` | `true` | — | Inject Sentiments Into Bored Turns |
| `include_in_event_and_companion` | Live Dialogue | `boolean` | `true` | — | Inject Into Event, Companion, And Plugin Turns |
| `include_player_in_unprompted_and_rechat` | Live Dialogue | `boolean` | `true` | — | Include Player Sentiment In Rechat And Unprompted Turns |
| `nearby_only_in_dialogue` | Live Dialogue | `boolean` | `true` | — | Only Present Actors In Live Dialogue |
| `include_npc_sentiments` | NPC Sentiments | `boolean` | `true` | — | Include NPC-To-NPC Sentiments |
| `max_npc_targets` | NPC Sentiments | `integer` | `4` | `0..8` | Max NPC Targets Per Prompt |
| `min_npc_feeling` | NPC Sentiments | `integer` | `25` | `15..80` | Minimum NPC Feeling Strength |
| `evolve_npc_sentiments` | NPC Sentiment Evolution | `boolean` | `true` | — | Evolve NPC-To-NPC Sentiments |
| `evolve_unseeded_npc_pairs` | NPC Sentiment Evolution | `boolean` | `true` | — | Learn New Unseeded NPC Pairs |
| `evolve_from_reflections` | NPC Sentiment Evolution | `boolean` | `true` | — | Learn From BGL Thoughts & Diaries |
| `max_pairs_per_run` | NPC Sentiment Evolution | `integer` | `6` | `1..20` | Max NPC Pairs Per Worker Run |
| `max_evaluations_per_pair` | NPC Sentiment Evolution | `integer` | `5` | `1..20` | Max Evaluations Per Pair Per Pass |

## Install
1. Download `Chim4BglSentimentsBridge-v0.3.4.zip` from [GitHub Releases](https://github.com/Francisco-boop-001/CHIM-BglSentimentsBridge/releases/latest) (GitHub's autogenerated `Source code` archives are not installers).
2. Install as a regular mod in MO2 or Vortex. There is no `.esp` to enable.
3. Launch Skyrim with CHIM 4 so `chim.dll` syncs `Data/CHIM/Plugins/bgl-sentiments-bridge/` to the server.
4. Open CHIM 4's **Server Plugins** UI and enable **BGL Sentiments Bridge**. CHIM's Server Plugins list is the completion check; MO2's checkbox is not.

For optional local dev linking on WSL (instead of mod-folder sync), run as `www-data` (never `root`):
```bash
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php link /home/dwemer/chim-plugins/bgl-sentiments-bridge
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php rebuild
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php list
```

## Verification and limits
- **v0.3.4 worker deadlock & starvation fix (as `www-data`, read-only DB checks):**
  - Added bounded pagination (`collectActionablePage()`, up to `MAX_SCAN_PAGES = 20`) inside `NpcSentimentEvolutionWorker::runPair()` so pairs with `>= 40` non-matching historical diaries (or `>= 300` unrelated events) advance past empty batches using strict `(gamets, gametm, id)` cursor progress without skipping unsettled target dialogue chains (`NpcPairSources::items()` now exposes optional `&$waited`) or writing empty zero-interaction snapshots.
  - Updated `NpcSentimentEvolutionWorker::run()` via `dispatchPairs()` to gate `$maxPairsPerRun` and `WorkerLimits::reached()` on completed/failed units (`unitsDone + unitsFailed`) rather than no-op skips, bounded by `max($maxPairsPerRun * 3, 20)` scans per tick, while preserving `WorkerUnit::tryLock(SentimentWorker::NAME, $sourceId)` / `unlock()`, `bsb_evaluated`, `mp_applied_ids`/`mp_applied_deltas`, and `plugin.mind-poisoning.*` filtering.
  - `php -l` on all 3 PHP files: zero syntax errors; `bin/plugins.php pack`: exit `0`, `"warnings": []`, `files: 6`.
  - `test-bgl-sentiments-bridge.php`: **30 passed, 0 failed** (covers `v0.3.3` `bgl.conversation`, Bug 1 `DIARY_BATCH`/`EVENT_BATCH` pagination on unseeded and MP-only seeds, unsettled chain stop, non-advancing cursor guard, Bug 2 starvation/failure/scan-cap/`stopRequested`/`ModelDeferred`, and live read-only dry-runs on `169→7` and `169→10`).
  - `test_v031_coexistence.php`: **7 passed, 0 failed**.
  - Observed live `worker-supervisor.php` tick naturally after `PluginManager` refreshed the linked `dev` folder (`0.3.4`): `7→10` (`#3799`, `ev=1889`), `7→169` (`#3797`, `ev=1880`), `10→7` (`#3798`, `ev=1880`), and `169→7` (`#3801`, `ev=1889`, `di=3527`) all advanced with `bsb_evaluated=true`, zero `core_worker_unit` failures, and no PHP errors. `169→10` (`#3782`, MP-only seed) genuinely had zero actionable diaries or direct `169↔10` dialogue (Twilla only `present`), so the worker returned `null` without writing an empty snapshot.
- **v0.3.3 `bgl.conversation` participant parsing:**
  - Updated `NpcPairSources` and `NpcSentimentEvolutionWorker` to handle `bgl.conversation` rows where both participants carry `role='speaker'`, expanding per-speaker lines from `core_bgl_conversation.lines` (verified by `test-bgl-sentiments-bridge.php` checks for `196→139` and `139→196`).
- **v0.3.2 polish (as `dwemer`, read-only):**
  - Added `assets/cover.png` (`960×540`, `16:9`, 919,803 bytes, declared via `"image": "assets/cover.png"` in `plugin.json`) and synced inner `README.md` release link (`v0.3.1` → `v0.3.2`). Zero PHP logic changes from `v0.3.1`.
  - `php -l` on all 3 PHP files, `bin/plugins.php pack` (`"warnings": []`, `files: 6`), and coexistence unit check (`7/7 passed`).
- **v0.3.1 static & unit checks (as `www-data`):**
  - `php -l` on all 3 PHP files: zero syntax errors.
  - `bin/plugins.php pack /home/dwemer/chim-plugins/bgl-sentiments-bridge`: exit `0`, `"warnings": []`.
  - `diff -rq` `/home/dwemer/chim-plugins/bgl-sentiments-bridge` vs `/mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge`: `exit 0` (byte-for-byte identical).
  - Offline unit harness (`test_v031.php`): verifies `plugin.mind-poisoning.*` events are skipped (including `plugin.mind-poisoning.solo_reflection`), `state.bsb_evaluated` & `mp_applied_ids`/`mp_applied_deltas` preservation, and shared `SentimentWorker::NAME` lock behavior alongside all `v0.3.0` unit assertions.
- **v0.3.0 static, unit, and live worker checks (as `www-data`):**
  - `php -l` on all 3 PHP files (`BglSentimentsBridgePlugin.php`, `NpcPairSources.php`, `NpcSentimentEvolutionWorker.php`): zero syntax errors.
  - `bin/plugins.php pack /home/dwemer/chim-plugins/bgl-sentiments-bridge`: exit `0`, `"warnings": []`.
  - `diff -rq` `/home/dwemer/chim-plugins/bgl-sentiments-bridge` vs `/mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge`: `exit 0` (byte-for-byte identical).
  - Offline unit harness (`test_v030.php`): **36 passed, 0 failed** (dialogue chains `7→10` & `10→7`, `bgl.conversation` context, title-stopword whole-word matcher, `bgl.thought`/diary reflections & `evolve_from_reflections=false`, `SETTLE_SECONDS=30` & non-blocking unrelated chains, `combat_start` & trade/gold `items_transferred`, instant `idle/disabled` deselectability for both `evolve_npc_sentiments=false` and `enabled=false`, and signed 32-bit `lockId()`).
  - Live `PluginHost::shared()` harness (`test_v022.php`): **18 passed, 0 failed**.
  - Verified manual DB backup (`20261228T115938Z-manual-12335e72`, 52.9 MB) before live worker execution.
  - Live worker registered as `bgl-sentiments-bridge:npc-sentiments` and evolved **6 directed NPC→NPC pairs** with **0 failures** (`core_worker_unit` empty, 7 requests spent out of 200/hr budget, `units_pending: 0` afterward):
    - Twilla Thistlewink → Bruce Wayne (`cursor_event_id = 348`, `evaluations = 1`): `resentment 90, contempt 85, distrust 71, hate 54` (`Nemesis`, `Bitter Enemy`).
    - Bruce Wayne → Twilla Thistlewink (`cursor_event_id = 348`, `evaluations = 1`): `affection 95, love 89, desire 86, loyalty 86, trust 81, fear 43` (`Deep Romantic Attachment`, `Beloved`).
    - Aela the Huntress → Uthgerd the Unbroken (`cursor_event_id = 261`, `cursor_diary_id = 3507`, `evaluations = 1`).
    - Uthgerd the Unbroken → Hulda (`cursor_event_id = 265`, `cursor_diary_id = 3518`, `evaluations = 2`, `Shared Intimacy`).
    - Legate Rikke → General Tullius (`cursor_event_id = 259`, `cursor_diary_id = 3516`, `evaluations = 1`, `Colleague`, `Professional`).
    - Lidia Sobieska → Kyo (`cursor_event_id = 262`, `cursor_diary_id = 3517`, `evaluations = 1`).
  - Live deselectability toggle verified: `evolve_npc_sentiments=false` → `--check` returns `units_pending: 0` (exit `0`), restored to `true`.
- **Not yet verified:** in-game LLM dialogue reacting to the newly evolved NPC→NPC values, unseeded-pair creation in live play, and MO2/`chim.dll` sync.
