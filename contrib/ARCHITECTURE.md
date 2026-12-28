# Architecture — bbGuild Game Plugin System

## Overview

bbGuild uses a **tagged service** pattern to discover game plugins. Each game is a separate phpBB extension that registers itself with bbGuild core via the Symfony dependency injection container. This document describes how the WoW plugin works and how to build your own.

## How Plugin Discovery Works

```
┌──────────────────────────────────────────┐
│            phpBB DI Container            │
│                                          │
│  ┌────────────────────────────────────┐  │
│  │          game_registry             │  │
│  │       (tagged_iterator)            │  │
│  │                                    │  │
│  │  ┌──────────────────────────────┐  │  │
│  │  │ wow_provider (retail)        │◄─┼──┼── avathar/bbguildwow
│  │  │ tag: bbguild.game_provider   │  │  │
│  │  │ game_id: 'wow'               │  │  │
│  │  └──────────────────────────────┘  │  │
│  │  ┌──────────────────────────────┐  │  │
│  │  │ wow_provider (forever)       │◄─┼──┼── avathar/bbguildwow
│  │  │ tag: bbguild.game_provider   │  │  │
│  │  │ game_id: 'wow_forever'       │  │  │
│  │  └──────────────────────────────┘  │  │
│  │  ┌──────────────────────────────┐  │  │
│  │  │ wow_provider (classic_era)   │◄─┼──┼── avathar/bbguildwow
│  │  │ tag: bbguild.game_provider   │  │  │
│  │  │ game_id: 'wow_classic_era'   │  │  │
│  │  └──────────────────────────────┘  │  │
│  │  ┌──────────────────────────────┐  │  │
│  │  │ wow_provider (classic_prog)  │◄─┼──┼── avathar/bbguildwow
│  │  │ tag: bbguild.game_provider   │  │  │
│  │  │ game_id: 'wow_classic_prog'  │  │  │
│  │  └──────────────────────────────┘  │  │
│  │  ┌──────────────────────────────┐  │  │
│  │  │ wow_provider (classic_ann)   │◄─┼──┼── avathar/bbguildwow
│  │  │ tag: bbguild.game_provider   │  │  │
│  │  │ game_id: 'wow_classic_ann'   │  │  │
│  │  └──────────────────────────────┘  │  │
│  └────────────────────────────────────┘  │
│                                          │
│           avathar/bbguild (core)         │
└──────────────────────────────────────────┘
```

1. Each game extension's `config/services.yml` tags its provider(s) with `bbguild.game_provider`
2. bbGuild core's `game_registry` receives all tagged providers via `!tagged_iterator`
3. The registry indexes providers by `get_game_id()` for O(1) lookup
4. Core code asks the registry for a provider when it needs game-specific behavior

A single extension can register **multiple providers** — the WoW plugin registers five (one per edition), each with its own `game_id`. The registry treats them as independent games.

## Plugin Contract

### Required: `game_provider_interface`

Every game plugin **must** implement this interface from `avathar\bbguild\model\games`:

```php
interface game_provider_interface
{
    public function get_game_id(): string;        // e.g. 'wow', 'wow_forever'
    public function get_game_name(): string;       // e.g. 'World of Warcraft'
    public function get_installer(): game_install_interface;
    public function get_boss_base_url(): string;   // sprintf format with %s
    public function get_zone_base_url(): string;   // sprintf format with %s
    public function get_images_path(): string;     // absolute path to images
    public function has_api(): bool;               // true if external API exists
    public function get_api(): ?game_api_interface;
    public function get_regions(): array;          // region_code => name
    public function get_api_locales(): array;      // region_code => [locales]
    public function get_armor_types(): array;      // armor_key => display name
}
```

### Optional: `specialization_provider_interface`

Implement this alongside `game_provider_interface` if your game has class specializations:

```php
interface specialization_provider_interface
{
    public function get_specializations(): array;  // class_id => [spec entries]
    public function get_spec_label(): string;      // e.g. 'Specialization'
}
```

The WoW plugin implements both: `wow_provider implements game_provider_interface, specialization_provider_interface`.

### Required: `game_install_interface`

The installer populates the database with game-specific factions, classes, races, and roles:

```php
interface game_install_interface
{
    public function install(array $table_names, string $game_id, string $game_name,
                           string $boss_base_url, string $zone_base_url, string $region): void;
    public function uninstall(array $table_names, string $game_id, string $game_name): void;
}
```

**Recommended:** Extend `abstract_game_install` instead of implementing the interface directly. It provides:
- Transaction management (begin/commit)
- Game record insertion/deletion
- Role installation (DPS/Healer/Tank) with 4-language translations
- Specialization installation (from the provider's `get_specializations()` catalog)
- Cache invalidation
- The `table(string $key)` helper for accessing table names

You only need to implement:
```php
abstract protected function install_factions();
abstract protected function install_classes();
abstract protected function install_races();
```

And optionally override:
```php
protected function has_api_support(): bool  // default: false
protected function install_roles()          // default: DPS/Healer/Tank
protected function install_specs(): void    // default: reads spec_catalog from provider
```

### Optional: `game_api_interface`

Only implement this if your game has an external API:

```php
interface game_api_interface
{
    public function fetch_guild_data(string $guild_name, string $realm, string $region, array $params);
    public function process_guild_data(array $raw_data, array $params): array;
    public function fetch_character_data(string $name, string $realm, string $region);
    public function get_player_armory_url(string $name, string $realm, string $region): string;
    public function get_player_portrait_url(array $player_data): string;
    public function sync_guild_members(array $member_data, int $guild_id, string $region, int $min_level): void;
    public function requires_api_key(): bool;
    public function save_guild_extension(int $guild_id, array $processed): void;
}
```

The WoW plugin's `wow_api` implements this interface. It acts as a slim adapter (~600 LOC) that keeps the 8-method contract surface and delegates internally to 5 focused service classes (`roster_sync`, `activity_sync`, `character_sync_service`, `equipment_parser`, `emblem_renderer`) — see [wow_api Delegation Architecture](#wow_api-delegation-architecture) below. All controllers, cron tasks and event listeners interact only with `wow_api`; the service classes are an internal concern.

### Optional: `character_sync_interface`

Implement this for per-character background sync via bbGuild core's `character_sync` cron:

```php
interface character_sync_interface
{
    public function get_game_id(): string;
    public function sync_character(array $player_row): bool;
}
```

Tag with `bbguild.character_sync`. The WoW plugin's `sync/character_sync_handler.php` implements this, delegating to `wow_api::sync_character()` which in turn delegates to `character_sync_service::sync_character()`.

### Optional: `player_detail_tab_interface`

Implement this to add tabs to the player detail page:

```php
interface player_detail_tab_interface
{
    public function get_tab_name(): string;
    public function get_tab_slug(): string;
    public function get_tab_order(): int;
    public function is_available(int $player_id, string $game_id): bool;
    public function render(int $player_id): ?string;
}
```

Tag with `bbguild.player_detail_tab`. The WoW plugin registers four tabs: PvP, Talents, Raid Progression, and Achievements.

## Tagged Service Summary

The WoW plugin uses these DI tags to integrate with bbGuild core and phpBB:

| Tag | Purpose | WoW Services |
|-----|---------|--------------|
| `bbguild.game_provider` | Game discovery — core's `game_registry` | 5 providers (one per edition) |
| `bbguild.character_sync` | Per-character background sync | `character_sync_handler` |
| `bbguild.player_detail_tab` | Tabs on the player detail page | pvp, talents, raid_progression, achievements |
| `bbguild.portal.module` | Portal page blocks | achievements, guild_news |
| `avatar.driver` | phpBB avatar driver | `character_avatar_driver` |
| `event.listener` | phpBB event subscribers | `listener`, `main_character_listener` |
| `cron.task` | phpBB scheduled tasks | `sync_guild` |

## WoW Plugin Structure

```
ext/avathar/bbguildwow/
├── composer.json                    # Package metadata
├── ext.php                          # Enablement guard: PHP ≥ 8.1, phpBB ≥ 3.3, bbGuild core ≥ 2.2.0-rc1
├── config/
│   ├── services.yml                 # DI config — 5 edition providers, API, controllers, etc.
│   ├── routing.yml                  # 15 routes — sync, achievements, assets, character cards
│   └── tables.yml                   # Table name parameters for DI injection
├── game/
│   ├── wow_provider.php             # game_provider_interface + specialization_provider_interface
│   ├── wow_installer.php            # Extends abstract_game_install (edition-aware)
│   ├── wow_api.php                  # game_api_interface — slim adapter delegating to service classes
│   ├── character_sync_service.php   # Batch + single-character sync (sync_one_*, sync_character)
│   ├── equipment_parser.php         # Item parsing + icon resolution (parse_equipped_item)
│   ├── activity_sync.php            # Guild activity feed sync (sync_guild_activity)
│   ├── roster_sync.php              # Guild roster + rank sync (sync_guild_members)
│   ├── emblem_renderer.php          # Guild crest GD rendering (create_emblem)
│   ├── character_metrics.php        # Shared achievement points + item level queries (#368)
│   └── class_colours.php            # Official WoW class colour hex codes
├── api/
│   ├── battlenet.php                # API factory — creates resource instances per API type
│   ├── battlenet_resource.php       # Abstract base — OAuth 2.0 auth, caching, HTTP requests
│   ├── battlenet_guild.php          # Guild: getGuild/getRoster/getAchievements/getActivity
│   ├── battlenet_character.php      # Character: profile/media/specs/equipment/stats/pvp/m+/achievements
│   ├── battlenet_realm.php          # Realm: getRealmStatus/getAllRealmStatus
│   ├── battlenet_achievement.php    # Achievement detail: getAchievementDetail
│   ├── battlenet_achievement_category.php  # Category index + detail
│   ├── battlenet_achievement_media.php     # Achievement icon URLs
│   ├── battlenet_static_data.php    # Playable classes/races, guild crest media, item media
│   └── battlenet_api_exception.php  # Catchable API exception (replaces trigger_error)
├── avatar/
│   └── character_avatar_driver.php  # phpBB avatar driver — sets forum avatar from character portrait
├── controller/
│   ├── portrait_controller.php      # ACP AJAX: roster/specs/portraits/equipment sync
│   ├── achievement_sync_controller.php  # ACP AJAX: categories/achievements/player-achievements sync
│   ├── achievement_controller.php   # Frontend AJAX: category list, achievement list/detail
│   ├── asset_controller.php         # Serves emblem/portrait/render images via public routes
│   ├── character_stats_controller.php   # AJAX: character stats for the stats panel
│   └── character_card_controller.php    # AJAX: character hover card HTML (#368)
├── cron/task/
│   └── sync_guild.php               # Scheduled roster + activity feed sync (#11/#10)
├── event/
│   ├── listener.php                 # Main event subscriber — player detail display, ACP config
│   └── main_character_listener.php  # WoW details on the main character block (#368)
├── sync/
│   └── character_sync_handler.php   # character_sync_interface — per-character cron contract (#362)
├── model/
│   └── achievement.php              # Achievement data model — read/write/sync achievement tables
├── portal/
│   ├── modules/
│   │   ├── achievements.php         # Portal block: guild achievement display
│   │   └── guild_news.php           # Portal block: guild activity feed (#10)
│   └── player_detail_tabs/
│       ├── pvp_tab.php              # PvP stats tab
│       ├── talents_tab.php          # Talents/specialization tab
│       ├── raid_progression_tab.php # Raid progression tab
│       └── achievements_tab.php     # Player achievements tab
├── migrations/
│   ├── v200/release_2_0_0.php       # 2.0.0 baseline (squashed)
│   ├── v210/release_2_1_0.php       # 2.1.0 baseline (squashed)
│   ├── v211/widen_news_source_key.php   # #387 — bb_news.news_source_key VARCHAR widen
│   ├── v220/enable_avatar_driver.php    # #60 — allow_avatar_bbguildwow_character config
│   └── v230/edition_to_game_id.php      # Edition-to-game_id column migration
├── styles/
│   └── all/
│       ├── template/                # Twig templates — event listeners, portal blocks, tabs, cards
│       └── theme/                   # CSS (wow.css, main_character_card.css) + JS
├── language/                        # en, fr, de, it, nl, es_x_tu, pl
├── images/                          # Class, race, faction, role, spec icons + roster portraits
├── acp/                             # ACP module info + controllers (battlenet, achievement)
├── adm/style/                       # ACP templates
└── contrib/                         # ARCHITECTURE.md, BATTLENET_API.md, FAQ.md, INSTALL.md, CHANGELOG.md
```

## Service Wiring

### `config/services.yml`

The WoW plugin's service file is large (~420 lines). Below are the key patterns.

**Edition-parameterized providers and installers** — each WoW edition (retail, forever, classic_era, classic_prog, classic_ann) gets its own installer and provider, differing only in the edition string passed as a constructor argument:

```yaml
services:
    # --- Installer per edition (5 total) ---
    avathar.bbguildwow.installer:
        class: avathar\bbguildwow\game\wow_installer
        arguments:
            - '@dbal.conn'
            - '@cache.driver'
            - '@config'
            - '@user'
            - 'retail'

    avathar.bbguildwow.installer.forever:
        class: avathar\bbguildwow\game\wow_installer
        arguments: ['@dbal.conn', '@cache.driver', '@config', '@user', 'forever']
    # ... classic_era, classic_prog, classic_ann follow the same pattern

    # --- Service classes (extracted from wow_api — #67) ---
    avathar.bbguildwow.emblem_renderer:
        class: avathar\bbguildwow\game\emblem_renderer
        arguments: ['@filesystem']

    avathar.bbguildwow.equipment_parser:
        class: avathar\bbguildwow\game\equipment_parser
        arguments: ['@cache']

    avathar.bbguildwow.activity_sync:
        class: avathar\bbguildwow\game\activity_sync
        arguments: ['@dbal.conn']

    avathar.bbguildwow.roster_sync:
        class: avathar\bbguildwow\game\roster_sync
        arguments: ['@dbal.conn', '%avathar.bbguild.tables.bb_players%', '%avathar.bbguild.tables.bb_ranks%', '@avathar.bbguildwow.api']
        calls:
            - [set_language, ['@language']]

    avathar.bbguildwow.character_sync_service:
        class: avathar\bbguildwow\game\character_sync_service
        arguments: ['@dbal.conn', '%avathar.bbguild.tables.bb_players%', '@filesystem', '@avathar.bbguildwow.equipment_parser']
        calls:
            - [set_language, ['@language']]
            - [set_achievement_model, ['@avathar.bbguildwow.achievement']]

    # --- Shared API adapter (slim — delegates to the services above) ---
    avathar.bbguildwow.api:
        class: avathar\bbguildwow\game\wow_api
        arguments:
            - '@cache'
            - '@dbal.conn'
            - '%avathar.bbguildwow.tables.bb_guild_wow%'
            - '%avathar.bbguild.tables.bb_players%'
            - '%avathar.bbguild.tables.bb_ranks%'
            - '@filesystem'
        calls:
            - [set_language, ['@language']]
            - [set_achievement_model, ['@avathar.bbguildwow.achievement']]
            - [set_emblem_renderer, ['@avathar.bbguildwow.emblem_renderer']]
            - [set_equipment_parser, ['@avathar.bbguildwow.equipment_parser']]
            - [set_character_sync_service, ['@avathar.bbguildwow.character_sync_service']]
            - [set_roster_sync, ['@avathar.bbguildwow.roster_sync']]
            - [set_activity_sync, ['@avathar.bbguildwow.activity_sync']]

    # --- Provider per edition (5 total), each tagged ---
    avathar.bbguildwow.provider:
        class: avathar\bbguildwow\game\wow_provider
        arguments:
            - '@avathar.bbguildwow.installer'
            - '@avathar.bbguildwow.api'
            - '@ext.manager'
            - 'retail'
        calls:
            - [set_language, ['@language']]
        tags:
            - { name: bbguild.game_provider }

    avathar.bbguildwow.provider.forever:
        class: avathar\bbguildwow\game\wow_provider
        arguments: ['@avathar.bbguildwow.installer.forever', '@avathar.bbguildwow.api', '@ext.manager', 'forever']
        calls: [[ set_language, ['@language'] ]]
        tags: [{ name: bbguild.game_provider }]
    # ... classic_era, classic_prog, classic_ann follow the same pattern
```

**Other tagged services:**

```yaml
    # Per-character sync contract
    avathar.bbguildwow.character_sync_handler:
        class: avathar\bbguildwow\sync\character_sync_handler
        arguments: [...]
        tags:
            - { name: bbguild.character_sync }

    # phpBB avatar driver — character portrait as forum avatar
    avathar.bbguildwow.avatar.driver.character:
        class: avathar\bbguildwow\avatar\character_avatar_driver
        arguments: [...]
        calls:
            - [set_name, [avatar.driver.bbguildwow_character]]
        tags:
            - { name: avatar.driver }

    # Player detail tabs (4 total)
    avathar.bbguildwow.player_detail_tab.pvp:
        class: avathar\bbguildwow\portal\player_detail_tabs\pvp_tab
        arguments: [...]
        tags:
            - { name: bbguild.player_detail_tab }
    # ... talents, raid_progression, achievements follow the same pattern

    # Portal modules (2 total)
    avathar.bbguildwow.portal.module.achievements:
        class: avathar\bbguildwow\portal\modules\achievements
        arguments: [...]
        tags:
            - { name: bbguild.portal.module }
    # ... guild_news follows the same pattern

    # Cron
    avathar.bbguildwow.cron.task.sync_guild:
        class: avathar\bbguildwow\cron\task\sync_guild
        arguments: [...]
        calls:
            - [set_name, ['avathar.bbguildwow.cron.task.sync_guild']]
        tags:
            - { name: cron.task }
```

The `bbguild.game_provider` tag is what makes bbGuild core discover providers. The other tags integrate with core's separate registries (character sync, player detail tabs, portal modules) and phpBB's own systems (avatar drivers, event listeners, cron).

## wow_api Delegation Architecture

`wow_api.php` implements `game_api_interface` and is the single entry point for all external callers (controllers, cron tasks, event listeners, the character sync handler). Internally, it delegates to 5 focused service classes:

```
                    ┌─────────────────────────────────┐
                    │          wow_api (~600 LOC)      │
                    │  game_api_interface adapter      │
                    │  fetch_*, create_battlenet(),    │
                    │  to_slug(), static game data     │
                    └────────────┬────────────────────┘
                                 │ delegates via setter injection
         ┌───────────┬───────────┼───────────┬───────────┐
         ▼           ▼           ▼           ▼           ▼
   ┌───────────┐ ┌──────────┐ ┌──────────┐ ┌──────────┐ ┌──────────┐
   │ roster    │ │ activity │ │ character│ │equipment │ │ emblem   │
   │ _sync     │ │ _sync    │ │ _sync    │ │ _parser  │ │ _renderer│
   │           │ │          │ │ _service │ │          │ │          │
   │ ~350 LOC  │ │ ~170 LOC │ │ ~700 LOC │ │ ~230 LOC │ │ ~110 LOC │
   └───────────┘ └──────────┘ └──────────┘ └──────────┘ └──────────┘
```

Each service class owns its own dependencies and can be tested independently. The delegation is transparent — all existing public method signatures on `wow_api` are unchanged, so no external caller needs modification.

## Routes

The extension defines 15 routes in `config/routing.yml`:

| Route | Path | Purpose |
|-------|------|---------|
| **Asset serving** | | |
| `bbguildwow_emblem` | `/bbguildwow/emblem/{guild_id}` | Guild emblem image |
| `bbguildwow_portrait` | `/bbguildwow/portrait/{player_id}` | Character portrait |
| `bbguildwow_render` | `/bbguildwow/render/{player_id}` | Character full-body render |
| **Achievement browsing** | | |
| `bbguildwow_achiev_categories` | `/bbguildwow/achievements/categories/{guild_id}` | Category list |
| `bbguildwow_achiev_list` | `/bbguildwow/achievements/list/{guild_id}/{category_id}` | Achievements in category |
| `bbguildwow_achiev_detail` | `/bbguildwow/achievements/detail/{guild_id}/{achievement_id}` | Single achievement |
| **ACP sync (AJAX)** | | |
| `bbguildwow_sync_roster` | `/bbguildwow/sync-roster/{guild_id}` | Roster sync |
| `bbguildwow_sync_specs` | `/bbguildwow/sync-specs/{guild_id}` | Specialization sync |
| `bbguildwow_sync_portraits` | `/bbguildwow/sync-portraits/{guild_id}` | Portrait sync |
| `bbguildwow_sync_equipment` | `/bbguildwow/sync-equipment/{guild_id}` | Equipment sync |
| `bbguildwow_sync_categories` | `/bbguildwow/sync-categories/{guild_id}` | Achievement category sync |
| `bbguildwow_sync_achievements` | `/bbguildwow/sync-achievements/{guild_id}` | Achievement sync |
| `bbguildwow_sync_player_achievements` | `/bbguildwow/sync-player-achievements/{guild_id}` | Per-player achievement sync |
| **Character data** | | |
| `bbguildwow_character_stats` | `/bbguildwow/character-stats/{player_id}` | Character stats JSON |
| `bbguildwow_character_card` | `/guild/character/{player_id}/card` | Character hover card HTML |

All sync endpoints require ACP admin auth and verify a session-bound CSRF link hash.

## Database Tables

### Core tables (passed to installer)

The `$table_names` array passed to `install()` / `uninstall()` contains these keys from bbGuild core:

| Key | Table |
|-----|-------|
| `bb_games_table` | Game records |
| `bb_factions_table` | Factions per game |
| `bb_classes_table` | Classes per game |
| `bb_races_table` | Races per game |
| `bb_language_table` | Localized names for classes, races, roles |
| `bb_gameroles_table` | Roles per game (DPS, Healer, Tank) |
| `bb_players_table` | Player records |
| `bb_guild_table` | Guild records |
| `bb_ranks_table` | Rank records |

Access them via `$this->table('bb_classes_table')` in your installer.

### Extension-owned tables

Defined in `config/tables.yml` and created by migrations:

| Parameter | Table | Purpose |
|-----------|-------|---------|
| `bb_guild_wow` | `bb_guild_wow` | Per-guild WoW-specific data (emblem, Battle.net sync state) |
| `bb_achievement` | `bb_achievement` | Achievement definitions |
| `bb_achievement_track` | `bb_achievement_track` | Per-player achievement completion tracking |
| `bb_achievement_rewards` | `bb_achievement_rewards` | Achievement reward data |
| `bb_achievement_criteria` | `bb_achievement_criteria` | Achievement criteria definitions |
| `bb_criteria_track` | `bb_criteria_track` | Per-player criteria progress |
| `bb_achievement_category` | `bb_achievement_category` | Achievement category hierarchy |
| `bb_relations_table` | `bb_relations_table` | Achievement relationship mapping |
| `bb_player_equipment` | `bb_player_equipment` | Per-player equipped gear |
| `bb_player_item_stat` | `bb_player_item_stat` | Per-item stat breakdown |

## Dual-Path Execution

bbGuild core supports both the plugin path and legacy hardcoded paths for backwards compatibility:

```
Core receives a request (e.g. install game, fetch guild data)
    │
    ├── Check game_registry for provider
    │     ├── Found → delegate to provider (plugin path)
    │     └── Not found ↓
    │
    └── Fall back to legacy hardcoded code (if still present)
```

This means:
- If `bbguildwow` is enabled → WoW operations go through the plugin
- If `bbguildwow` is disabled → WoW operations use the old hardcoded installer (if still present)

The legacy paths are being removed from core as the extraction completes.

## Creating a New Game Plugin

### Minimal example (no API)

For a game without API integration (e.g. a tabletop RPG):

**`config/services.yml`:**
```yaml
services:
    avathar.bbguild_mygame.installer:
        class: avathar\bbguild_mygame\game\mygame_installer
        arguments:
            - '@dbal.conn'
            - '@cache.driver'
            - '@config'
            - '@user'

    avathar.bbguild_mygame.provider:
        class: avathar\bbguild_mygame\game\mygame_provider
        arguments:
            - '@avathar.bbguild_mygame.installer'
            - '@ext.manager'
        tags:
            - { name: bbguild.game_provider }
```

**`game/mygame_provider.php`:**
```php
class mygame_provider implements game_provider_interface
{
    public function get_game_id(): string { return 'mygame'; }
    public function get_game_name(): string { return 'My Game'; }
    public function get_installer(): game_install_interface { return $this->installer; }
    public function get_boss_base_url(): string { return ''; }
    public function get_zone_base_url(): string { return ''; }
    public function get_images_path(): string { return $this->ext_manager->get_extension_path('avathar/bbguild_mygame', true) . 'images/'; }
    public function has_api(): bool { return false; }
    public function get_api(): ?game_api_interface { return null; }
    public function get_regions(): array { return []; }
    public function get_api_locales(): array { return []; }
    public function get_armor_types(): array { return []; }
}
```

**`game/mygame_installer.php`:**
```php
class mygame_installer extends abstract_game_install
{
    protected function install_factions() { /* insert factions */ }
    protected function install_classes() { /* insert classes + language entries */ }
    protected function install_races() { /* insert races + language entries */ }
}
```

### Language Entries

When inserting class/race names, add entries to the language table for each supported language:

```php
$sql_ary[] = array(
    'game_id'      => $this->game_id,
    'attribute_id' => 1,              // matches class_id or race_id
    'language'     => 'en',           // language code
    'attribute'    => 'class',        // 'class', 'race', or 'role'
    'name'         => 'Warrior',      // display name
    'name_short'   => 'Warrior',      // short name (for compact views)
);
```
