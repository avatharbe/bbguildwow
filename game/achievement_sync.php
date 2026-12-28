<?php
/**
 * Achievement sync service — Battle.net API sync logic extracted from
 * the former model/achievement God class (#66).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguildwow\api\battlenet;
use avathar\bbguild\model\games\game;
use avathar\bbguild\model\player\guilds;
use phpbb\language\language;

class achievement_sync
{
	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var \phpbb\cache\service */
	private $cache;

	/** @var api_credentials|null */
	private $credentials;

	/** @var string */
	private $edition = 'retail';

	public $bb_achievement_track_table;
	public $bb_achievement_table;
	public $bb_achievement_rewards_table;
	public $bb_criteria_track_table;
	public $bb_achievement_criteria_table;
	public $bb_relations_table;
	public $bb_guild_wow_table;
	public $bb_achievement_category_table;

	/** @var language|null */
	private $language;

	public function set_language(language $language): void
	{
		$this->language = $language;
	}

	public function set_credentials(api_credentials $credentials): void
	{
		$this->credentials = $credentials;
	}

	/** @param string $edition */
	public function setEdition(string $edition): void
	{
		$this->edition = $edition;
	}

	private const LANG_FALLBACK = array(
		'WOW_ACH_ARMORY_DISABLED_GAME'    => 'Armory is not enabled for this game. Enable it in ACP Game settings.',
		'WOW_ACH_ARMORY_DISABLED_GUILD'   => 'Armory is not enabled for this guild. Enable it in ACP Guild settings.',
		'WOW_ACH_CREDENTIALS_MISSING'     => 'Battle.net API credentials not configured. Set Client ID and Secret in ACP Game settings.',
		'WOW_ACH_GUILD_SLUG_EMPTY'        => 'Guild realm or name is empty (realm="%s", name="%s"). Check guild settings.',
		'WOW_ACH_API_ERROR_DETAIL'        => 'API error %d: %s',
		'WOW_ACH_UNKNOWN_SHORT'           => 'Unknown',
		'WOW_ACH_EMPTY_RESPONSE_HTTP'     => 'Empty response (HTTP %s)',
		'WOW_ACH_GUILD_NOT_FOUND_DETAIL'  => '%s. Could not find guild "%s" on realm "%s" (region: %s). Request URL: %s',
		'WOW_ACH_API_EMPTY_RESPONSE'      => 'Achievements API returned empty response (HTTP %s). %s URL: %s',
		'WOW_ACH_UNKNOWN_ERROR'           => 'Unknown error',
		'WOW_ACH_API_ERROR'               => 'Achievements API error %d: %s. URL: %s',
		'WOW_ACH_NO_ACHIEVEMENTS_ARRAY'   => 'API response has no achievements array. Response keys: %s',
		'WOW_ACH_SYNCED_RESULT'           => 'Synced %d achievements, fetched details for %d.',
		'WOW_ACH_REMAINING_DETAILS'       => ' %d achievements still need details — click "Load from API" again to fetch more.',
		'WOW_ACH_CAT_ARMORY_DISABLED'     => 'Armory is not enabled for this game.',
		'WOW_ACH_CAT_CREDENTIALS_MISSING' => 'Battle.net API credentials not configured.',
		'WOW_ACH_CAT_API_ERROR'           => 'Category index API error: %s',
		'WOW_ACH_CAT_SYNCED_RESULT'       => 'Synced %d categories, inserted %d new achievements, mapped %d.',
		'WOW_ACH_CAT_REMAINING'           => ' %d achievements still need category mapping — click "Sync Categories" again.',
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

	public function __construct(
		\phpbb\db\driver\driver_interface $db,
		\phpbb\cache\service $cache,
		$bb_achievement_track_table, $bb_achievement_table,
		$bb_achievement_rewards_table, $bb_criteria_track_table, $bb_achievement_criteria_table,
		$bb_relations_table, $bb_guild_wow_table, $bb_achievement_category_table)
	{
		$this->db = $db;
		$this->cache = $cache;
		$this->bb_achievement_track_table = $bb_achievement_track_table;
		$this->bb_achievement_table = $bb_achievement_table;
		$this->bb_achievement_rewards_table = $bb_achievement_rewards_table;
		$this->bb_criteria_track_table = $bb_criteria_track_table;
		$this->bb_achievement_criteria_table = $bb_achievement_criteria_table;
		$this->bb_relations_table = $bb_relations_table;
		$this->bb_guild_wow_table = $bb_guild_wow_table;
		$this->bb_achievement_category_table = $bb_achievement_category_table;
	}

	/**
	 * Sync guild achievements from the Battle.net Game Data API.
	 *
	 * @param guilds $Guild
	 * @param game   $game
	 * @return array Result with 'success' (bool), 'message' (string), 'count' (int)
	 */
	public function setAchievements(guilds $Guild, game $game): array
	{
		$db = $this->db;

		if (!$game->getArmoryEnabled())
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_ARMORY_DISABLED_GAME'), 'count' => 0);
		}

		if (!$Guild->isArmoryEnabled())
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_ARMORY_DISABLED_GUILD'), 'count' => 0);
		}

		$region = $Guild->getRegion();
		if (empty($region))
		{
			$region = $this->credentials ? $this->credentials->get_default_region() : '';
		}

		if (!$this->credentials || !$this->credentials->is_configured())
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_CREDENTIALS_MISSING'), 'count' => 0);
		}

		$realm_slug = $this->make_slug($Guild->getRealm());
		$name_slug = $this->make_slug($Guild->getName());

		if (empty($realm_slug) || empty($name_slug))
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_GUILD_SLUG_EMPTY', $Guild->getRealm(), $Guild->getName()), 'count' => 0);
		}

		$api = $this->credentials->create_battlenet('guild', $region, 3600, $this->edition);

		$guild_response = $api->guild->getGuild($realm_slug, $name_slug);
		$guild_data = isset($guild_response['response']) ? $guild_response['response'] : array();

		if (empty($guild_data) || !is_array($guild_data) || isset($guild_data['code']))
		{
			$http_code = isset($guild_response['response_headers']['http_code']) ? $guild_response['response_headers']['http_code'] : 'unknown';
			$request_url = isset($guild_response['request_url']) ? $guild_response['request_url'] : 'unknown';
			$error_detail = '';
			if (isset($guild_data['code']))
			{
				$error_detail = $this->lang('WOW_ACH_API_ERROR_DETAIL', $guild_data['code'], isset($guild_data['detail']) ? $guild_data['detail'] : $this->lang('WOW_ACH_UNKNOWN_SHORT'));
			}
			else
			{
				$error_detail = $this->lang('WOW_ACH_EMPTY_RESPONSE_HTTP', $http_code);
			}
			unset($api);
			return array('success' => false, 'message' => $this->lang(
				'WOW_ACH_GUILD_NOT_FOUND_DETAIL',
				$error_detail, $Guild->getName(), $Guild->getRealm(), $region, $request_url
			), 'count' => 0);
		}

		$response = $api->guild->getAchievements($realm_slug, $name_slug);
		unset($api);

		$data = isset($response['response']) ? $response['response'] : array();

		$achiev_url = isset($response['request_url']) ? $response['request_url'] : 'unknown';
		if (empty($data) || !is_array($data))
		{
			$http_code = isset($response['response_headers']['http_code']) ? $response['response_headers']['http_code'] : 'unknown';
			$error = isset($response['error']) ? $response['error'] : '';
			return array('success' => false, 'message' => $this->lang('WOW_ACH_API_EMPTY_RESPONSE', $http_code, $error, $achiev_url), 'count' => 0);
		}

		if (isset($data['code']))
		{
			$detail = isset($data['detail']) ? $data['detail'] : $this->lang('WOW_ACH_UNKNOWN_ERROR');
			return array('success' => false, 'message' => $this->lang('WOW_ACH_API_ERROR', $data['code'], $detail, $achiev_url), 'count' => 0);
		}

		$db->sql_query('DELETE FROM ' . $this->bb_achievement_track_table . ' WHERE guild_id = ' . (int) $Guild->guildid);
		$db->sql_query('DELETE FROM ' . $this->bb_criteria_track_table . ' WHERE guild_id = ' . (int) $Guild->guildid);

		$achievements = isset($data['achievements']) ? $data['achievements'] : array();

		if (empty($achievements))
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_NO_ACHIEVEMENTS_ARRAY', implode(', ', array_keys($data))), 'count' => 0);
		}

		$track_rows = array();

		foreach ($achievements as $entry)
		{
			$achievement_id = isset($entry['achievement']['id']) ? (int) $entry['achievement']['id'] : 0;
			if ($achievement_id === 0)
			{
				continue;
			}

			$completed_ts = isset($entry['completed_timestamp']) ? (int) $entry['completed_timestamp'] : 0;

			$track_rows[] = array(
				'guild_id'               => (int) $Guild->guildid,
				'player_id'              => 0,
				'achievement_id'         => $achievement_id,
				'achievements_completed' => $completed_ts,
			);
		}

		if (!empty($track_rows))
		{
			$db->sql_multi_insert($this->bb_achievement_track_table, $track_rows);
		}

		if (isset($data['total_points']))
		{
			$db->sql_query('UPDATE ' . $this->bb_guild_wow_table . ' SET achievementpoints = ' . (int) $data['total_points'] .
				' WHERE guild_id = ' . (int) $Guild->guildid);
		}

		$track_count = count($track_rows);

		$this->ensure_achievement_stubs($game->game_id, $achievements);

		$time_start = time();
		$time_limit = 20;

		$sql = 'SELECT id FROM ' . $this->bb_achievement_table .
			" WHERE game_id = '" . $db->sql_escape($game->game_id) . "'" .
			" AND icon = ''" .
			' ORDER BY id';
		$result = $db->sql_query($sql);

		$incomplete_ids = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$incomplete_ids[] = (int) $row['id'];
		}
		$db->sql_freeresult($result);

		$detail_api = null;
		if (!empty($incomplete_ids))
		{
			$detail_api = $this->credentials->create_battlenet('achievement', $region, 3600, $this->edition);
		}

		$detail_count = 0;
		foreach ($incomplete_ids as $achievement_id)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			$detail = $this->fetch_achievement_detail_from($detail_api, $achievement_id);
			if ($detail !== false)
			{
				$this->update_achievement_detail($detail);
				$detail_count++;
			}
		}
		unset($detail_api);

		$sql = 'SELECT COUNT(*) AS cnt FROM ' . $this->bb_achievement_table .
			" WHERE game_id = '" . $db->sql_escape($game->game_id) . "'" .
			" AND icon = ''";
		$result = $db->sql_query($sql);
		$remaining = (int) $db->sql_fetchfield('cnt');
		$db->sql_freeresult($result);

		$message = $this->lang('WOW_ACH_SYNCED_RESULT', $track_count, $detail_count);
		if ($remaining > 0)
		{
			$message .= $this->lang('WOW_ACH_REMAINING_DETAILS', $remaining);
		}

		return array(
			'success' => true,
			'message' => $message,
			'count'   => $track_count,
		);
	}

	/**
	 * Store one character's completed achievements from API data.
	 *
	 * @param string $game_id
	 * @param int    $player_id
	 * @param array  $data Parsed response from getCharacterAchievements()
	 * @return array{success: bool, count: int}
	 */
	public function set_player_achievements(string $game_id, int $player_id, array $data): array
	{
		$achievements = isset($data['achievements']) ? $data['achievements'] : array();
		if (empty($achievements))
		{
			return array('success' => false, 'count' => 0);
		}

		$this->db->sql_query('DELETE FROM ' . $this->bb_achievement_track_table . ' WHERE player_id = ' . $player_id);

		$track_rows = array();
		foreach ($achievements as $entry)
		{
			$achievement_id = isset($entry['achievement']['id']) ? (int) $entry['achievement']['id'] : 0;
			if ($achievement_id === 0)
			{
				continue;
			}

			$track_rows[] = array(
				'guild_id'               => 0,
				'player_id'              => $player_id,
				'achievement_id'         => $achievement_id,
				'achievements_completed' => isset($entry['completed_timestamp']) ? (int) $entry['completed_timestamp'] : 0,
			);
		}

		if (!empty($track_rows))
		{
			$this->db->sql_multi_insert($this->bb_achievement_track_table, $track_rows);
			$this->ensure_achievement_stubs($game_id, $achievements);
		}

		return array('success' => true, 'count' => count($track_rows));
	}

	/**
	 * Insert minimal achievement-catalog rows for any achievement id
	 * referenced by an API response that isn't already in the catalog table.
	 *
	 * @param string $game_id
	 * @param array  $achievements Raw achievements array from API response
	 */
	private function ensure_achievement_stubs(string $game_id, array $achievements): void
	{
		$db = $this->db;

		$existing_ids = array();
		$sql = 'SELECT id FROM ' . $this->bb_achievement_table . " WHERE game_id = '" . $db->sql_escape($game_id) . "'";
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			$existing_ids[(int) $row['id']] = true;
		}
		$db->sql_freeresult($result);

		$stub_rows = array();
		foreach ($achievements as $entry)
		{
			$aid = isset($entry['achievement']['id']) ? (int) $entry['achievement']['id'] : 0;
			if ($aid > 0 && !isset($existing_ids[$aid]))
			{
				$stub_rows[] = array(
					'id'          => $aid,
					'game_id'     => $game_id,
					'title'       => isset($entry['achievement']['name']) ? $entry['achievement']['name'] : '',
					'points'      => 0,
					'description' => '',
					'icon'        => '',
					'factionid'   => 2,
					'reward'      => '',
				);
				$existing_ids[$aid] = true;
			}
		}

		if (!empty($stub_rows))
		{
			$db->sql_multi_insert($this->bb_achievement_table, $stub_rows);
		}
	}

	private function collect_criteria(array $criteria_data, int $guild_id, array &$rows): void
	{
		$criteria_id = isset($criteria_data['id']) ? (int) $criteria_data['id'] : 0;
		if ($criteria_id > 0)
		{
			$rows[] = array(
				'guild_id'           => (int) $guild_id,
				'player_id'          => 0,
				'criteria_id'        => $criteria_id,
				'criteria_quantity'   => isset($criteria_data['amount']) ? (int) $criteria_data['amount'] : 0,
				'criteria_timestamp' => isset($criteria_data['completed_timestamp']) ? (int) $criteria_data['completed_timestamp'] : 0,
				'criteria_created'   => isset($criteria_data['created_timestamp']) ? (int) $criteria_data['created_timestamp'] : 0,
			);
		}

		if (isset($criteria_data['child_criteria']) && is_array($criteria_data['child_criteria']))
		{
			foreach ($criteria_data['child_criteria'] as $child)
			{
				$this->collect_criteria($child, $guild_id, $rows);
			}
		}
	}

	/**
	 * Fetch achievement detail from the static Game Data API.
	 *
	 * @param int  $achievement_id
	 * @param game $game
	 * @return array|false
	 */
	public function fetch_achievement_detail(int $achievement_id, game $game)
	{
		$region = $game->getRegion();
		$api = $this->credentials->create_battlenet('achievement', $region, 3600, $this->edition);
		$response = $api->achievement->getAchievementDetail($achievement_id);
		unset($api);

		$data = isset($response['response']) ? $response['response'] : null;
		if (!isset($data) || !is_array($data) || isset($data['code']))
		{
			return false;
		}

		return $data;
	}

	/**
	 * Fetch achievement detail using an existing API instance.
	 *
	 * @param battlenet $api
	 * @param int       $achievement_id
	 * @return array|false
	 */
	private function fetch_achievement_detail_from(battlenet $api, int $achievement_id)
	{
		$response = $api->achievement->getAchievementDetail($achievement_id);

		$data = isset($response['response']) ? $response['response'] : null;
		if (!isset($data) || !is_array($data) || isset($data['code']))
		{
			return false;
		}

		if ($api->achievement_media !== null)
		{
			$media_response = $api->achievement_media->getAchievementMedia($achievement_id);
			$media_data = isset($media_response['response']) ? $media_response['response'] : null;
			if (is_array($media_data) && !isset($media_data['code']) && isset($media_data['assets']))
			{
				$data['media']['assets'] = $media_data['assets'];
			}
		}

		return $data;
	}

	private function insert_achievement(string $game_id, array $data): void
	{
		$db = $this->db;

		$id = isset($data['id']) ? (int) $data['id'] : 0;
		if ($id === 0)
		{
			return;
		}

		$title = isset($data['name']) ? $data['name'] : '';
		$points = isset($data['points']) ? (int) $data['points'] : 0;
		$description = isset($data['description']) ? $data['description'] : '';
		$reward = isset($data['reward_description']) ? $data['reward_description'] : '';

		$icon = '';
		if (isset($data['media']['assets']) && is_array($data['media']['assets']))
		{
			foreach ($data['media']['assets'] as $asset)
			{
				if (isset($asset['key']) && $asset['key'] === 'icon' && isset($asset['value']))
				{
					$icon = pathinfo(basename($asset['value']), PATHINFO_FILENAME);
					break;
				}
			}
		}

		$factionId = 2;
		if (isset($data['requirements']['faction']['type']))
		{
			$faction_type = strtoupper($data['requirements']['faction']['type']);
			if ($faction_type === 'ALLIANCE')
			{
				$factionId = 0;
			}
			else if ($faction_type === 'HORDE')
			{
				$factionId = 1;
			}
		}

		$sql_ary = array(
			'id'          => $id,
			'game_id'     => $game_id,
			'title'       => $title,
			'points'      => $points,
			'description' => $description,
			'factionid'   => $factionId,
			'icon'        => $icon,
			'reward'      => $reward,
		);

		if (isset($data['category']['id']))
		{
			$sql_ary['category_id'] = (int) $data['category']['id'];
		}

		$db->sql_query('INSERT INTO ' . $this->bb_achievement_table . ' ' . $db->sql_build_array('INSERT', $sql_ary));
	}

	private function update_achievement_detail(array $data): void
	{
		$db = $this->db;

		$id = isset($data['id']) ? (int) $data['id'] : 0;
		if ($id === 0)
		{
			return;
		}

		$title = isset($data['name']) ? $data['name'] : '';
		$points = isset($data['points']) ? (int) $data['points'] : 0;
		$description = isset($data['description']) ? $data['description'] : '';
		$reward = isset($data['reward_description']) ? $data['reward_description'] : '';

		$icon = '';
		if (isset($data['media']['assets']) && is_array($data['media']['assets']))
		{
			foreach ($data['media']['assets'] as $asset)
			{
				if (isset($asset['key']) && $asset['key'] === 'icon' && isset($asset['value']))
				{
					$icon = pathinfo(basename($asset['value']), PATHINFO_FILENAME);
					break;
				}
			}
		}

		$factionId = 2;
		if (isset($data['requirements']['faction']['type']))
		{
			$faction_type = strtoupper($data['requirements']['faction']['type']);
			if ($faction_type === 'ALLIANCE')
			{
				$factionId = 0;
			}
			else if ($faction_type === 'HORDE')
			{
				$factionId = 1;
			}
		}

		$sql_ary = array(
			'title'       => $title,
			'points'      => $points,
			'description' => $description,
			'factionid'   => $factionId,
			'icon'        => $icon,
			'reward'      => $reward,
		);

		if (isset($data['category']['id']))
		{
			$sql_ary['category_id'] = (int) $data['category']['id'];
		}

		$db->sql_query('UPDATE ' . $this->bb_achievement_table .
			' SET ' . $db->sql_build_array('UPDATE', $sql_ary) .
			' WHERE id = ' . $id);
	}

	private function insert_criteria(array $data): void
	{
		$db = $this->db;

		if (!isset($data['criteria']) || !is_array($data['criteria']))
		{
			return;
		}

		$criteria_rows = array();
		$relation_rows = array();
		$this->flatten_criteria($data['criteria'], (int) $data['id'], $criteria_rows, $relation_rows, 0);

		if (!empty($criteria_rows))
		{
			$db->sql_multi_insert($this->bb_achievement_criteria_table, $criteria_rows);
		}

		if (!empty($relation_rows))
		{
			$db->sql_multi_insert($this->bb_relations_table, $relation_rows);
		}
	}

	private function flatten_criteria(array $node, int $achievement_id, array &$criteria_rows, array &$relation_rows, int $order): void
	{
		$db = $this->db;

		$criteria_id = isset($node['id']) ? (int) $node['id'] : 0;
		if ($criteria_id > 0)
		{
			$db->sql_query('DELETE FROM ' . $this->bb_achievement_criteria_table . ' WHERE criteria_id = ' . $criteria_id);

			$criteria_rows[] = array(
				'criteria_id' => $criteria_id,
				'description' => isset($node['description']) ? $node['description'] : '',
				'orderindex'  => $order,
				'max'         => isset($node['amount']) ? (int) $node['amount'] : 0,
			);

			$db->sql_query('DELETE FROM ' . $this->bb_relations_table .
				" WHERE attribute_id = 'ACH' AND rel_attr_id = 'CRI'" .
				" AND att_value = '" . $achievement_id . "'" .
				" AND rel_value = '" . $criteria_id . "'");

			$relation_rows[] = array(
				'attribute_id' => 'ACH',
				'rel_attr_id'  => 'CRI',
				'att_value'    => $achievement_id,
				'rel_value'    => $criteria_id,
			);
		}

		if (isset($node['child_criteria']) && is_array($node['child_criteria']))
		{
			foreach ($node['child_criteria'] as $idx => $child)
			{
				$this->flatten_criteria($child, $achievement_id, $criteria_rows, $relation_rows, $idx);
			}
		}
	}

	/**
	 * Sync achievement categories from the Battle.net Game Data API.
	 *
	 * @param game $game
	 * @return array
	 */
	public function syncCategories(game $game): array
	{
		$db = $this->db;

		if (!$game->getArmoryEnabled())
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_CAT_ARMORY_DISABLED'), 'count' => 0);
		}

		$region = $game->getRegion();

		if (!$this->credentials || !$this->credentials->is_configured())
		{
			return array('success' => false, 'message' => $this->lang('WOW_ACH_CAT_CREDENTIALS_MISSING'), 'count' => 0);
		}

		$api = $this->credentials->create_battlenet('achievement-category', $region, 3600, $this->edition);
		$response = $api->achievement_category->getCategoryIndex();
		$data = isset($response['response']) ? $response['response'] : null;

		if (!is_array($data) || isset($data['code']))
		{
			$detail = isset($data['detail']) ? $data['detail'] : $this->lang('WOW_ACH_UNKNOWN_ERROR');
			unset($api);
			return array('success' => false, 'message' => $this->lang('WOW_ACH_CAT_API_ERROR', $detail), 'count' => 0);
		}

		$categories = array();
		$character_scope = array();
		$existing_parent_of = array();

		$sql = 'SELECT id, parent_id, is_guild_category FROM ' . $this->bb_achievement_category_table .
			' WHERE game_id = \'' . $db->sql_escape($game->game_id) . '\'';
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			$cat_id = (int) $row['id'];
			$categories[$cat_id] = true;
			$existing_parent_of[$cat_id] = (int) $row['parent_id'];
			if (!$row['is_guild_category'])
			{
				$character_scope[$cat_id] = true;
			}
		}
		$db->sql_freeresult($result);

		$insert_rows = array();
		$order = 0;

		$root_cats = isset($data['root_categories']) ? $data['root_categories'] : (isset($data['categories']) ? $data['categories'] : array());
		foreach ($root_cats as $cat)
		{
			$cat_id = isset($cat['id']) ? (int) $cat['id'] : 0;
			if ($cat_id === 0)
			{
				continue;
			}
			$character_scope[$cat_id] = true;
			if (isset($categories[$cat_id]))
			{
				$order++;
				continue;
			}
			$insert_rows[] = array(
				'id'                 => $cat_id,
				'game_id'            => $game->game_id,
				'parent_id'          => 0,
				'name'               => isset($cat['name']) ? $cat['name'] : '',
				'display_order'      => $order++,
				'is_guild_category'  => 0,
			);
			$categories[$cat_id] = true;
		}

		foreach (array('guild_categories', 'character_categories') as $cat_group)
		{
			if (!isset($data[$cat_group]) || !is_array($data[$cat_group]))
			{
				continue;
			}
			foreach ($data[$cat_group] as $cat)
			{
				$cat_id = isset($cat['id']) ? (int) $cat['id'] : 0;
				if ($cat_id === 0 || isset($categories[$cat_id]))
				{
					continue;
				}
				$insert_rows[] = array(
					'id'                 => $cat_id,
					'game_id'            => $game->game_id,
					'parent_id'          => 0,
					'name'               => isset($cat['name']) ? $cat['name'] : '',
					'display_order'      => $order++,
					'is_guild_category'  => 1,
				);
				$categories[$cat_id] = true;
			}
		}

		if (!empty($insert_rows))
		{
			$db->sql_multi_insert($this->bb_achievement_category_table, $insert_rows);
		}

		$cat_count = count($categories);

		$parent_id_of = $existing_parent_of;
		foreach ($insert_rows as $row)
		{
			$parent_id_of[$row['id']] = $row['parent_id'];
		}

		$parent_ids = array();
		foreach ($parent_id_of as $id => $parent_id)
		{
			if ($parent_id > 0)
			{
				$parent_ids[$parent_id] = true;
			}
		}

		$leaf_ids = array();
		foreach ($parent_id_of as $id => $parent_id)
		{
			if (!isset($parent_ids[$id]))
			{
				$leaf_ids[] = $id;
			}
		}

		$already_mapped = array();
		$sql = 'SELECT category_id, COUNT(*) AS cnt FROM ' . $this->bb_achievement_table .
			" WHERE game_id = '" . $db->sql_escape($game->game_id) . "' AND category_id > 0" .
			' GROUP BY category_id';
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			$already_mapped[(int) $row['category_id']] = (int) $row['cnt'];
		}
		$db->sql_freeresult($result);

		$unmapped_leaves = array();
		$mapped_leaves = array();
		foreach ($leaf_ids as $leaf_id)
		{
			if (isset($already_mapped[$leaf_id]))
			{
				$mapped_leaves[] = $leaf_id;
			}
			else
			{
				$unmapped_leaves[] = $leaf_id;
			}
		}
		$ordered_leaves = array_merge($unmapped_leaves, $mapped_leaves);

		$existing_ids = array();
		$sql = 'SELECT id FROM ' . $this->bb_achievement_table;
		$result = $db->sql_query($sql);
		while ($row = $db->sql_fetchrow($result))
		{
			$existing_ids[(int) $row['id']] = true;
		}
		$db->sql_freeresult($result);

		$time_start = time();
		$time_limit = 20;
		$mapped_count = 0;
		$inserted_count = 0;

		foreach ($ordered_leaves as $leaf_id)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			$detail_response = $api->achievement_category->getCategoryDetail($leaf_id);
			$detail_data = isset($detail_response['response']) ? $detail_response['response'] : null;

			if (!is_array($detail_data) || isset($detail_data['code']))
			{
				continue;
			}

			$achievement_ids = array();
			$stub_rows = array();
			if (isset($detail_data['achievements']) && is_array($detail_data['achievements']))
			{
				foreach ($detail_data['achievements'] as $ach)
				{
					$aid = isset($ach['id']) ? (int) $ach['id'] : 0;
					if ($aid === 0)
					{
						continue;
					}
					$achievement_ids[] = $aid;

					if (!isset($existing_ids[$aid]))
					{
						$stub_rows[] = array(
							'id'          => $aid,
							'game_id'     => $game->game_id,
							'title'       => isset($ach['name']) ? $ach['name'] : '',
							'points'      => 0,
							'description' => '',
							'icon'        => '',
							'factionid'   => 2,
							'reward'      => '',
							'category_id' => (int) $leaf_id,
						);
						$existing_ids[$aid] = true;
					}
				}
			}

			if (!empty($stub_rows))
			{
				$db->sql_multi_insert($this->bb_achievement_table, $stub_rows);
				$inserted_count += count($stub_rows);
			}

			if (!empty($achievement_ids))
			{
				$db->sql_query('UPDATE ' . $this->bb_achievement_table .
					' SET category_id = ' . (int) $leaf_id .
					' WHERE ' . $db->sql_in_set('id', $achievement_ids) .
					' AND category_id <> ' . (int) $leaf_id);
				$mapped_count += count($achievement_ids);
			}

			if (isset($character_scope[$leaf_id]) && isset($detail_data['subcategories']) && is_array($detail_data['subcategories']))
			{
				$child_rows = array();
				$sub_order = 0;
				foreach ($detail_data['subcategories'] as $sub)
				{
					$sub_id = isset($sub['id']) ? (int) $sub['id'] : 0;
					if ($sub_id === 0 || isset($categories[$sub_id]))
					{
						continue;
					}
					$child_rows[] = array(
						'id'                => $sub_id,
						'game_id'           => $game->game_id,
						'parent_id'         => $leaf_id,
						'name'              => isset($sub['name']) ? $sub['name'] : '',
						'display_order'     => $sub_order++,
						'is_guild_category' => 0,
					);
					$categories[$sub_id] = true;
					$character_scope[$sub_id] = true;
				}

				if (!empty($child_rows))
				{
					$db->sql_multi_insert($this->bb_achievement_category_table, $child_rows);
					$cat_count += count($child_rows);
				}
			}
		}

		unset($api);

		$sql = 'SELECT COUNT(*) AS cnt FROM ' . $this->bb_achievement_table .
			" WHERE game_id = '" . $db->sql_escape($game->game_id) . "' AND category_id = 0";
		$result = $db->sql_query($sql);
		$unmapped_remaining = (int) $db->sql_fetchfield('cnt');
		$db->sql_freeresult($result);

		$message = $this->lang('WOW_ACH_CAT_SYNCED_RESULT', $cat_count, $inserted_count, $mapped_count);
		if ($unmapped_remaining > 0)
		{
			$message .= $this->lang('WOW_ACH_CAT_REMAINING', $unmapped_remaining);
		}

		return array(
			'success' => true,
			'message' => $message,
			'count'   => $cat_count,
		);
	}

	/**
	 * Create a URL-safe slug from a name.
	 *
	 * @param string $name
	 * @return string
	 */
	private function make_slug(string $name): string
	{
		$slug = trim($name);
		$slug = mb_strtolower($slug, 'UTF-8');
		$slug = str_replace(' ', '-', $slug);
		$slug = preg_replace('/[^\p{L}\p{N}\-]/u', '', $slug);
		$slug = preg_replace('/-+/', '-', $slug);
		return trim($slug, '-');
	}
}
