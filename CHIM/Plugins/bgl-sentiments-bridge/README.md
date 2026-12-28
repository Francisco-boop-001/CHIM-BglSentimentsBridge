# BGL Sentiments Bridge

*Because neither Background Life nor live dialogue should forget how an NPC actually feels.*

**CHIM 4 Plugin API `1.0.0` · v0.2.2 · Pure PHP, no ESP, no Papyrus.**

CHIM 4 tracks 17 dimensions of feelings during live dialogue, group willingness, and dynamic biography updates. Stock CHIM 4 core only injects NPC-to-player sentiments on `TurnKind::PLAYER`, and never injects NPC-to-NPC sentiments or feelings on `rechat`, `bored`, `event_comment`, `companion`, `plugin_turn`, or Background Life. This plugin bridges that gap without patching `/opt/chim` core PHP.

## What it does
- **Player dialogue (`player`):** adds a `<sentiments_bridge>` section via `dialogue.context.sections` containing **NPC-to-NPC sentiments only** on normal `standard` turns (never duplicating core's NPC-to-player block). On `continue`, observation, and book turns — where CHIM 4 core skips NPC-to-player sentiment (`$bookContext === null && $observation === null`) — queries `core_dialogue_request` by `chain_id` (fail-safe to `false`) and re-injects NPC-to-player sentiment when `include_player_in_unprompted_and_rechat` is enabled. Returns the payload unchanged when neither applies.
- **NPC Rechat (`rechat`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties, prioritizing the active speaker first.
- **Bored, event, companion, and plugin turns (`bored`, `event_comment`, `companion`, `plugin_turn`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties when `nearbyActors`/`party` data is provided (on `companion` turns with empty sections, injects NPC-to-player only when `nearby_only_in_dialogue` is enabled).
- **Background Life thoughts (`bgl_thought`):** adds a `<bgl_sentiments>` section carrying the NPC's live player sentiment block (`SentimentManager::promptBlock()`) plus its strongest non-neutral NPC-to-NPC ties (`NpcSentimentDAO::latestTowardNpcs()`).
- **Background Life conversations (`bgl_conversation`):** captures turn metadata on `dialogue.context.sections` and consumes it on `dialogue.prompt.messages` (strictly scoped to `bgl_conversation`, so foreground private thoughts are never wiped), reads the partner's name from the `# <Name>` user message, puts the NPC's feelings toward that partner first, and splices one `system` note before the final message.
- **Live fade reading:** computes live vector and labels from `state['anchor']` via `SentimentEngine::vectorAt()` and `SentimentEngine::labelsAt()` at `max($gamets, $row['cursor_gamets'])`, falling back to stored top-level `vector`/`labels` only when `state['anchor']` is absent.
- **Present-actor filtering & lean prompts:** on live dialogue turns with `nearby_only_in_dialogue` enabled (default `true`), filters NPC-to-NPC rows to non-creature actors present in speaker / `nearbyActors` / `party`. Caps output at 6 lines total, prioritizes high-salience relationship labels (romantic, hostile, betrayal, rivalry) then strength (up to 6 labels per NPC), honors CHIM 4's `sentiments.prompt_feelings` setting (up to 17, fallback 8), and omits raw database IDs.
- **Explicit `TurnKind` opt-in & exclusions:** registers `dialogue.context.sections` explicitly for `player`, `rechat`, `bored`, `event_comment`, `companion`, `plugin_turn`, `bgl_thought`, and `bgl_conversation`. Skips `narrator`, `director`, `bark`, `greeting`, `quest_comment`, `memory_summary`, and `profile_update`.
- **Fails quiet:** guards direct calls to CHIM 4's Sentiment classes with `class_exists()` and `try / catch (Throwable)` so an upstream refactor never breaks dialogue or disables the plugin.

## What it does not do
- It does not edit `/opt/chim` core PHP, add an ESP/ESL, or ship Papyrus scripts.
- It does not modify, decay, seed, or recalculate sentiment rows.
- It supplies context, not mind control. A language model may still choose how heavily to lean on those feelings — or ignore them entirely when busy being a model.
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

## Install
1. Download `Chim4BglSentimentsBridge-v0.2.2.zip` from [GitHub Releases](https://github.com/Francisco-boop-001/CHIM-BglSentimentsBridge/releases/latest) (GitHub's autogenerated `Source code` archives are not installers).
2. Install as a regular mod in MO2 or Vortex (`Data/CHIM/Plugins/bgl-sentiments-bridge/`). There is no `.esp` to enable.
3. Launch Skyrim with CHIM 4 so `chim.dll` syncs the plugin to the server.
4. Open CHIM 4's **Server Plugins** UI and enable **BGL Sentiments Bridge**. CHIM's Server Plugins list is the completion check; MO2's checkbox is not.

For optional local dev linking on WSL (instead of mod-folder sync), run as `www-data` (never `root`):
```bash
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php link /mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php enable bgl-sentiments-bridge
wsl -d DwemerAI4Skyrim3 -u www-data --exec /usr/bin/php /opt/chim/bin/plugins.php list
```

## Verification and limits
- **v0.2.2 static & live `PluginHost::shared()` checks (as `www-data`, read-only DB):**
  - `php -l` on `/home/dwemer/chim-plugins/bgl-sentiments-bridge/src/BglSentimentsBridgePlugin.php`: zero syntax errors.
  - `bin/plugins.php pack /home/dwemer/chim-plugins/bgl-sentiments-bridge`: valid manifest, schema, hooks, and Title Case labels with zero warnings.
  - `diff -rq` `/home/dwemer/chim-plugins/bgl-sentiments-bridge` vs `/mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge`: `exit 0` (byte-for-byte identical).
  - Live `PluginHost::shared()` harness (`test_v022.php`): **18 passed, 0 failed** — `continue` request `#13` injects both Twilla→Hawke (`Deeply in Love (Lover)`, `Shared Intimacy`) and Twilla→Bruce (`Nemesis`, `Bitter Enemy`), warm latency `15.98 ms` (cold first call `55.75 ms`); `standard` request `#7` omits `Hawke` (`11.27 ms`, zero duplication); solo `continue` `#13` still injects Twilla→Hawke; `evaluateCoreSkippedPlayerRow()` handles `null`, empty, JSON `'null'`, `'{}'`, `'[]'`, `continue`, observation, and book JSON; `include_player_in_unprompted_and_rechat = false` suppresses `Hawke` while keeping `Bruce`.
  - Regression harness (`test_v021.php`): **68 passed, 0 failed** (covering hook registration & excluded turn kinds, `PLAYER` NPC-only injection, salience-ordered labels preserving `Beloved (Lover)` / `Deep Romantic Attachment` on Bruce→Twilla and `Infatuation (Crush)` / `Romantic Interest (Lover)` / `Competitive Rival (Rival)` on Tullius→Rikke, honoring `sentiments.prompt_feelings = 10` to surface `fear 45/100` and `jealousy 35/100`, `RECHAT` speaker priority, `BORED` present-actor filtering, `COMPANION`/`EVENT_COMMENT`/`PLUGIN_TURN`, `state['anchor']` live fade, `BGL_THOUGHT`/`BGL_CONVERSATION`, and global disable).
- **Not yet verified:** in-game LLM dialogue behavior on `continue`/observation/book turns and MO2/`chim.dll` sync remain unverified until tested in game.
