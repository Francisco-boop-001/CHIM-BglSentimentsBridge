# BGL Sentiments Bridge

*Because neither Background Life nor live dialogue should forget how an NPC actually feels.*

**CHIM 4 Plugin API `1.0.0` · v0.2.0 · Pure PHP, no ESP, no Papyrus.**

CHIM 4 tracks 17 dimensions of feelings during live dialogue, group willingness, and dynamic biography updates. Stock CHIM 4 core only injects NPC-to-player sentiments on `TurnKind::PLAYER`, and never injects NPC-to-NPC sentiments or feelings on `rechat`, `bored`, `event_comment`, `companion`, `plugin_turn`, or Background Life. This plugin bridges that gap without patching `/opt/chim` core PHP.

## What it does
- **Player dialogue (`player`):** adds a `<sentiments_bridge>` section via `dialogue.context.sections` containing **NPC-to-NPC sentiments only** for present non-creature actors (plus the guidance line). Never duplicates core's NPC-to-player sentiment block. Returns the payload unchanged when no present NPC meets threshold.
- **NPC Rechat (`rechat`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties, prioritizing the active speaker first.
- **Bored, event, companion, and plugin turns (`bored`, `event_comment`, `companion`, `plugin_turn`):** adds `<sentiments_bridge>` with NPC-to-player sentiment (when enabled) plus present NPC-to-NPC ties when `nearbyActors`/`party` data is provided (on `companion` turns with empty sections, injects NPC-to-player only when `nearby_only_in_dialogue` is enabled).
- **Background Life thoughts (`bgl_thought`):** adds a `<bgl_sentiments>` section carrying the NPC's live player sentiment block (`SentimentManager::promptBlock()`) plus its strongest non-neutral NPC-to-NPC ties (`NpcSentimentDAO::latestTowardNpcs()`).
- **Background Life conversations (`bgl_conversation`):** captures turn metadata on `dialogue.context.sections` and consumes it on `dialogue.prompt.messages` (strictly scoped to `bgl_conversation`, so foreground private thoughts are never wiped), reads the partner's name from the `# <Name>` user message, puts the NPC's feelings toward that partner first, and splices one `system` note before the final message.
- **Live fade reading:** computes live vector and labels from `state['anchor']` via `SentimentEngine::vectorAt()` and `SentimentEngine::labelsAt()` at `max($gamets, $row['cursor_gamets'])`, falling back to stored top-level `vector`/`labels` only when `state['anchor']` is absent.
- **Present-actor filtering & lean prompts:** on live dialogue turns with `nearby_only_in_dialogue` enabled (default `true`), filters NPC-to-NPC rows to non-creature actors present in speaker / `nearbyActors` / `party`. Caps output at 6 lines total, up to 5 feelings and 3 labels per NPC, and omits raw database IDs.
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
1. Download `Chim4BglSentimentsBridge-v0.2.0.zip` from [GitHub Releases](https://github.com/Francisco-boop-001/CHIM-BglSentimentsBridge/releases/latest) (GitHub's autogenerated `Source code` archives are not installers).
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
- **v0.2.0 static & read-only DB checks (as `www-data`):**
  - `php -l` on `src/BglSentimentsBridgePlugin.php`: zero syntax errors.
  - `bin/plugins.php pack`: valid manifest, schema, hooks, and Title Case labels with zero warnings.
  - Offline PHP test harness against `/opt/chim/vendor/autoload.php` and live read-only playthrough `57864f76-3dfc-4de7-a73e-6f45aa0609c0`: **62 passed, 0 failed** (covering hook registration & excluded turn kinds, `PLAYER` NPC-only injection without duplicating Hawke, `RECHAT` speaker priority, `BORED` present-actor filtering vs `nearby_only_in_dialogue = false`, neutral/empty `PLAYER` no-op, `COMPANION`/`EVENT_COMMENT`/`PLUGIN_TURN` + setting toggles, `state['anchor']` live fade vs stale top-level vector, `BGL_THOUGHT`/`BGL_CONVERSATION` regression, `PromptManager::pluginSectionsText`, and global disable).
  - Live DB read timings: `PLAYER` 28.46 ms, `RECHAT` 17.19 ms, `BORED` 16.51 ms (under the 50 ms slow-handler threshold).
- **Note on feeling cap:** `MAX_FEELINGS_PER_NPC` is capped at 5 per NPC target to keep prompts lean; for pairs with more than 5 dimensions above threshold (e.g., Bruce Wayne → Twilla Thistlewink has 10 feelings ≥ 25), the top 5 strongest are injected.
- **Not yet verified:** linking/enabling in `/opt/chim`, live MO2/`chim.dll` sync, and end-to-end in-game LLM dialogue behavior remain unverified until the plugin is linked and tested in game.
