# bbGuildWoW Architecture

> Based on the [arc42](https://arc42.org) template (v8.2). Sections that
> don't apply to a phpBB extension are omitted; numbering follows the
> arc42 convention so the structure is immediately recognizable.
> For the plugin contract (the interfaces a game plugin implements), see
> bbGuild core's
> [`contrib/architecture.md`](https://github.com/avatharbe/bbguild/blob/main/contrib/architecture.md).

## 1. Introduction and Goals

bbGuildWoW is the World of Warcraft game plugin for bbGuild (phpBB 3.3+
guild management). It is the only plugin in the bbGuild family that goes
beyond static game-data seeding — it integrates with Blizzard's Battle.net
API for live guild roster sync, character profiles, equipment, portraits,
achievements, and the guild activity feed.

- **Vendor namespace:** `avathar\bbguildwow`
- **Entry point:** `ext.php` — gates enablement on PHP >= 8.1, phpBB >= 3.3,
  and bbGuild core >= 2.2.0-rc1 (`ext::MIN_BBGUILD_VERSION`)
- **Version:** tracked in `ext::BBGUILDWOW_VERSION`
- **Requirements:** PHP >= 8.1.0, phpBB >= 3.3.0, PHP cURL, GD,
  bbGuild core (`avathar/bbguild`) installed and enabled

### Stakeholders

| Role | Concern |
|------|---------|
| Guild administrator | Configure Battle.net API credentials, trigger sync, manage achievements |
| Guild member | View character details, hover cards, achievements, guild activity feed |
| Board administrator | Install/upgrade extension, enable the avatar driver |

## 2. Constraints

| Constraint | Rationale |
|------------|-----------|
| bbGuild core plugin contract | Must implement `game_provider_interface`, optionally `game_api_interface`, `character_sync_interface`, etc. |
| Battle.net API (OAuth 2.0) | Rate-limited, requires client credentials; API shape varies by endpoint generation |
| phpBB avatar driver system | Character portrait integration must follow phpBB's `avatar_driver` interface |
| One `wow_api` instance shared across 5 editions | API credentials are stored in phpBB config (edition-independent); all editions share that single key pair |
| ACP sync runs in a single PHP request | Batch sync of 60+ characters must manage memory explicitly |

## 3. Context and Scope

### System context

The plugin registers itself with bbGuild core's `game_registry` by tagging
five `wow_provider` instances — one per WoW edition — with
`bbguild.game_provider`. Each provider reports a distinct `game_id` (e.g.
`wow`, `wow_forever`, `wow_classic_era`), so core's registry treats them
as independent games while they share a single `wow_api` adapter and a
single set of Battle.net API credentials (stored in phpBB config keys,
edition-independent).

```mermaid
flowchart LR
    subgraph wow["bbguildwow"]
        CREDS[api_credentials<br/>phpBB config keys]
        WP_R["wow_provider<br/>game_id: 'wow'"]
        WP_F["wow_provider<br/>game_id: 'wow_forever'"]
        WP_CE["wow_provider<br/>game_id: 'wow_classic_era'"]
        WP_CP["wow_provider<br/>game_id: 'wow_classic_prog'"]
        WP_CA["wow_provider<br/>game_id: 'wow_classic_ann'"]
        WAPI[wow_api]
        CSH[character_sync_handler]
    end
    subgraph core["bbGuild core"]
        GR[game_registry]
        CSR[character_sync_registry]
    end
    subgraph ext["Battle.net API"]
        BNET[OAuth 2.0 endpoints]
    end
    WP_R -- tagged --> GR
    WP_F -- tagged --> GR
    WP_CE -- tagged --> GR
    WP_CP -- tagged --> GR
    WP_CA -- tagged --> GR
    CSH -- tagged --> CSR
    CREDS --> WAPI
    WAPI --> BNET
```

### External interfaces

| System | Protocol | Purpose |
|--------|----------|---------|
| Battle.net API | HTTPS / OAuth 2.0 | Guild roster, character profiles, equipment, achievements, activity feed |
| phpBB cron | Internal | Scheduled guild sync (`sync_guild`) + per-character sync via core's `character_sync` cron |
| phpBB avatar system | Internal | Character portrait as forum avatar (`character_avatar_driver`) |

## 4. Solution Strategy

| Decision | Strategy |
|----------|----------|
| API integration | Dedicated `api/` SDK wrapping Battle.net's Game Data API (OAuth 2.0, per-resource classes) |
| Sync orchestration | `wow_api` as slim delegation adapter; heavy lifting in focused service classes (#67) |
| Edition support | 5 providers sharing one API adapter — edition-specific class/race data via installers, shared API credentials via `api_credentials` service |
| Achievement browsing | 3-level drill-down (category → achievement list → detail) with AJAX endpoints |
| Character display | Hover card (AJAX), main character block (event listener), forum avatar (phpBB driver) |

## 5. Building Block View

### Directory structure

```
ext/avathar/bbguildwow/
├── config/
│   ├── services.yml                 # DI wiring (~410 lines)
│   ├── routing.yml                  # 15 routes
│   └── tables.yml                   # Table name parameters
├── game/                            # Core game logic
│   ├── api_credentials.php          # Centralised Battle.net credential access (phpBB config)
│   ├── wow_provider.php             # game_provider_interface + specialization_provider_interface
│   ├── wow_installer.php            # Extends abstract_game_install (edition-aware)
│   ├── wow_api.php                  # game_api_interface adapter (~600 LOC)
│   ├── character_sync_service.php   # Batch + single-character sync (~700 LOC)
│   ├── roster_sync.php              # Guild roster + rank sync (~350 LOC)
│   ├── activity_sync.php            # Guild activity feed sync (~170 LOC)
│   ├── equipment_parser.php         # Item parsing + icon resolution (~230 LOC)
│   ├── emblem_renderer.php          # Guild crest GD rendering (~110 LOC)
│   ├── achievement_repository.php   # Achievement DB queries (~250 LOC)
│   ├── achievement_sync.php         # Achievement Battle.net sync (~450 LOC)
│   ├── character_metrics.php        # Achievement points + item level queries
│   └── class_colours.php            # WoW class colour hex codes
├── api/                             # Battle.net API SDK
│   ├── battlenet.php                # API factory — creates resource instances per API type
│   ├── battlenet_resource.php       # Abstract base — OAuth 2.0 auth, caching, HTTP
│   ├── battlenet_guild.php          # Guild endpoints
│   ├── battlenet_character.php      # Character endpoints
│   ├── battlenet_realm.php          # Realm endpoints
│   ├── battlenet_achievement.php    # Achievement detail
│   ├── battlenet_achievement_category.php
│   ├── battlenet_achievement_media.php
│   ├── battlenet_static_data.php    # Playable classes/races, crest media, item media
│   └── battlenet_api_exception.php  # Catchable API exception
├── avatar/
│   └── character_avatar_driver.php  # phpBB avatar driver
├── controller/
│   ├── portrait_controller.php      # ACP AJAX: roster/specs/portraits/equipment sync
│   ├── achievement_sync_controller.php  # ACP AJAX: achievement sync
│   ├── achievement_controller.php   # Frontend AJAX: achievement browsing
│   ├── asset_controller.php         # Serves emblem/portrait/render images
│   ├── character_stats_controller.php   # AJAX: character stats panel
│   └── character_card_controller.php    # AJAX: character hover card HTML
├── cron/task/
│   └── sync_guild.php               # Scheduled roster + activity feed sync
├── event/
│   ├── listener.php                 # Main event subscriber
│   └── main_character_listener.php  # WoW details on the main character block
├── sync/
│   └── character_sync_handler.php   # character_sync_interface implementation
├── model/
│   └── achievement.php              # Achievement entity (properties, getters, setters)
├── portal/
│   ├── modules/                     # Portal blocks (achievements, guild_news)
│   └── player_detail_tabs/          # PvP, Talents, Raid progression, Achievements
├── migrations/                      # Schema migrations (see section 5, Database)
├── styles/all/
│   ├── template/                    # Twig templates
│   └── theme/                       # CSS + JS
├── language/                        # en, fr, de, it, nl, es_x_tu, pl
├── images/                          # Class, race, faction, role, spec icons + portraits
├── acp/                             # ACP module info + controllers
├── adm/style/                       # ACP templates
├── contrib/                         # Documentation
└── tests/                           # Unit tests
```

### wow_api delegation architecture

`wow_api` implements `game_api_interface` and is the single entry point for
all external callers (controllers, cron tasks, event listeners, the
character sync handler). It accepts only the dependencies it uses directly
(`cache`, `db`, `guild_wow_table`) and receives 5 focused service classes
via setter injection:

```mermaid
flowchart TD
    WAPI["wow_api (~600 LOC)<br/>game_api_interface adapter<br/>fetch_*, to_slug(), static data"]
    CREDS["api_credentials<br/>phpBB config keys"]
    RS["roster_sync<br/>~350 LOC"]
    AS["activity_sync<br/>~170 LOC"]
    CSS["character_sync_service<br/>~700 LOC"]
    EP["equipment_parser<br/>~230 LOC"]
    ER["emblem_renderer<br/>~110 LOC"]
    ACHSYNC["achievement_sync<br/>~450 LOC"]
    ACHREPO["achievement_repository<br/>~250 LOC"]
    ACHENT["model/achievement<br/>entity"]

    CREDS -- set_credentials --> WAPI
    CREDS -- set_credentials --> CSS
    CREDS -- set_credentials --> EP
    CREDS -- set_credentials --> ER
    CREDS -- set_credentials --> ACHSYNC
    WAPI -- set_roster_sync --> RS
    WAPI -- set_activity_sync --> AS
    WAPI -- set_character_sync_service --> CSS
    WAPI -- set_equipment_parser --> EP
    WAPI -- set_emblem_renderer --> ER
    CSS -- set_achievement_sync --> ACHSYNC
    ACHREPO -- returns --> ACHENT
```

Each service class owns its own dependencies and can be tested
independently. The delegation is transparent — all public method signatures
on `wow_api` are unchanged, so no external caller needs modification.

**Achievement class split (#66):** The former `model/achievement.php` God
class (~1,983 LOC) was split into three:

| Class | Responsibility |
|---|---|
| `model/achievement` | Pure entity — properties, getters, setters, `from_row()` factory |
| `game/achievement_repository` | DB reads — tree queries, category progress, tracked achievements |
| `game/achievement_sync` | Battle.net API sync — guild achievements, player achievements, categories |

Methods that formerly relied on mutable state (`setGame()`, `setGameId()`,
`setGuildId()`) now take `$game_id` as an explicit parameter, eliminating
shared mutable state between the repository and sync concerns.

**Character sync delegation chain:** bbGuild core's `character_sync` cron
→ `character_sync_handler::sync_character()`
→ `wow_api::sync_character()`
→ `character_sync_service::sync_character()`.

### Service wiring

**Tagged services** — how the plugin integrates with bbGuild core and phpBB:

| Tag | Purpose | Services |
|-----|---------|----------|
| `bbguild.game_provider` | Game discovery — core's `game_registry` | 5 providers (one per edition) |
| `bbguild.character_sync` | Per-character background sync | `character_sync_handler` |
| `bbguild.player_detail_tab` | Tabs on the player detail page | pvp, talents, raid_progression, achievements |
| `bbguild.portal.module` | Portal page blocks | achievements, guild_news |
| `avatar.driver` | phpBB avatar driver | `character_avatar_driver` |
| `event.listener` | phpBB event subscribers | `listener`, `main_character_listener` |
| `cron.task` | phpBB scheduled tasks | `sync_guild` |

**Key service definitions:**

```yaml
services:
    # Installer per edition (5 total)
    avathar.bbguildwow.installer:
        class: avathar\bbguildwow\game\wow_installer
        arguments: ['@dbal.conn', '@cache.driver', '@config', '@user', 'retail']
    # ... forever, classic_era, classic_prog, classic_ann

    # Service classes (#67)
    avathar.bbguildwow.emblem_renderer:
        arguments: ['@filesystem']
    avathar.bbguildwow.equipment_parser:
        arguments: ['@cache']
    avathar.bbguildwow.activity_sync:
        arguments: ['@dbal.conn']
    avathar.bbguildwow.roster_sync:
        arguments: ['@dbal.conn', '%bb_players%', '%bb_ranks%', '@avathar.bbguildwow.api']
    avathar.bbguildwow.character_sync_service:
        arguments: ['@dbal.conn', '%bb_players%', '@filesystem', '@avathar.bbguildwow.equipment_parser']

    # Slim adapter
    avathar.bbguildwow.api:
        class: avathar\bbguildwow\game\wow_api
        arguments: ['@cache', '@dbal.conn', '%bb_guild_wow%']
        calls:
            - [set_language, ['@language']]
            - [set_emblem_renderer, ['@avathar.bbguildwow.emblem_renderer']]
            - [set_equipment_parser, ['@avathar.bbguildwow.equipment_parser']]
            - [set_character_sync_service, ['@avathar.bbguildwow.character_sync_service']]
            - [set_roster_sync, ['@avathar.bbguildwow.roster_sync']]
            - [set_activity_sync, ['@avathar.bbguildwow.activity_sync']]

    # Provider per edition (5 total), each tagged
    avathar.bbguildwow.provider:
        arguments: ['@avathar.bbguildwow.installer', '@avathar.bbguildwow.api', '@ext.manager', 'retail']
        tags: [{ name: bbguild.game_provider }]
    # ... one per edition, all sharing the same wow_api instance
```

### Module responsibilities

| Directory | Owns | Depends on |
|---|---|---|
| `game/` | Plugin registration, API adapter, sync services (roster, activity, achievements, characters), equipment parsing, emblem rendering, achievement repository, character metrics | `api/`, `model/`, phpBB DI, bbGuild core interfaces |
| `api/` | Battle.net HTTP layer: OAuth 2.0, endpoint wrappers, caching | phpBB `cache`, `curl` |
| `controller/` | ACP sync AJAX, achievement browsing, asset serving, character stats/card | `game/`, phpBB DI |
| `event/` | phpBB event hooks: player detail display, ACP config, main character block | `game/character_metrics`, phpBB `template` |
| `sync/` | Bridges core's `character_sync_interface` to `wow_api` | `game/wow_api` |
| `model/` | Achievement entity (properties, getters, setters — no DB or API logic) | — |
| `portal/` | Portal blocks and player detail tabs | `game/achievement_repository`, phpBB `template` |
| `cron/` | Scheduled guild roster + activity feed sync | `game/wow_api` |
| `avatar/` | phpBB avatar driver — character portrait as forum avatar | phpBB avatar system |

Dependency direction: controller/portal/cron/event → game/model → api →
phpBB core services. The `api/` layer doesn't call back into `game/`.

### Routes

Defined in `config/routing.yml` (15 routes):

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

All sync endpoints require ACP admin auth and verify a session-bound CSRF
link hash.

### ACP modules

| Category | Module | Purpose |
|----------|--------|---------|
| Game settings | `battlenet_module` | Battle.net API credentials (stored in `phpbb_config`), sync toggle |
| Guild and Player management | `achievement_module` | Achievement admin |

### Database tables

**Extension-owned tables** — defined in `config/tables.yml`, created by
migrations:

| Parameter | Table | Purpose |
|-----------|-------|---------|
| `bb_guild_wow` | `bb_guild_wow` | Per-guild WoW data (emblem, sync state) |
| `bb_achievement` | `bb_achievement` | Achievement definitions |
| `bb_achievement_track` | `bb_achievement_track` | Per-player achievement completion |
| `bb_achievement_rewards` | `bb_achievement_rewards` | Achievement reward data |
| `bb_achievement_criteria` | `bb_achievement_criteria` | Achievement criteria definitions |
| `bb_criteria_track` | `bb_criteria_track` | Per-player criteria progress |
| `bb_achievement_category` | `bb_achievement_category` | Achievement category hierarchy |
| `bb_relations_table` | `bb_relations_table` | Achievement relationship mapping |
| `bb_player_equipment` | `bb_player_equipment` | Per-player equipped gear |
| `bb_player_item_stat` | `bb_player_item_stat` | Per-item stat breakdown |

**Columns added to core tables** — via cross-extension `depends_on`
migrations:

- `bb_news.news_source` / `bb_news.news_source_key` — distinguish
  API-sourced activity-feed entries from manual posts and deduplicate
  repeated cron fetches.

### Migrations

| Migration | Purpose |
|-----------|---------|
| `v200/release_2_0_0.php` | 2.0.0 baseline (squashed) |
| `v210/release_2_1_0.php` | 2.1.0 baseline (squashed) |
| `v211/widen_news_source_key.php` | #387 — `bb_news.news_source_key` VARCHAR widen |
| `v220/enable_avatar_driver.php` | #60 — `allow_avatar_bbguildwow_character` config |
| `v230/edition_to_game_id.php` | Edition-to-game_id column migration |

Follows the same squashing convention as bbGuild core (see core's
[section 8](#8-crosscutting-concepts)).

## 6. Runtime View

### Guild sync (cron)

`cron/task/sync_guild.php` (config-gated via `bbguild_wow_sync_enabled` /
`_sync_interval`) syncs each WoW guild's roster and activity feed on a
schedule, independently of each other and independently per guild — one
guild's or one concern's failure doesn't block the rest.

```mermaid
sequenceDiagram
    participant Cron as phpBB cron
    participant Task as sync_guild
    participant Creds as api_credentials
    participant API as wow_api
    participant BNet as Battle.net API

    Cron->>Task: is_runnable() / should_run()
    Cron->>Task: run()
    Task->>Creds: is_configured()
    alt not configured
        Task->>Task: log error, finish
    else configured
        loop each WoW guild
            Task->>API: fetch_guild_data(name, realm, region)
            API->>BNet: GET /guild/{realm}/{name}
            BNet-->>API: roster JSON
            API-->>Task: member data
            Task->>API: sync_guild_members(members, guild_id)
            Task->>API: fetch_guild_activity(name, realm, region, edition)
            API->>BNet: GET /guild/{realm}/{name}/activity
            BNet-->>API: activity JSON
            API-->>Task: activities
            Task->>API: sync_guild_activity(guild_id, activities)
        end
        Task->>Task: finish_run(summary)
    end
```

### Character sync (cron)

Per-character profile refresh (ilvl/spec/portrait) is deliberately **not**
part of guild sync — it's bbGuild core's separate `character_sync` cron
via `sync/character_sync_handler.php`, to avoid double-syncing.

```mermaid
sequenceDiagram
    participant Core as core character_sync cron
    participant Handler as character_sync_handler
    participant CSS as character_sync_service
    participant Creds as api_credentials
    participant BNet as Battle.net API

    Core->>Handler: sync_character(player_row)
    Handler->>CSS: sync_character(player_row)
    CSS->>Creds: is_configured()
    CSS->>Creds: create_battlenet(...)
    Creds-->>CSS: battlenet instance
    CSS->>BNet: sync_one_specs(player, api)
    CSS->>BNet: sync_one_profile(player, api)
    CSS->>BNet: sync_one_equipment(player, api)
    CSS->>BNet: sync_one_portrait(player, api)
    CSS-->>Handler: true/false
    Handler-->>Core: true/false
```

### ACP batch sync

The ACP sync buttons (roster, specs, portraits, equipment, achievements)
trigger AJAX endpoints that iterate over all guild characters in a single
PHP request, calling `sync_one_*` methods on `character_sync_service`.
JS polls a progress endpoint and updates a progress bar.

```mermaid
sequenceDiagram
    participant Admin as ACP browser
    participant Ctrl as portrait_controller /<br/>achievement_sync_controller
    participant Creds as api_credentials
    participant CSS as character_sync_service
    participant BNet as Battle.net API

    Admin->>Ctrl: AJAX POST (hash verified)
    Ctrl->>Creds: is_configured()
    loop each guild character
        Ctrl->>CSS: sync_one_*(player, api)
        CSS->>BNet: API call
        BNet-->>CSS: response
        CSS-->>Ctrl: result
    end
    Ctrl-->>Admin: JSON progress / completion
```

## 8. Crosscutting Concepts

### Security

- All ACP sync AJAX endpoints verify a session-bound CSRF link hash
  (`check_link_hash()` with `generate_link_hash('bbguildwow_sync_' . $guild_id)`).
- Template variables in JS contexts use Twig `|e('js')` escaping.
- Battle.net icon names are sanitised with an alphanumeric whitelist.
- Numeric fields from API responses are cast with `parseInt()`.
- `innerHTML` replaced with `textContent` where only text content is needed.

### Memory management

Batch sync methods (`sync_one_specs`, `sync_one_portrait`,
`sync_one_equipment`, `sync_one_achievements`) explicitly `unset()` decoded
JSON responses after extracting needed fields to prevent OOM during 60+
character syncs in a single PHP request (#59). A 2 MB response size guard
acts as a safety net. `_authenticatedRequest()` also unsets the raw response
after `json_decode`.

### Localization

7 languages (en, fr, de, it, nl, es_x_tu, pl). Classes constructed outside
the DI container (e.g. in tests) use a `LANG_FALLBACK` constant for
essential strings, so they work without a phpBB language service.

## 9. Architecture Decisions

**wow_api as delegation adapter (#67).** The original `wow_api.php` was a
2630-line God class handling everything from API calls to roster sync to
emblem rendering. #67 extracted 5 focused service classes while preserving
`wow_api`'s public API surface as a delegation adapter — no external caller
needed modification. `wow_api` accepts only the 3 dependencies it uses
directly and receives the service classes via setter injection. Each service
owns its own dependencies and is independently testable.

**Edition-as-game.** Each WoW edition is registered as its own `game_id`
with its own provider and installer, but they share a single `wow_api`
instance and a single set of Battle.net API credentials stored in phpBB
config keys (`bbguildwow_api_client_id`, `bbguildwow_api_client_secret`,
`bbguildwow_api_locale`, `bbguildwow_api_region`) via the `api_credentials`
service (#68). This lets edition-specific providers supply different
class/race/level data while reusing the common API layer — and means a
board running only non-retail editions (Forever, Classic Era, etc.) can
sync without needing a retail game record. Credentials are stored as plain
text, consistent with phpBB's own approach (e.g. SMTP credentials);
application-level encryption would require a symmetric key on the same
server, adding complexity for marginal gain in this threat model.

**Activity feed dedup via structural hash (#10).** Guild activity sync
deduplicates entries using a structural hash of the raw activity entry (type
+ timestamp + character), not the derived display text. This makes dedup
correct regardless of whether the Battle.net response's exact type-string
mapping is fully understood.

**Setter injection over constructor injection.** `wow_api` and the service
classes use setter injection for optional dependencies. This matches phpBB's
DI patterns and avoids circular dependency issues when services reference
each other (e.g. `roster_sync` depends on `wow_api` for API calls, while
`wow_api` depends on `roster_sync` for delegation).

## 11. Risks and Technical Debt

- **Achievement model complexity** — `achievement.php::syncCategories()`
  (CC 52) and `setAchievements()` (CC 45) are the highest-complexity methods
  in the extension; reasonable extraction candidates if revisited.
