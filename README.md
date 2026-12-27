# CHIM-BglSentimentsBridge (`bgl-sentiments-bridge`, v0.1.0)

Pure-PHP **CHIM 4 Plugin API `1.0.0`** plugin that injects an NPC's live CHIM 4 17-dimension Sentiments (NPC-to-player and strongest non-neutral NPC-to-NPC ties) directly into Background Life (`BGL_THOUGHT` and `BGL_CONVERSATION`) prompts.

- Zero edits to `/opt/chim` core PHP.
- No `.esp` plugin and no Papyrus scripts required.
- Automatically synced to the CHIM 4 server by `chim.dll` when installed as a mod in MO2/Vortex.

## Features
- **Background Life Thoughts (`TurnKind::BGL_THOUGHT`):** Injects a `<bgl_sentiments>` plugin section containing the NPC's player sentiment block (`SentimentManager::promptBlock()`) plus top non-neutral NPC-to-NPC sentiment lines (`NpcSentimentDAO::latestTowardNpcs()`).
- **Background Life Conversations (`TurnKind::BGL_CONVERSATION`):** Captures turn metadata in `dialogue.context.sections` and consumes it in `dialogue.prompt.messages`, parsing the conversation partner (`$second`) from `# <Name>` user messages and prioritizing `$first -> $second` first among NPC-to-NPC lines. Splices a single `system` note right before the final message, leaving the system prompt and final scene/JSON instructions untouched.
- **Lean & Safe:**
  - Caps output at ≤ 6 lines total; omits raw database IDs.
  - Filters out low-signal baseline rows via `min_npc_feeling` (default `25`).
  - Injects nothing when an NPC has no sentiments above threshold or when disabled.
  - Wraps CHIM 4 internal Sentiment reader calls in `class_exists()` and `try / catch (Throwable)` so an upstream refactor or error never disrupts Background Life.

## Requirements
- **CHIM 4.0.1 Beta** (or any CHIM 4 build supporting Plugin API `^1.0.0` and `TurnKind::BGL_THOUGHT` / `TurnKind::BGL_CONVERSATION`)

## Installation
### Mod Organizer 2 / Vortex via CHIM 4 Server Plugins Catalog (Recommended)
1. Open CHIM 4's **Server Plugins** web interface and find **CHIM-BglSentimentsBridge** (or download `Chim4BglSentimentsBridge-v0.1.0.zip` from [GitHub Releases](https://github.com/Francisco-boop-001/CHIM-BglSentimentsBridge/releases/latest)).
2. Install the zip as a regular mod in MO2 or Vortex (no `.esp` to enable).
3. Launch Skyrim with CHIM 4 — `chim.dll` automatically syncs `Data/CHIM/Plugins/bgl-sentiments-bridge/` to the CHIM 4 server.
4. Enable **BGL Sentiments Bridge** in CHIM 4's **Server Plugins** UI.

### Manual / Dev Link (WSL — Optional)
For local server-side testing without mod-folder sync, run as `www-data` (never `root`):
```bash
php /opt/chim/bin/plugins.php link <path-to-bgl-sentiments-bridge>
php /opt/chim/bin/plugins.php enable bgl-sentiments-bridge
php /opt/chim/bin/plugins.php list
```

## Settings (CHIM 4 UI → Server Plugins)
| Key | Type | Default | Range | Label |
| --- | --- | --- | --- | --- |
| `enabled` | `boolean` | `true` | — | Enable BGL Sentiments Bridge |
| `include_in_bgl_thought` | `boolean` | `true` | — | Inject Into BGL Thoughts |
| `include_in_bgl_conversation` | `boolean` | `true` | — | Inject Into BGL Conversations |
| `include_npc_sentiments` | `boolean` | `true` | — | Include NPC-To-NPC Sentiments |
| `max_npc_targets` | `integer` | `4` | `0..8` | Max NPC Targets Per Prompt |
| `min_npc_feeling` | `integer` | `25` | `15..80` | Minimum NPC Feeling Strength |

## Package Layout
```text
CHIM/Plugins/bgl-sentiments-bridge/
├── plugin.json
├── README.md
└── src/
    └── BglSentimentsBridgePlugin.php
LICENSE
README.md
SHA256SUMS.txt
```

## Verification (`v0.1.0`)
- `php -l src/BglSentimentsBridgePlugin.php`: zero syntax errors.
- `php /opt/chim/bin/plugins.php pack CHIM/Plugins/bgl-sentiments-bridge`: exit `0`, `"warnings": []`, `folder_hash`: `e1fc26cdd7757513a55898be0ea6939824541e53bdc2ba481febd90b5f48de90`.
- Live CHIM 4 `DialogueTurnHooks` integration tests against active playthrough snapshots (wrapped in an unconditionally rolled-back transaction): **53 passed, 0 failed**, zero `PluginFailures` (covering `BGL_THOUGHT`, `BGL_CONVERSATION` partner prioritization including a 5th-ranked target, threshold filtering, empty NPC noop, disabled toggles, and prompt preservation).

## License
MIT — see [LICENSE](LICENSE).
