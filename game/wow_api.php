<?php
/**
 * WoW API adapter
 *
 * Implements game_api_interface by wrapping the Battle.net API classes.
 * Delegates sync orchestration to focused service classes (#67):
 *   - character_sync_service: batch + single-character sync
 *   - roster_sync: guild roster + rank sync
 *   - activity_sync: guild activity feed sync
 *   - equipment_parser: item parsing + icon resolution
 *   - emblem_renderer: guild crest GD rendering
 *
 * @package   bbguildwow v2.0
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguild\model\games\game_api_interface;
use avathar\bbguildwow\api\battlenet;
use avathar\bbguildwow\model\achievement;
use phpbb\language\language;

class wow_api implements game_api_interface
{
	/** Cache key for class ID→name map */
	const CACHE_KEY_CLASSES = 'bbguild_wow_playable_classes';

	/** Cache key for race ID→name map */
	const CACHE_KEY_RACES = 'bbguild_wow_playable_races';

	/** Cache TTL for static data: 7 days */
	const STATIC_CACHE_TTL = 604800;

	/** @var \phpbb\cache\service */
	private $cache;

	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var string */
	private $guild_wow_table;

	/** @var string */
	private $bb_players_table;

	/** @var string */
	private $bb_ranks_table;

	/** @var \phpbb\filesystem\filesystem */
	private $filesystem;

	/** @var language|null */
	private $language;

	/** @var achievement|null */
	private $achievement_model;

	/** @var emblem_renderer|null */
	private $emblem_renderer;

	/** @var equipment_parser|null */
	private $equipment_parser;

	/** @var character_sync_service|null */
	private $character_sync_service;

	/** @var roster_sync|null */
	private $roster_sync;

	/** @var activity_sync|null */
	private $activity_sync;

	public function __construct(\phpbb\cache\service $cache, \phpbb\db\driver\driver_interface $db, $guild_wow_table, $bb_players_table, $bb_ranks_table, \phpbb\filesystem\filesystem $filesystem)
	{
		$this->cache = $cache;
		$this->db = $db;
		$this->guild_wow_table = $guild_wow_table;
		$this->bb_players_table = $bb_players_table;
		$this->bb_ranks_table = $bb_ranks_table;
		$this->filesystem = $filesystem;
	}

	public function set_language(language $language): void
	{
		$this->language = $language;
	}

	public function set_achievement_model(achievement $achievement_model): void
	{
		$this->achievement_model = $achievement_model;
	}

	public function set_emblem_renderer(emblem_renderer $renderer): void
	{
		$this->emblem_renderer = $renderer;
	}

	public function set_equipment_parser(equipment_parser $parser): void
	{
		$this->equipment_parser = $parser;
	}

	public function set_character_sync_service(character_sync_service $service): void
	{
		$this->character_sync_service = $service;
	}

	public function set_roster_sync(roster_sync $sync): void
	{
		$this->roster_sync = $sync;
	}

	public function set_activity_sync(activity_sync $sync): void
	{
		$this->activity_sync = $sync;
	}

	// ───────── Language / i18n ─────────

	private const LANG_FALLBACK = array(
		'WOW_API_FACTION_ALLIANCE' => 'Alliance',
		'WOW_API_FACTION_HORDE'    => 'Horde',
	);

	private function lang(string $key, ...$args): string
	{
		if ($this->language !== null)
		{
			$this->language->add_lang('wow', 'avathar/bbguildwow');
			return $args ? $this->language->lang($key, ...$args) : $this->language->lang($key);
		}

		$fallback = self::LANG_FALLBACK[$key] ?? $key;
		return $args ? vsprintf($fallback, $args) : $fallback;
	}

	// ───────── API factory ─────────

	/**
	 * Create a Battle.net API facade.
	 *
	 * @param string $api      One of battlenet's supported API types
	 * @param string $region
	 * @param string $apikey
	 * @param string $locale
	 * @param string $privkey
	 * @param string $ext_path
	 * @param int    $cache_ttl
	 * @param string $edition
	 * @return battlenet
	 */
	protected function create_battlenet(string $api, string $region, string $apikey, string $locale, string $privkey, string $ext_path = '', int $cache_ttl = 3600, string $edition = 'retail'): battlenet
	{
		return new battlenet($api, $region, $apikey, $locale, $privkey, $ext_path, $this->cache, $cache_ttl, $edition);
	}

	// ───────── Utility helpers ─────────

	/**
	 * Convert a realm or guild name to a URL slug.
	 *
	 * @param string $name
	 * @return string
	 */
	public static function to_slug(string $name): string
	{
		$slug = mb_strtolower($name, 'UTF-8');
		$slug = str_replace("'", '', $slug);
		$slug = str_replace(' ', '-', $slug);
		$slug = preg_replace('/-+/', '-', $slug);
		return trim($slug, '-');
	}

	// ───────── game_api_interface: guild data ─────────

	/**
	 * @inheritdoc
	 */
	public function fetch_guild_data(string $guild_name, string $realm, string $region, array $params)
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$realm_slug = self::to_slug($realm);
		$name_slug = self::to_slug($guild_name);
		$edition = isset($params['edition']) ? $params['edition'] : 'retail';

		$api = $this->create_battlenet('guild', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$guild_data = $api->guild->getGuild($realm_slug, $name_slug);
		unset($api);

		$result = array();
		if (isset($guild_data['response']) && is_array($guild_data['response']))
		{
			$result = $guild_data['response'];
		}

		if (isset($guild_data['request_url']))
		{
			$result['_request_url'] = $guild_data['request_url'];
		}

		if (in_array('members', $params))
		{
			$api = $this->create_battlenet('guild', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
			$roster_data = $api->guild->getRoster($realm_slug, $name_slug);
			unset($api);

			if (isset($roster_data['response']['members']))
			{
				$result['members'] = $roster_data['response']['members'];
			}
		}

		$result['_region'] = $region;
		$result['_realm'] = $realm;
		$result['_realm_slug'] = $realm_slug;
		$result['_edition'] = $edition;
		$result['_locale'] = $game->get_apilocale();

		return $result;
	}

	/**
	 * Fetch guild activity feed from the Battle.net Guild Activity API.
	 *
	 * @param string $guild_name
	 * @param string $realm
	 * @param string $region
	 * @param string $edition
	 * @return array|false
	 */
	public function fetch_guild_activity(string $guild_name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$realm_slug = self::to_slug($realm);
		$name_slug = self::to_slug($guild_name);

		$api = $this->create_battlenet('guild', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$activity_data = $api->guild->getActivity($realm_slug, $name_slug);
		unset($api);

		if (!isset($activity_data['response']) || !is_array($activity_data['response']))
		{
			return false;
		}

		return $activity_data['response'];
	}

	/**
	 * @inheritdoc
	 */
	public function process_guild_data(array $raw_data, array $params): array
	{
		$result = array();

		$result['achievementpoints'] = isset($raw_data['achievement_points']) ? (int) $raw_data['achievement_points'] : 0;
		$result['level'] = 0;

		$result['battlegroup'] = '';
		if (isset($raw_data['ruleset']['name']))
		{
			$locale = $raw_data['_locale'] ?? 'en_GB';
			$result['battlegroup'] = $raw_data['ruleset']['name'][$locale]
				?? $raw_data['ruleset']['name']['en_GB']
				?? $raw_data['ruleset']['name']['en_US']
				?? '';
		}

		$faction = 2;
		if (isset($raw_data['faction']['type']))
		{
			if ($raw_data['faction']['type'] === 'ALLIANCE')
			{
				$faction = 1;
				$result['faction'] = 1;
				$result['faction_name'] = $this->lang('WOW_API_FACTION_ALLIANCE');
			}
			else if ($raw_data['faction']['type'] === 'HORDE')
			{
				$faction = 2;
				$result['faction'] = 2;
				$result['faction_name'] = $this->lang('WOW_API_FACTION_HORDE');
			}
		}

		$result['guildarmoryurl'] = '';
		$edition = $raw_data['_edition'] ?? 'retail';
		if (isset($raw_data['name']))
		{
			$region = $raw_data['_region'] ?? '';
			$guild_slug = self::to_slug($raw_data['name']);
			if ($edition === 'forever')
			{
				$result['guildarmoryurl'] = sprintf('https://worldofwarcraft.blizzard.com/en-%s/forever/%s/armory/guild/%s', $region, $region, $guild_slug);
			}
			else if ($edition === 'retail')
			{
				$realm_slug = $raw_data['_realm_slug'] ?? self::to_slug($raw_data['_realm'] ?? '');
				$result['guildarmoryurl'] = sprintf('https://worldofwarcraft.blizzard.com/en-%s/guild/%s/%s/%s', $region, $region, $realm_slug, $guild_slug);
			}
		}

		$result['emblempath'] = '';
		if (isset($raw_data['crest']) && $this->emblem_renderer !== null)
		{
			$region = $raw_data['_region'] ?? '';
			$guild_name = $raw_data['name'] ?? '';
			$realm = $raw_data['_realm'] ?? '';
			$result['emblempath'] = $this->emblem_renderer->create_emblem($raw_data['crest'], $faction, $guild_name, $realm, $region);
		}

		$result['members'] = isset($raw_data['members']) ? $raw_data['members'] : array();
		$result['playercount'] = count($result['members']);

		return $result;
	}

	/**
	 * Delegates to activity_sync service.
	 */
	public function sync_guild_activity(int $guild_id, array $activities): array
	{
		global $phpbb_container;
		$news_table = $phpbb_container->getParameter('avathar.bbguild.tables.bb_news');
		return $this->activity_sync->sync_guild_activity($guild_id, $activities, $news_table);
	}

	/**
	 * @inheritdoc
	 */
	public function sync_guild_members(array $member_data, int $guild_id, string $region, int $min_level): void
	{
		$this->roster_sync->sync_guild_members($member_data, $guild_id, $region, $min_level);
	}

	/**
	 * @inheritdoc
	 */
	public function save_guild_extension(int $guild_id, array $processed): void
	{
		$row = array(
			'guild_id'           => $guild_id,
			'battlegroup'        => isset($processed['battlegroup']) ? $processed['battlegroup'] : '',
			'level'              => isset($processed['level']) ? $processed['level'] : 0,
			'achievementpoints'  => isset($processed['achievementpoints']) ? $processed['achievementpoints'] : 0,
			'guildarmoryurl'     => isset($processed['guildarmoryurl']) ? $processed['guildarmoryurl'] : '',
		);

		$sql = 'SELECT guild_id FROM ' . $this->guild_wow_table . ' WHERE guild_id = ' . (int) $guild_id;
		$result = $this->db->sql_query($sql);
		$exists = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if ($exists)
		{
			$update = $row;
			unset($update['guild_id']);
			$query = $this->db->sql_build_array('UPDATE', $update);
			$this->db->sql_query('UPDATE ' . $this->guild_wow_table . ' SET ' . $query . ' WHERE guild_id = ' . (int) $guild_id);
		}
		else
		{
			$query = $this->db->sql_build_array('INSERT', $row);
			$this->db->sql_query('INSERT INTO ' . $this->guild_wow_table . $query);
		}
	}

	/**
	 * @inheritdoc
	 */
	public function requires_api_key(): bool
	{
		return true;
	}

	// ───────── game_api_interface: character data ─────────

	/**
	 * @inheritdoc
	 */
	public function fetch_character_data(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$realm_slug = self::to_slug($realm);

		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getCharacter($realm_slug, $name);
		unset($api);

		if (isset($data['response']))
		{
			return $data['response'];
		}

		return false;
	}

	/**
	 * @inheritdoc
	 */
	public function get_player_armory_url(string $name, string $realm, string $region, string $edition = 'retail'): string
	{
		if ($edition === 'forever')
		{
			return sprintf('https://worldofwarcraft.blizzard.com/en-%s/forever/%s/armory/character/%s', $region, $region, mb_strtolower($name, 'UTF-8'));
		}

		if ($edition !== 'retail')
		{
			return '';
		}
		$realm_slug = self::to_slug($realm);
		return sprintf('https://worldofwarcraft.blizzard.com/en-%s/character/%s/%s/%s', $region, $region, $realm_slug, mb_strtolower($name, 'UTF-8'));
	}

	/**
	 * @inheritdoc
	 */
	public function get_player_portrait_url(array $player_data): string
	{
		if (isset($player_data['player_portrait_url']) && !empty($player_data['player_portrait_url']))
		{
			return $player_data['player_portrait_url'];
		}

		return '';
	}

	// ───────── Character fetch methods (WoW-specific, not in interface) ─────────

	public function fetch_character_stats(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getCharacterStatistics(self::to_slug($realm), $name);
		unset($api);

		if (isset($data['response']) && !isset($data['response']['code']))
		{
			return $data['response'];
		}

		return false;
	}

	public function fetch_character_professions(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getCharacterProfessions(self::to_slug($realm), $name);
		unset($api);

		if (isset($data['response']) && !isset($data['response']['code']))
		{
			return $data['response'];
		}

		return false;
	}

	public function fetch_character_talents(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getCharacterSpecializations(self::to_slug($realm), $name);
		unset($api);

		if (isset($data['response']) && !isset($data['response']['code']))
		{
			return $data['response'];
		}

		return false;
	}

	public function fetch_mythic_keystone_profile(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getMythicKeystoneProfile(self::to_slug($realm), $name);
		unset($api);

		if (isset($data['response']) && !isset($data['response']['code']))
		{
			return $data['response'];
		}

		return false;
	}

	public function fetch_pvp_summary(string $name, string $realm, string $region, string $edition = 'retail')
	{
		global $phpbb_container;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->character->getPvPSummary(self::to_slug($realm), $name);
		unset($api);

		if (isset($data['response']) && !isset($data['response']['code']))
		{
			return $data['response'];
		}

		return false;
	}

	// ───────── Sync delegates (to character_sync_service) ─────────

	public function sync_portraits(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		return $this->character_sync_service->sync_portraits($guild_id, $region, $apikey, $locale, $privkey, $edition);
	}

	public function sync_specs(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		return $this->character_sync_service->sync_specs($guild_id, $region, $apikey, $locale, $privkey, $edition);
	}

	public function sync_equipment(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		return $this->character_sync_service->sync_equipment($guild_id, $region, $apikey, $locale, $privkey, $edition);
	}

	public function sync_achievements(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		return $this->character_sync_service->sync_achievements($guild_id, $region, $apikey, $locale, $privkey, $edition);
	}

	public function sync_character(array $player_row): bool
	{
		return $this->character_sync_service->sync_character($player_row);
	}

	// ───────── Equipment parser delegate ─────────

	public function parse_equipped_item(array $item): array
	{
		return $this->equipment_parser->parse_equipped_item($item);
	}

	// ───────── Static data lookups ─────────

	public function get_playable_classes(string $region, string $edition = 'retail'): array
	{
		$cache_key = self::CACHE_KEY_CLASSES . '_' . $edition . '_' . $region;
		$cached = $this->cache->get($cache_key);
		if ($cached !== false)
		{
			return $cached;
		}

		global $phpbb_container;
		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return array();
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('playable-data', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->static_data->getPlayableClasses();
		unset($api);

		$map = array();
		if (isset($data['response']['classes']))
		{
			foreach ($data['response']['classes'] as $class)
			{
				if (isset($class['id']) && isset($class['name']))
				{
					$map[(int) $class['id']] = $class['name'];
				}
			}
		}

		if (!empty($map))
		{
			$this->cache->put($cache_key, $map, self::STATIC_CACHE_TTL);
		}

		return $map;
	}

	public function get_playable_races(string $region, string $edition = 'retail'): array
	{
		$cache_key = self::CACHE_KEY_RACES . '_' . $edition . '_' . $region;
		$cached = $this->cache->get($cache_key);
		if ($cached !== false)
		{
			return $cached;
		}

		global $phpbb_container;
		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return array();
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('playable-data', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);
		$data = $api->static_data->getPlayableRaces();
		unset($api);

		$map = array();
		if (isset($data['response']['races']))
		{
			foreach ($data['response']['races'] as $race)
			{
				if (isset($race['id']) && isset($race['name']))
				{
					$map[(int) $race['id']] = $race['name'];
				}
			}
		}

		if (!empty($map))
		{
			$this->cache->put($cache_key, $map, self::STATIC_CACHE_TTL);
		}

		return $map;
	}

	// ───────── Credential loading ─────────

	/**
	 * Load WoW game record from the database to get API credentials.
	 *
	 * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
	 * @return \avathar\bbguild\model\games\game|null
	 */
	protected function get_game_from_db($container)
	{
		try
		{
			$user = $container->get('user');
			$container->get('language')->add_lang('admin', 'avathar/bbguild');

			$game = new \avathar\bbguild\model\games\game(
				$container->get('dbal.conn'),
				$container->get('cache.driver'),
				$container->get('config'),
				$user,
				$container->get('ext.manager'),
				$container->getParameter('avathar.bbguild.tables.bb_classes'),
				$container->getParameter('avathar.bbguild.tables.bb_races'),
				$container->getParameter('avathar.bbguild.tables.bb_language'),
				$container->getParameter('avathar.bbguild.tables.bb_factions'),
				$container->getParameter('avathar.bbguild.tables.bb_games')
			);
			$game->game_id = 'wow';
			$game->get_game();
			return $game;
		}
		catch (\Exception $e)
		{
			return null;
		}
	}

	/**
	 * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
	 * @return string
	 */
	protected function get_ext_path($container)
	{
		$ext_manager = $container->get('ext.manager');
		return $ext_manager->get_extension_path('avathar/bbguild', true);
	}
}
