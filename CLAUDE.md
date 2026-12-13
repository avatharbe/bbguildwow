# bbGuild WoW - Extension Analysis

## Overview

**bbguildwow** is the World of Warcraft game plugin for **bbGuild** (phpBB 3.3+ guild management). It's the plugin among the bbGuild family that goes beyond static game data — it talks to Blizzard's Battle.net API directly for guild roster sync, character profiles/equipment/portraits, achievements, and (as of #10) the guild activity feed.

- **Author:** Andreas Vandenberghe (Sajaki)
- **Version:** 2.2.0-rc1 (requires bbGuild core >= 2.2.0-rc1 — see `ext::BBGUILDWOW_VERSION`, `ext::MIN_BBGUILD_VERSION`)
- **License:** GPL-2.0-only
- **Repository:** https://github.com/avatharbe/bbguildwow

## Project Status

**2.2.0-rc1 released 2026-12-13**, tagged `v2.2.0-rc1`, GitHub Release published. Ships alongside bbGuild core 2.2.0-rc1. See [bbguild/CLAUDE.md](https://github.com/avatharbe/bbguild/blob/main/CLAUDE.md)'s roadmap section for the full family-wide 2.2.0/2.3.0 plan.

Recently shipped, 2.2.0-rc1 (2026-12-13):
- **#368** — Main character WoW details: class colour, achievement points, average item level on the hover card, and character render as forum avatar — all tied to the member's main character.
- **#368** — Character hover card: hovering a character name shows gear, stats and class info loaded from a dedicated endpoint; gear links use bbTips when installed.
- **#368** — Forum avatar follows main character: the portrait updates automatically and never overwrites a manually-chosen avatar.
- **#55** — ACP version check now reads `contrib/bbguildwow.json` from this repository.
- Unused image cleanup: removed Fireworks working copies and a stale JPG race image.

Post-rc1 fixes (2026-12-14):
- **#59** — OOM in batch API sync: batch spec/portrait/equipment/achievement sync accumulated decoded JSON arrays across 60+ characters in one PHP request, climbing from 20 MB to 128 MB. Fixed by `unset($response, $data)` in all four `sync_one_*` methods after extracting needed fields, plus `unset($response)` after `json_decode` in `_authenticatedRequest()`. Added 2 MB response size guard as safety net. Also added `.catch()` to auto-sync JS promise chains so the sync button re-enables when auto-sync fails.
- **#60** — Avatar propagation on claim: claiming a character did not set the forum avatar. Five compounding issues: (1) no `character_claim` event subscriber — added `on_claim` in `main_character_listener` calling `apply_avatar()` with `replace_own=false`; (2) `apply_avatar()` preferred the full-body render over the square portrait — swapped preference; (3) `character_avatar_driver::get_config_name()` returned the full PHP class name so phpBB never enabled the driver — overridden to return `bbguildwow_character`; (4) no `allow_avatar_bbguildwow_character` config entry — added via migration `v220/enable_avatar_driver`; (5) `get_data()` returned a bare relative path without the web root prefix — now prepends `path_helper->get_web_root_path()`.

Previously shipped, 2.1.1 (2026-09-22):
- **#387** — `bb_news.news_source_key` widened; Battle.net activity type strings like `CHARACTER_ACHIEVEMENT` were overflowing the original `VARCHAR(64)` dedup key, breaking guild sync with a "Data too long for column" error.
- Equipment sync no longer polls forever when Battle.net 404s a character — `sync_one_equipment()` now marks it unavailable like its `sync_one_specs()`/`sync_one_portrait()` siblings already did.
- Sync progress loops (achievements + roster/specs/portraits/equipment panels) no longer poll forever with no progress — stall detection replaced an exact-value comparison (unreliable, since Battle.net's own achievement totals can tick up mid-sync) with an absolute attempt cap.
- Fixed duplicate sync-progress rows from the ACP guild-edit page's two independent trigger paths (auto-sync-on-load + manual button click) racing into the same `startPhase()`/`runBatchPhase()` chain.

Previously shipped, 2.1.0 (2026-09-12):
- **#361/#362** — bbGuild core's per-character `character_sync` cron + `sync/character_sync_handler.php` implementing its `character_sync_interface`, delegating to `wow_api::sync_character()`.
- **#11** — Scheduled guild roster sync via phpBB cron (`cron/task/sync_guild.php`).
- **#10** — Guild activity feed sync (Battle.net Guild Activity API → `bb_news`).
- **#363** — Gear tooltips via bbTips, with captured enchant/gem/bonus IDs.
- Docs site (MkDocs + GitHub Pages, `contrib/` consolidated as the source) + community health files (CoC, security policy, contributing guide, templates), matching core.

## Architecture

See **`contrib/ARCHITECTURE.md`** for the full game-plugin contract (how bbGuild core discovers this plugin via tagged services) and **`contrib/BATTLENET_API.md`** for Battle.net API details — note the latter's core Guild/Character/Realm/Achievement sections describe the **older Community API shape** (fields=, `side: 0/1`) and haven't been reconciled with the actual OAuth 2.0 / Game Data API implementation in `api/battlenet_resource.php`; only the Guild Activity section added alongside this file reflects the current API generation. Worth a full pass if anyone relies on that doc for the older endpoints.

### Directory Structure

```
bbguildwow/
├── acp/                 # ACP modules: Battle.net API dashboard, achievement admin
├── api/                 # Battle.net API SDK (battlenet_resource base + guild/character/realm/achievement resources)
├── controller/          # AJAX sync controllers (roster/specs/portraits/equipment, achievements) + asset serving
├── cron/task/           # Scheduled sync: sync_guild.php (roster + activity feed, #11/#10)
├── event/               # phpBB event listener (player-detail display, config page, etc.)
├── game/                # wow_provider (game_provider_interface), wow_installer, wow_api (game_api_interface)
├── migrations/          # v200/release_2_0_0.php + v210/release_2_1_0.php (squashed, #383) + v211/ (2.1.1: bb_news.news_source_key widen, #387) + v220/ (2.2.0: enable avatar driver config) — each writes its milestone's full end state directly
├── model/                # Achievement model
├── portal/modules/      # Portal blocks: achievements, guild_news (activity feed display)
├── styles/               # Templates, CSS
├── sync/                 # character_sync_handler.php — bbguild core's per-character cron contract (#362)
├── language/             # en, fr, de, it, nl, es_x_tu, pl
├── contrib/              # ARCHITECTURE.md, BATTLENET_API.md, FAQ.md, INSTALL.md, CHANGELOG.md — published as a docs site
├── docs/                 # docs/superpowers/ only — internal design-history plans/specs, not user-facing
└── tests/                # api/, cron/, game/, config/, system/, integration/ (functional, needs real DB), functional/
```

### Database Tables

Own tables (`bb_guild_wow`, achievement tables `bb_achievement*`, `bb_criteria_track`, `bb_relations_table`, `bb_player_equipment`, `bb_player_item_stat`) plus columns added to bbGuild core's shared tables via cross-extension `depends_on` migrations — notably `bb_news.news_source`/`news_source_key` (#10) for distinguishing API-sourced activity-feed entries from manual posts and deduplicating repeated cron fetches.

### Cron

`cron\task\sync_guild` (config-gated, `bbguild_wow_sync_enabled`/`_sync_interval`, ACP toggle on the Battle.net API page) syncs every WoW guild's roster and activity feed on a schedule, independently of each other and independently per guild (one guild's/one concern's failure doesn't block the rest). Character-profile refresh (ilvl/spec) is deliberately **not** part of this cron — that's bbGuild core's separate per-character `character_sync` cron via `sync/character_sync_handler.php`, to avoid double-syncing the same data on two schedules.

## Requirements

- phpBB >= 3.3.0
- PHP >= 8.1.0
- PHP cURL extension
- bbGuild core (`avathar/bbguild`) >= 2.0.0, installed and enabled

## Testing

Unit-style tests (mocked phpBB classes) run via the shared local harness at `~/.local/share/phpbb-ext-test-harness` — point its `phpunit.xml` at this extension's `tests/` dir (excluding `tests/integration` and `tests/functional`, which need a real DB / full phpBB checkout — CI only). As of 2026-09-12: 168 unit tests passing.

## Completed Fixes (recent)

See `contrib/CHANGELOG.md` for the full history. Highlights from the 2.2.0 line:
- **#59** — OOM in batch API sync (`a19e30d`): decoded JSON responses accumulated across 60+ `sync_one_*` calls within a single PHP request. Fixed by `unset($response, $data)` in all four methods + `unset($response)` after `json_decode` in `_authenticatedRequest()`. Added 2 MB response size guard and JS `.catch()` for auto-sync error recovery.
- **#60** — Avatar propagation on claim (`a19e30d`): five compounding issues — missing `character_claim` event subscriber, render preferred over portrait, avatar driver not enabled in phpBB config, missing `get_config_name()` override, bare relative path in `get_data()`.

Highlights from the 2.1.0 line:
- **#10** — Guild activity feed sync; dedup via a structural hash of the raw activity entry (not the derived display text), so it's correct independent of whether the Battle.net response's exact type-string/field mapping is fully understood.
- **#11** — Scheduled roster sync cron, reusing the existing AJAX sync path's `wow_api` methods rather than duplicating orchestration logic.
- **#35** — Roster sync never deactivated characters who left the guild (`player_status` only ever set on insert).
- **#37** — Hardcoded English strings across `wow_api`/`achievement`/AJAX controllers replaced with phpBB language keys + `LANG_FALLBACK` for unit-test callers that construct classes directly (no DI container).
- **#32** — Multibyte guild/character names (e.g. "Bête Noire") 404'd on Battle.net sync; request URLs now percent-encode each path segment.
