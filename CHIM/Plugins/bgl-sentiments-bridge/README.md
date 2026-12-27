# BGL Sentiments Bridge (CHIM 4 Plugin API 1.0.0)

Injects an NPC's live CHIM 4 17-dimension Sentiments (NPC-to-player and strongest non-neutral NPC-to-NPC ties) into Background Life thought and conversation prompts without patching any core file in `/opt/chim`.

## Why It Exists
In CHIM 4.0.1 Beta, `SentimentManager::promptBlock()` feeds live dialogue, group willingness, and dynamic biography updates, while Background Life only queries `target_kind = 'npc'` as a boolean acquaintance check (`BglDAO`). This plugin hooks:
- `Hooks::DIALOGUE_CONTEXT_SECTIONS` (`turnKinds: [TurnKind::BGL_THOUGHT, TurnKind::BGL_CONVERSATION]`)
- `Hooks::DIALOGUE_PROMPT_MESSAGES` (`turnKinds: [TurnKind::BGL_CONVERSATION]`)

For `BGL_THOUGHT`, lines are emitted as the `<bgl_sentiments>` plugin section via `withPluginSection()`. For `BGL_CONVERSATION`, metadata is captured in `dialogue.context.sections` and consumed in `dialogue.prompt.messages` so the conversation partner (`$second`) can be parsed from `# <Name>` user messages and prioritized first among NPC-to-NPC lines, spliced as a single `system` note right before the final message (leaving system prompt and final JSON/scene instructions untouched).

## Settings (CHIM 4 UI → Server Plugins)
| Key | Type | Default | Range | Label |
| --- | --- | --- | --- | --- |
| `enabled` | `boolean` | `true` | — | Enable BGL Sentiments Bridge |
| `include_in_bgl_thought` | `boolean` | `true` | — | Inject Into BGL Thoughts |
| `include_in_bgl_conversation` | `boolean` | `true` | — | Inject Into BGL Conversations |
| `include_npc_sentiments` | `boolean` | `true` | — | Include NPC-To-NPC Sentiments |
| `max_npc_targets` | `integer` | `4` | `0..8` | Max NPC Targets Per Prompt |
| `min_npc_feeling` | `integer` | `25` | `15..80` | Minimum NPC Feeling Strength |

## Install
### MO2 / Vortex via CHIM 4 Server Plugins Catalog (Recommended)
1. Discover **CHIM-BglSentimentsBridge** in CHIM 4's **Server Plugins** browser (`chim4-plugin` catalog) or download `Chim4BglSentimentsBridge-v0.1.0.zip` from [GitHub Releases](https://github.com/Francisco-boop-001/CHIM-BglSentimentsBridge/releases/latest).
2. Install as a regular mod in MO2 or Vortex (no `.esp` plugin to enable; pure PHP server plugin).
3. Launch Skyrim with CHIM 4 — `chim.dll` automatically syncs `Data/CHIM/Plugins/bgl-sentiments-bridge/` to the CHIM 4 server.
4. Open CHIM 4's **Server Plugins** UI and enable **BGL Sentiments Bridge**.

### Validation (Read-Only)
```bash
php -l /mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge/src/BglSentimentsBridgePlugin.php
php /opt/chim/bin/plugins.php pack /mnt/k/SkyrimSafeWorkspace/tools/chim4-plugins/bgl-sentiments-bridge
```

### Manual / Dev Link (WSL — Optional, Requires Explicit User Consent)
If linking the server plugin directly for local development instead of relying on mod-folder sync, run as `www-data` (never `root`):
```bash
php /opt/chim/bin/plugins.php link /home/dwemer/chim-plugins/bgl-sentiments-bridge
php /opt/chim/bin/plugins.php enable bgl-sentiments-bridge
php /opt/chim/bin/plugins.php list
```
