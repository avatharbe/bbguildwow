# Battle.net API Reference

> **Blizzard developer portal:** [develop.battle.net](https://develop.battle.net/)
>
> [Getting Started](https://develop.battle.net/documentation/guides/getting-started) · [Using OAuth](https://develop.battle.net/documentation/guides/using-oauth) · [Regionality](https://develop.battle.net/documentation/guides/regionality-and-apis)
>
> [WoW Game Data APIs](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) · [WoW Profile APIs](https://develop.battle.net/documentation/world-of-warcraft/profile-apis) · [WoW Classic Game Data APIs](https://develop.battle.net/documentation/world-of-warcraft-classic/game-data-apis) · [WoW Classic Profile APIs](https://develop.battle.net/documentation/world-of-warcraft-classic/profile-apis)
>
> Blizzard does not publish an OpenAPI/Swagger specification. Third-party mirrors exist on [apis.io](https://apis.io/providers/activision-blizzard/) but are unofficial and may be incomplete.

## Overview

This extension integrates with the Blizzard Battle.net **Game Data API** and **Profile API** (OAuth 2.0) to provide:

- **Guild roster sync** — Import guild members with class, race, level, and rank data
- **Guild activity feed** — Boss kills, achievements earned, roster changes (#10)
- **Character profiles** — Fetch character summaries (level, class, race, active spec, faction)
- **Character portraits** — Avatar, inset, and full-body render images from Blizzard's CDN
- **Character equipment** — Gear in all slots with enchant/gem/bonus IDs and item icons (#363)
- **Character specializations** — Active spec and all specs per character
- **Character statistics** — Primary and secondary stats (stamina, crit, haste, etc.)
- **Character achievements** — Completed achievements and criteria progress
- **Character PvP** — Honor level, arena and RBG ratings
- **Mythic Keystone** — M+ rating and best runs
- **Character professions** — Profession skill levels
- **Achievement categories** — Full category tree for the achievement browser
- **Achievement media** — Icon URLs for achievement display
- **Playable data** — Class and race ID→name resolution from the static game data
- **Guild emblems** — Crest emblem/border media from the static data API
- **Item media** — Item icon URLs for equipment tooltips
- **Armory links** — Links to a character's Blizzard profile page
- **Realm status** — Query realm availability

## Authentication

> [Using OAuth](https://develop.battle.net/documentation/guides/using-oauth) · [Client Credentials Flow](https://develop.battle.net/documentation/guides/using-oauth/client-credentials-flow) · [Authorization Code Flow](https://develop.battle.net/documentation/guides/using-oauth/authorization-code-flow)

The API uses **OAuth 2.0 Client Credentials Grant**:

1. Client sends `POST https://oauth.battle.net/token` with `grant_type=client_credentials` and `Authorization: Basic base64({client_id}:{client_secret})`
2. Blizzard responds with `{ "access_token": "...", "expires_in": 86400 }`
3. All subsequent API requests include `Authorization: Bearer {access_token}` and `Battlenet-Namespace: {type}-{region}`

**Token caching:** Tokens are cached using phpBB's cache service with key `bbguildwow_oauth_token_{region}`. On 401 response, the cached token is invalidated and the request is retried once.

**CN region:** Uses `https://oauth.battlenet.com.cn/token` instead.

## API Endpoints

| Region | Base URL |
|--------|----------|
| US | `https://us.api.blizzard.com/` |
| EU | `https://eu.api.blizzard.com/` |
| KR | `https://kr.api.blizzard.com/` |
| TW | `https://tw.api.blizzard.com/` |

### Namespace Types

Every API request includes the namespace both as a `Battlenet-Namespace` header and as a `?namespace=` query parameter. The namespace encodes three things: the type, the optional edition infix, and the region.

| Type | Used For | Retail Example | Classic Example |
|------|----------|----------------|-----------------|
| `profile` | Guild and character data | `profile-eu` | `profile-classic-eu` |
| `dynamic` | Realm status | `dynamic-eu` | `dynamic-classic1x-us` |
| `static` | Achievements, playable data, media | `static-kr` | `static-classicann-kr` |

### Edition-Aware Namespaces

WoW editions insert an infix between the type and the region:

| Edition | Infix | Example Namespace |
|---------|-------|-------------------|
| Retail | *(none)* | `profile-eu` |
| Forever | `forever` | `profile-forever-eu` |
| Classic Era | `classic1x` | `static-classic1x-us` |
| Classic (Progression) | `classic` | `profile-classic-eu` |
| Classic (Anniversary) | `classicann` | `profile-classicann-kr` |

Defined in `battlenet_resource::EDITION_INFIXES`; the `battlenet` factory passes the edition string to each resource it creates.

## API Architecture

### Class Hierarchy

```
battlenet_resource (abstract base — OAuth 2.0, caching, HTTP)
      ├── battlenet_guild                  endpoint: data/wow/guild           namespace: profile
      ├── battlenet_character              endpoint: profile/wow/character    namespace: profile
      ├── battlenet_realm                  endpoint: realm                    namespace: dynamic
      ├── battlenet_achievement            endpoint: data/wow/achievement     namespace: static
      ├── battlenet_achievement_category   endpoint: data/wow/achievement-category  namespace: static
      ├── battlenet_achievement_media      endpoint: data/wow/media/achievement     namespace: static
      └── battlenet_static_data            endpoint: data/wow                 namespace: static

battlenet_api_exception extends \RuntimeException
      └── catchable errors for AJAX sync controllers (replaces trigger_error)

battlenet (factory)
      └── creates resource instances per API type string:
          'guild', 'realm', 'character', 'achievement',
          'achievement-category', 'playable-data'
          (the 'achievement' case also creates achievement_media alongside it)
```

### Request Flow

1. Caller creates `battlenet($type, $region, $apikey, $locale, $privkey, $ext_path, $cache, $cacheTtl, $edition)`
2. Factory instantiates the appropriate resource subclass, sets `namespace_type`, `edition`, `apikey`, `locale`, `privkey`
3. Resource's method (e.g. `getRoster()`) calls `consume($method, $params)`
4. `consume()` builds the full URL: `{base_url}{endpoint}/{method}?namespace={ns}&locale={locale}`, percent-encoding each path segment via `rawurlencode()` for multibyte guild/character names (#32)
5. `consume()` checks the response cache; on miss, calls `_authenticatedRequest()`
6. `_authenticatedRequest()` obtains an OAuth token (cached or fresh), sends a cURL request with `Authorization: Bearer {token}` and `Battlenet-Namespace: {ns}` headers, User-Agent `bbGuild/2.0 (phpBB)`
7. Response body is checked against a 2 MB size guard (#59), then JSON-decoded; `unset($response)` frees the raw string immediately
8. On 401, token is force-refreshed and request retried once
9. Only 2xx responses are cached (errors are never cached)

### Caching

**API responses** are cached using phpBB's cache service:
- Cache key: `bbguildwow_api_` + base64-encoded full request URL
- Default TTL: 3600 seconds (1 hour)
- Stored in phpBB's configured cache backend (file, APCu, Redis, etc.)
- Only successful (HTTP 2xx) responses are cached

**OAuth tokens** are cached separately:
- Cache key: `bbguildwow_oauth_token_{region}`
- TTL: token expiry minus 5 minutes (typically ~23.9 hours)

### Safety Guards

- **Response size limit:** `_authenticatedRequest()` rejects responses larger than 2 MB before `json_decode()`, preventing OOM during batch sync of 60+ characters (#59)
- **Multibyte URL encoding:** `consume()` percent-encodes each path segment so accented names (e.g. "Bête Noire" → `b%C3%AAte-noire`) produce valid URLs (#32)
- **Catchable exceptions:** `battlenet_api_exception` replaces `trigger_error()` throughout the SDK layer, so AJAX sync controllers can catch failures and return JSON error responses

## Guild API

> Blizzard docs: [Guild API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (Game Data APIs → Guild API)

**Resource:** `battlenet_guild` — endpoint `data/wow/guild`, namespace `profile`

| Method | HTTP Request |
|--------|-------------|
| `getGuild($realm_slug, $name_slug)` | `GET /data/wow/guild/{realmSlug}/{nameSlug}` |
| `getRoster($realm_slug, $name_slug)` | `GET /data/wow/guild/{realmSlug}/{nameSlug}/roster` |
| `getAchievements($realm_slug, $name_slug)` | `GET /data/wow/guild/{realmSlug}/{nameSlug}/achievements` |
| `getActivity($realm_slug, $name_slug)` | `GET /data/wow/guild/{realmSlug}/{nameSlug}/activity` |

All requests include `?namespace=profile-{region}&locale={locale}`.

**Forever edition:** guilds have no realm — the API path uses just the name slug (e.g. `/data/wow/guild/{nameSlug}`).

### Guild Roster Response

The roster endpoint returns `members[]` with each member's character summary:

```json
{
  "members": [
    {
      "character": {
        "name": "CharName",
        "id": 12345678,
        "realm": { "slug": "realm-slug", "id": 123 },
        "playable_class": { "id": 1 },
        "playable_race": { "id": 1 },
        "level": 80
      },
      "rank": 0
    }
  ]
}
```

**Faction mapping:** Determined from the guild profile's `faction.type` field: `ALLIANCE` → bbGuild faction 1, `HORDE` → bbGuild faction 2.

### Guild Activity (#10)

`getActivity()` returns recent guild activity: boss kills, achievements earned by members, roster changes, item loots.

**Sync path:** `wow_api::fetch_guild_activity()` calls this and returns the raw `response` array; `wow_api::sync_guild_activity(int $guild_id, array $activities)` maps entries into `bb_news` (`news_source = 'api'`), skipping any whose `news_source_key` (a structural hash of the raw entry — guild id + timestamp + `activity.type` + full-entry md5) is already present, so repeated cron runs don't duplicate rows.

**Known gap:** the exact response shape — specifically the enumeration of `activity.type` values and the nested field names beyond `activity.type` / `timestamp` / `character.name` — has not been verified against a live guild's actual API response. `describe_activity_headline()` in `wow_api.php` therefore builds news text generically (humanized type string + character name, if present) rather than asserting specific per-type field mappings it can't confirm. Dedup/storage correctness doesn't depend on getting that mapping right, but the displayed text quality would improve once a real response — or a `mock_battlenet_server.php`-style fixture — is available to verify against.

## Character API

> Blizzard docs: [Character Profile](https://develop.battle.net/documentation/world-of-warcraft/profile-apis) (Profile APIs → Character Profile, Character Media, Character Equipment, Character Specializations, Character Statistics, Character Professions, Character Mythic Keystone Profile, Character PvP, Character Achievements)

**Resource:** `battlenet_character` — endpoint `profile/wow/character`, namespace `profile`

| Method | HTTP Request |
|--------|-------------|
| `getCharacter($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}` |
| `getCharacterMedia($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/character-media` |
| `getCharacterSpecializations($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/specializations` |
| `getCharacterEquipment($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/equipment` |
| `getCharacterStatistics($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/statistics` |
| `getCharacterProfessions($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/professions` |
| `getCharacterMythicKeystoneProfile($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/mythic-keystone-profile` |
| `getCharacterPvPSummary($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/pvp-summary` |
| `getCharacterAchievements($realm_slug, $name)` | `GET /profile/wow/character/{realmSlug}/{name}/achievements` |

All requests include `?namespace=profile-{region}&locale={locale}`.

**Name normalization:** Character names are lowercased via `mb_strtolower()` for proper Unicode handling (É→é, Å→å, Cyrillic, etc.).

**Forever edition:** characters have no realm — the API path uses just the name (e.g. `shadowheart-ellwyn`).

**Portrait URL:** Extracted from the `getCharacterMedia()` response — `assets[]` contains entries with `key` = `avatar`, `inset`, `main-raw`; `wow_api` picks the appropriate one and downloads it to `files/bbguild/portraits/`.

**Armory URL:** Built by `wow_api::get_player_armory_url()` as `https://worldofwarcraft.blizzard.com/en-{region}/character/{region}/{realmSlug}/{name}`.

## Realm API

> Blizzard docs: [Realm API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (Game Data APIs → Realm API)

**Resource:** `battlenet_realm` — endpoint `realm`, namespace `dynamic`

| Method | HTTP Request |
|--------|-------------|
| `getAllRealmStatus()` | `GET /realm/status` |
| `getRealmStatus($realms)` | `GET /realm/status?realms={realm1,realm2,...}` |

**Note:** This resource still uses the older `realm/status` path (not the `data/wow/` prefix used by other resources).

## Achievement API

> Blizzard docs: [Achievement API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (Game Data APIs → Achievement API)

**Resource:** `battlenet_achievement` — endpoint `data/wow/achievement`, namespace `static`

| Method | HTTP Request |
|--------|-------------|
| `getAchievementDetail($id)` | `GET /data/wow/achievement/{achievementId}` |

The factory's `'achievement'` case also creates a `battlenet_achievement_media` instance alongside the achievement resource, so callers can resolve achievement icons without constructing a separate factory instance.

## Achievement Category API

> Blizzard docs: [Achievement API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (Game Data APIs → Achievement API → Achievement Category Index / Detail)

**Resource:** `battlenet_achievement_category` — endpoint `data/wow/achievement-category`, namespace `static`

| Method | HTTP Request |
|--------|-------------|
| `getCategoryIndex()` | `GET /data/wow/achievement-category/index` |
| `getCategoryDetail($id)` | `GET /data/wow/achievement-category/{id}` |

Returns the full achievement category tree (root and child categories). Used by the achievement sync controller to populate the local category table.

## Achievement Media API

> Blizzard docs: [Achievement API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (Game Data APIs → Achievement API → Achievement Media)

**Resource:** `battlenet_achievement_media` — endpoint `data/wow/media/achievement`, namespace `static`

| Method | HTTP Request |
|--------|-------------|
| `getAchievementMedia($id)` | `GET /data/wow/media/achievement/{achievementId}` |

Achievement detail (`getAchievementDetail()`) only links to its icon via `media.key.href` — it never embeds the asset URL inline. This separate endpoint resolves the actual icon URL from Blizzard's render CDN.

## Static Game Data API

> Blizzard docs: [Playable Class API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) · [Playable Race API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) · [Guild Crest API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) · [Item API](https://develop.battle.net/documentation/world-of-warcraft/game-data-apis) (all under Game Data APIs)

**Resource:** `battlenet_static_data` — endpoint `data/wow`, namespace `static`

| Method | HTTP Request |
|--------|-------------|
| `getPlayableClasses()` | `GET /data/wow/playable-class/index` |
| `getPlayableRaces()` | `GET /data/wow/playable-race/index` |
| `getEmblemMedia($emblem_id)` | `GET /data/wow/media/guild-crest/emblem/{emblemId}` |
| `getBorderMedia($border_id)` | `GET /data/wow/media/guild-crest/border/{borderId}` |
| `getItemMedia($item_id)` | `GET /data/wow/media/item/{itemId}` |

**Playable data** provides ID→name resolution for class and race IDs returned by roster/character endpoints. Results are cached in phpBB cache with keys `bbguild_wow_playable_classes` / `bbguild_wow_playable_races` (TTL: 7 days).

**Guild crest media** provides emblem and border PNGs for guild emblem rendering.

**Item media** resolves item icon URLs — equipment API responses only carry a media reference, not the render-CDN file path (#41). Resolved URLs are cached with key `bbguild_wow_item_icon_{item_id}`.

## Error Handling

The API returns structured error responses:
```json
{ "code": 401, "type": "BLZWEBAPI00000401", "detail": "Unauthorized" }
```

| Code | Meaning | bbGuild Behavior |
|------|---------|------------------|
| 200 | Success | Data processed normally |
| 401 | Unauthorized | Token refreshed and request retried once |
| 403 | Forbidden | Marks armory as disabled, logs error |
| 404 | Not Found | Returns KO result; `sync_one_*()` marks character as unavailable |
| 429 | Rate Limited | Returns error |
| 500+ | Server Error | Returns KO result, logs error |

Errors are never cached — only 2xx responses are written to the response cache.

All SDK-layer errors throw `battlenet_api_exception` (extends `\RuntimeException`), which AJAX sync controllers catch and convert to JSON error responses.

## Configuration

### API Credentials

Set in ACP > bbGuild > Games > Edit World of Warcraft:

| Field | Description |
|-------|-------------|
| **Client ID** | Your Blizzard API client ID from [develop.battle.net/access/clients](https://develop.battle.net/access/clients) |
| **Client Secret** | Your Blizzard API client secret |
| **Locale** | Determines the language of API responses (e.g. `en_GB`, `de_DE`) |

### Region

Set per guild in ACP > bbGuild > Guilds > Edit:

| Region | API Base URL |
|--------|-------------|
| US | `https://us.api.blizzard.com/` |
| EU | `https://eu.api.blizzard.com/` |
| KR | `https://kr.api.blizzard.com/` |
| TW | `https://tw.api.blizzard.com/` |

### Minimum Armory Level

Set per guild — only characters at or above this level will be imported during guild sync.

## Files

| File | Purpose |
|------|---------|
| `game/wow_api.php` | Implements `game_api_interface`, orchestrates all API calls and sync logic |
| `api/battlenet.php` | Factory — creates resource instances per API type, edition-aware |
| `api/battlenet_resource.php` | Abstract base — OAuth 2.0 auth, caching, HTTP requests, namespace building |
| `api/battlenet_api_exception.php` | Catchable exception for SDK-layer errors (replaces `trigger_error()`) |
| `api/battlenet_guild.php` | Guild resource — `getGuild()`, `getRoster()`, `getAchievements()`, `getActivity()` |
| `api/battlenet_character.php` | Character resource — `getCharacter()`, `getCharacterMedia()`, `getCharacterSpecializations()`, `getCharacterEquipment()`, `getCharacterStatistics()`, `getCharacterProfessions()`, `getCharacterMythicKeystoneProfile()`, `getCharacterPvPSummary()`, `getCharacterAchievements()` |
| `api/battlenet_realm.php` | Realm resource — `getAllRealmStatus()`, `getRealmStatus()` |
| `api/battlenet_achievement.php` | Achievement resource — `getAchievementDetail()` |
| `api/battlenet_achievement_category.php` | Achievement category resource — `getCategoryIndex()`, `getCategoryDetail()` |
| `api/battlenet_achievement_media.php` | Achievement media resource — `getAchievementMedia()` |
| `api/battlenet_static_data.php` | Static data resource — `getPlayableClasses()`, `getPlayableRaces()`, `getEmblemMedia()`, `getBorderMedia()`, `getItemMedia()` |
| `sync/character_sync_handler.php` | Implements bbGuild core's `character_sync_interface`, delegates to `wow_api::sync_character()` (#362) |
| `cron/task/sync_guild.php` | Scheduled roster + activity feed sync (#11/#10) |
