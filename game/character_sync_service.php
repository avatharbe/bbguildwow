<?php
/**
 * Character sync service.
 *
 * Handles batch and single-character sync of specs, profiles, equipment,
 * portraits, and achievements from the Battle.net API. Extracted from
 * wow_api (#67).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguildwow\api\battlenet;
use avathar\bbguildwow\model\achievement;
use phpbb\language\language;

class character_sync_service
{
	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var string */
	private $bb_players_table;

	/** @var \phpbb\filesystem\filesystem */
	private $filesystem;

	/** @var equipment_parser */
	private $equipment_parser;

	/** @var language|null */
	private $language;

	/** @var achievement|null */
	private $achievement_model;

	public function __construct(
		\phpbb\db\driver\driver_interface $db,
		string $bb_players_table,
		\phpbb\filesystem\filesystem $filesystem,
		equipment_parser $equipment_parser
	)
	{
		$this->db = $db;
		$this->bb_players_table = $bb_players_table;
		$this->filesystem = $filesystem;
		$this->equipment_parser = $equipment_parser;
	}

	public function set_language(language $language): void
	{
		$this->language = $language;
	}

	public function set_achievement_model(achievement $achievement_model): void
	{
		$this->achievement_model = $achievement_model;
	}

	/**
	 * Create a Battle.net API facade.
	 *
	 * @param string $api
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
		global $phpbb_container;
		return new battlenet($api, $region, $apikey, $locale, $privkey, $ext_path, $phpbb_container->get('cache'), $cache_ttl, $edition);
	}

	// ───────── Batch sync methods (ACP-triggered, time-budgeted) ─────────

	/**
	 * @param int    $guild_id
	 * @param string $region
	 * @param string $apikey
	 * @param string $locale
	 * @param string $privkey
	 * @param string $edition
	 * @return array Result with 'success', 'message', 'count'
	 */
	public function sync_portraits(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		global $phpbb_root_path, $phpbb_container;

		$upload_path = $phpbb_container->get('config')['upload_path'];
		$portrait_rel = $upload_path . '/bbguildwow/portraits/';
		$portrait_dir = $phpbb_root_path . $portrait_rel;
		$this->ensure_dir($portrait_dir);

		$sql = 'SELECT player_id, player_name, player_realm, player_region
			FROM ' . $this->bb_players_table . '
			WHERE player_guild_id = ' . $guild_id . '
				AND game_id = \'wow\'
				AND player_status = 1
				AND (player_portrait_url = \'\'
					OR player_portrait_url IS NULL
					OR player_portrait_url LIKE \'http%\'
					OR player_render_url = \'\'
					OR player_render_url IS NULL)
			ORDER BY player_id';
		$result = $this->db->sql_query($sql);

		$players = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$players[] = $row;
		}
		$this->db->sql_freeresult($result);

		if (empty($players))
		{
			return array('success' => true, 'message' => $this->lang('WOW_API_PORTRAITS_UP_TO_DATE'), 'count' => 0);
		}

		$api = $this->create_battlenet('character', $region, $apikey, $locale, $privkey, '', 3600, $edition);

		$time_start = time();
		$time_limit = 20;
		$fetched = 0;
		$failed = 0;
		$errors = array();

		foreach ($players as $player)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			if ($edition === 'forever')
			{
				$player['player_realm'] = '';
			}
			$outcome = $this->sync_one_portrait($player, $api, $portrait_dir, $portrait_rel, $upload_path, $phpbb_root_path);

			if ($outcome['success'])
			{
				$fetched++;
			}
			else
			{
				$errors[$outcome['error_code']][] = $player['player_name'];
				$failed++;

				if ($outcome['stop_batch'])
				{
					break;
				}
			}
		}

		unset($api);

		$remaining = count($players) - $fetched - $failed;
		$message = $this->lang('WOW_API_PORTRAITS_FETCHED', $fetched);
		if (!empty($errors))
		{
			$parts = array();
			foreach ($errors as $code => $names)
			{
				$parts[] = sprintf('%s: %s', $this->error_label($code), implode(', ', $names));
			}
			$message .= $this->lang('WOW_API_BATCH_FAILED', $failed, implode('; ', $parts));
		}
		if ($remaining > 0)
		{
			$message .= $this->lang('WOW_API_BATCH_REMAINING', $remaining);
		}

		return array('success' => true, 'message' => $message, 'count' => $fetched, 'errors' => $errors);
	}

	/**
	 * @param int    $guild_id
	 * @param string $region
	 * @param string $apikey
	 * @param string $locale
	 * @param string $privkey
	 * @param string $edition
	 * @return array Result with 'success', 'message', 'count'
	 */
	public function sync_specs(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		$sql = 'SELECT player_id, player_name, player_realm
			FROM ' . $this->bb_players_table . '
			WHERE player_guild_id = ' . $guild_id . '
				AND game_id = \'wow\'
				AND player_status = 1
				AND (player_spec = \'\' OR player_spec IS NULL)
			ORDER BY player_id';
		$result = $this->db->sql_query($sql);

		$players = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$players[] = $row;
		}
		$this->db->sql_freeresult($result);

		if (empty($players))
		{
			return array('success' => true, 'message' => $this->lang('WOW_API_SPECS_UP_TO_DATE'), 'count' => 0);
		}

		$api = $this->create_battlenet('character', $region, $apikey, $locale, $privkey, '', 3600, $edition);

		$time_start = time();
		$time_limit = 20;
		$fetched = 0;
		$failed = 0;
		$errors = array();

		foreach ($players as $player)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			if ($edition === 'forever')
			{
				$player['player_realm'] = '';
			}
			$outcome = $this->sync_one_specs($player, $api);

			if ($outcome['success'])
			{
				$fetched++;
			}
			else
			{
				$errors[$outcome['error_code']][] = $player['player_name'];
				$failed++;

				if ($outcome['stop_batch'])
				{
					break;
				}
			}
		}

		unset($api);

		$remaining = count($players) - $fetched - $failed;
		$message = $this->lang('WOW_API_SPECS_FETCHED', $fetched);
		if (!empty($errors))
		{
			$parts = array();
			foreach ($errors as $code => $names)
			{
				$parts[] = sprintf('%s: %s', $this->error_label($code), implode(', ', $names));
			}
			$message .= $this->lang('WOW_API_BATCH_FAILED', $failed, implode('; ', $parts));
		}
		if ($remaining > 0)
		{
			$message .= $this->lang('WOW_API_BATCH_REMAINING', $remaining);
		}

		return array('success' => true, 'message' => $message, 'count' => $fetched, 'errors' => $errors);
	}

	/**
	 * @param int    $guild_id
	 * @param string $region
	 * @param string $apikey
	 * @param string $locale
	 * @param string $privkey
	 * @param string $edition
	 * @return array Result with 'success', 'message', 'count'
	 */
	public function sync_equipment(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		global $phpbb_container;

		$equipment_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_equipment');
		$stat_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_item_stat');
		$stale_threshold = time() - 86400;

		$sql = 'SELECT p.player_id, p.player_name, p.player_realm, p.player_region
			FROM ' . $this->bb_players_table . ' p
			LEFT JOIN ' . $equipment_table . ' e
				ON e.player_id = p.player_id AND e.slot_type = \'HEAD\'
			WHERE p.player_guild_id = ' . $guild_id . '
				AND p.game_id = \'wow\'
				AND p.player_status = 1
				AND (e.player_id IS NULL OR e.last_update < ' . $stale_threshold . ')
			ORDER BY p.player_id';
		$result = $this->db->sql_query($sql);

		$players = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$players[] = $row;
		}
		$this->db->sql_freeresult($result);

		if (empty($players))
		{
			return array('success' => true, 'message' => $this->lang('WOW_API_EQUIPMENT_UP_TO_DATE'), 'count' => 0);
		}

		$api = $this->create_battlenet('character', $region, $apikey, $locale, $privkey, '', 3600, $edition);

		$time_start = time();
		$time_limit = 20;
		$fetched = 0;
		$failed = 0;
		$errors = array();

		foreach ($players as $player)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			if ($edition === 'forever')
			{
				$player['player_realm'] = '';
			}
			$outcome = $this->sync_one_equipment($player, $api, $equipment_table, $stat_table);

			if ($outcome['success'])
			{
				$fetched++;
			}
			else
			{
				$errors[$outcome['error_code']][] = $player['player_name'];
				$failed++;

				if ($outcome['stop_batch'])
				{
					break;
				}
			}
		}

		unset($api);

		$remaining = count($players) - $fetched - $failed;
		$message = $this->lang('WOW_API_EQUIPMENT_FETCHED', $fetched);
		if (!empty($errors))
		{
			$parts = array();
			foreach ($errors as $code => $names)
			{
				$parts[] = sprintf('%s: %s', $this->error_label($code), implode(', ', $names));
			}
			$message .= $this->lang('WOW_API_BATCH_FAILED', $failed, implode('; ', $parts));
		}
		if ($remaining > 0)
		{
			$message .= $this->lang('WOW_API_BATCH_REMAINING', $remaining);
		}

		return array('success' => true, 'message' => $message, 'count' => $fetched, 'errors' => $errors);
	}

	/**
	 * @param int    $guild_id
	 * @param string $region
	 * @param string $apikey
	 * @param string $locale
	 * @param string $privkey
	 * @param string $edition
	 * @return array Result with 'success', 'message', 'count'
	 */
	public function sync_achievements(int $guild_id, string $region, string $apikey, string $locale, string $privkey, string $edition = 'retail'): array
	{
		global $phpbb_container;

		$track_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_achievement_track');

		$sql = 'SELECT p.player_id, p.player_name, p.player_realm
			FROM ' . $this->bb_players_table . ' p
			WHERE p.player_guild_id = ' . $guild_id . '
				AND p.game_id = \'wow\'
				AND p.player_status = 1
				AND NOT EXISTS (
					SELECT 1 FROM ' . $track_table . ' ac WHERE ac.player_id = p.player_id
				)
			ORDER BY p.player_id';
		$result = $this->db->sql_query($sql);

		$players = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$players[] = $row;
		}
		$this->db->sql_freeresult($result);

		if (empty($players))
		{
			return array('success' => true, 'message' => $this->lang('WOW_API_ACHIEVEMENTS_UP_TO_DATE'), 'count' => 0);
		}

		$api = $this->create_battlenet('character', $region, $apikey, $locale, $privkey, '', 3600, $edition);

		$time_start = time();
		$time_limit = 20;
		$fetched = 0;
		$failed = 0;
		$errors = array();

		foreach ($players as $player)
		{
			if ((time() - $time_start) >= $time_limit)
			{
				break;
			}

			$outcome = $this->sync_one_achievements($player, $api);

			if ($outcome['success'])
			{
				$fetched++;
			}
			else
			{
				$errors[$outcome['error_code']][] = $player['player_name'];
				$failed++;

				if ($outcome['stop_batch'])
				{
					break;
				}
			}
		}

		unset($api);

		$remaining = count($players) - $fetched - $failed;
		$message = $this->lang('WOW_API_ACHIEVEMENTS_FETCHED', $fetched);
		if (!empty($errors))
		{
			$parts = array();
			foreach ($errors as $code => $names)
			{
				$parts[] = sprintf('%s: %s', $this->error_label($code), implode(', ', $names));
			}
			$message .= $this->lang('WOW_API_BATCH_FAILED', $failed, implode('; ', $parts));
		}
		if ($remaining > 0)
		{
			$message .= $this->lang('WOW_API_BATCH_REMAINING', $remaining);
		}

		return array('success' => true, 'message' => $message, 'count' => $fetched, 'errors' => $errors);
	}

	// ───────── Single-character sync (cron contract) ─────────

	/**
	 * Sync one character's specs, equipment, and portrait.
	 *
	 * @param array $player_row Full bb_players row
	 * @return bool
	 */
	public function sync_character(array $player_row): bool
	{
		global $phpbb_container, $phpbb_root_path;

		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$sql = 'SELECT game_id FROM ' . $phpbb_container->getParameter('avathar.bbguild.tables.bb_guild') .
			' WHERE id = ' . (int) $player_row['player_guild_id'];
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$edition = wow_provider::edition_from_game_id(!empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow');

		if ($edition === 'forever')
		{
			$player_row['player_realm'] = '';
		}

		$ext_path = $this->get_ext_path($phpbb_container);
		$api = $this->create_battlenet('character', $player_row['player_region'], $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path, 3600, $edition);

		$specs_outcome = $this->sync_one_specs($player_row, $api, false);
		if ($specs_outcome['stop_batch'])
		{
			unset($api);
			return false;
		}

		$profile_outcome = $this->sync_one_profile($player_row, $api, $edition);
		if ($profile_outcome['stop_batch'])
		{
			unset($api);
			return false;
		}

		$equipment_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_equipment');
		$stat_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_item_stat');
		$equipment_outcome = $this->sync_one_equipment($player_row, $api, $equipment_table, $stat_table, false);
		if ($equipment_outcome['stop_batch'])
		{
			unset($api);
			return false;
		}

		$upload_path = $phpbb_container->get('config')['upload_path'];
		$portrait_rel = $upload_path . '/bbguildwow/portraits/';
		$portrait_dir = $phpbb_root_path . $portrait_rel;
		$this->ensure_dir($portrait_dir);
		$portrait_outcome = $this->sync_one_portrait($player_row, $api, $portrait_dir, $portrait_rel, $upload_path, $phpbb_root_path, false);
		if ($portrait_outcome['stop_batch'])
		{
			unset($api);
			return false;
		}

		unset($api);

		return $specs_outcome['success'] && $equipment_outcome['success'] && $portrait_outcome['success'];
	}

	// ───────── Single-character sub-syncs ─────────

	/**
	 * @param array     $player
	 * @param battlenet $api
	 * @param bool      $mark_unavailable
	 * @return array{success: bool, error_code: string|int|null, stop_batch: bool}
	 */
	public function sync_one_specs(array $player, battlenet $api, bool $mark_unavailable = true): array
	{
		$response = $api->character->getCharacterSpecializations(
			$player['player_realm'],
			$player['player_name']
		);
		$data = isset($response['response']) ? $response['response'] : null;
		$http_code = isset($response['response_headers']['http_code']) ? (int) $response['response_headers']['http_code'] : 0;
		unset($response);

		if (!is_array($data) || isset($data['code']))
		{
			$error_code = isset($data['code']) ? (int) $data['code'] : $http_code;
			if ($error_code === 0)
			{
				$error_code = 'unknown';
			}

			if ($http_code === 404 && $mark_unavailable)
			{
				$this->db->sql_query('UPDATE ' . $this->bb_players_table .
					" SET player_spec = 'N/A'" .
					' WHERE player_id = ' . (int) $player['player_id']);
			}

			unset($data);
			return array('success' => false, 'error_code' => $error_code, 'stop_batch' => $http_code >= 500);
		}

		$spec_name = '';
		if (isset($data['active_specialization']['name']))
		{
			$spec_name = $data['active_specialization']['name'];
		}
		unset($data);

		$success = true;
		$error_code = null;
		if (empty($spec_name))
		{
			$spec_name = 'N/A';
			$success = false;
			$error_code = 'no_spec';
		}

		$this->db->sql_query('UPDATE ' . $this->bb_players_table .
			" SET player_spec = '" . $this->db->sql_escape($spec_name) . "'" .
			' WHERE player_id = ' . (int) $player['player_id']);

		return array('success' => $success, 'error_code' => $error_code, 'stop_batch' => false);
	}

	/**
	 * @param array     $player
	 * @param battlenet $api
	 * @param string    $edition
	 * @return array{success: bool, error_code: string|int|null, stop_batch: bool}
	 */
	public function sync_one_profile(array $player, battlenet $api, string $edition = 'retail'): array
	{
		$response = $api->character->getCharacter($player['player_realm'], $player['player_name']);
		$data = isset($response['response']) ? $response['response'] : null;
		$http_code = isset($response['response_headers']['http_code']) ? (int) $response['response_headers']['http_code'] : 0;

		if (!is_array($data) || isset($data['code']))
		{
			$error_code = isset($data['code']) ? (int) $data['code'] : $http_code;
			if ($error_code === 0)
			{
				$error_code = 'unknown';
			}

			return array('success' => false, 'error_code' => $error_code, 'stop_batch' => $http_code >= 500);
		}

		$updates = array();

		if (isset($data['gender']['type']))
		{
			$updates[] = 'player_gender_id = ' . (($data['gender']['type'] === 'FEMALE') ? 1 : 0);
		}

		if (isset($data['level']))
		{
			$level_cap = isset(wow_provider::EDITION_LEVEL_CAP[$edition]) ? wow_provider::EDITION_LEVEL_CAP[$edition] : PHP_INT_MAX;
			$updates[] = 'player_level = ' . min((int) $data['level'], $level_cap);
		}

		if ($edition === 'forever' && isset($data['ruleset']['name']))
		{
			$ruleset_name = $data['ruleset']['name']['en_GB']
				?? $data['ruleset']['name']['en_US']
				?? '';
			if ($ruleset_name !== '')
			{
				$updates[] = "player_realm = '" . $this->db->sql_escape($ruleset_name) . "'";
			}
		}

		if (!empty($updates))
		{
			$this->db->sql_query('UPDATE ' . $this->bb_players_table .
				' SET ' . implode(', ', $updates) .
				' WHERE player_id = ' . (int) $player['player_id']);
		}

		return array('success' => true, 'error_code' => null, 'stop_batch' => false);
	}

	/**
	 * @param array     $player
	 * @param battlenet $api
	 * @param string    $equipment_table
	 * @param string    $stat_table
	 * @param bool      $mark_unavailable
	 * @return array{success: bool, error_code: string|int|null, stop_batch: bool}
	 */
	public function sync_one_equipment(array $player, battlenet $api, string $equipment_table, string $stat_table, bool $mark_unavailable = true): array
	{
		$response = $api->character->getCharacterEquipment(
			$player['player_realm'],
			$player['player_name']
		);
		$data = isset($response['response']) ? $response['response'] : null;
		$http_code = isset($response['response_headers']['http_code']) ? (int) $response['response_headers']['http_code'] : 0;
		unset($response);

		if (!is_array($data) || isset($data['code']) || !isset($data['equipped_items']))
		{
			$error_code = isset($data['code']) ? (int) $data['code'] : $http_code;
			if ($error_code === 0)
			{
				$error_code = 'unknown';
			}

			if ($http_code === 404 && $mark_unavailable)
			{
				$player_id = (int) $player['player_id'];
				$this->db->sql_query('DELETE FROM ' . $equipment_table . ' WHERE player_id = ' . $player_id . " AND slot_type = 'HEAD'");
				$this->db->sql_query('INSERT INTO ' . $equipment_table . ' ' . $this->db->sql_build_array('INSERT', array(
					'player_id'   => $player_id,
					'slot_type'   => 'HEAD',
					'item_id'     => 0,
					'item_name'   => '',
					'item_level'  => 0,
					'quality'     => '',
					'icon_url'    => '',
					'last_update' => time(),
				)));
			}

			unset($data);
			return array('success' => false, 'error_code' => $error_code, 'stop_batch' => $http_code >= 500);
		}

		$now = time();
		$player_id = (int) $player['player_id'];

		$this->db->sql_query('DELETE FROM ' . $equipment_table . ' WHERE player_id = ' . $player_id);
		$this->db->sql_query('DELETE FROM ' . $stat_table . ' WHERE player_id = ' . $player_id);

		foreach ($data['equipped_items'] as $item)
		{
			$parsed = $this->equipment_parser->parse_equipped_item($item);
			if ($parsed['slot_type'] === '')
			{
				continue;
			}

			$parsed['equipment']['icon_url'] = $this->equipment_parser->resolve_item_icon_url((int) $parsed['equipment']['item_id'], $player['player_region']);

			$sql_ary = array_merge(
				array('player_id' => $player_id, 'slot_type' => $parsed['slot_type'], 'last_update' => $now),
				$parsed['equipment']
			);
			$this->db->sql_query('INSERT INTO ' . $equipment_table . ' ' . $this->db->sql_build_array('INSERT', $sql_ary));

			foreach ($parsed['stats'] as $stat)
			{
				$stat_ary = array(
					'player_id'  => $player_id,
					'slot_type'  => $parsed['slot_type'],
					'stat_type'  => $stat['stat_type'],
					'stat_value' => (int) $stat['stat_value'],
				);
				$this->db->sql_query('INSERT INTO ' . $stat_table . ' ' . $this->db->sql_build_array('INSERT', $stat_ary));
			}
		}
		unset($data);

		return array('success' => true, 'error_code' => null, 'stop_batch' => false);
	}

	/**
	 * @param array     $player
	 * @param battlenet $api
	 * @param string    $portrait_dir
	 * @param string    $portrait_rel
	 * @param string    $upload_path
	 * @param string    $phpbb_root_path
	 * @param bool      $mark_unavailable
	 * @return array{success: bool, error_code: string|int|null, stop_batch: bool}
	 */
	public function sync_one_portrait(array $player, battlenet $api, string $portrait_dir, string $portrait_rel, string $upload_path, string $phpbb_root_path, bool $mark_unavailable = true): array
	{
		$response = $api->character->getCharacterMedia($player['player_realm'], $player['player_name']);
		$data = isset($response['response']) ? $response['response'] : null;
		$http_code = isset($response['response_headers']['http_code']) ? (int) $response['response_headers']['http_code'] : 0;
		unset($response);

		if (!is_array($data) || isset($data['code']))
		{
			$error_code = isset($data['code']) ? (int) $data['code'] : $http_code;
			if ($error_code === 0)
			{
				$error_code = 'unknown';
			}

			if ($http_code === 404 && $mark_unavailable)
			{
				$this->db->sql_query('UPDATE ' . $this->bb_players_table .
					" SET player_portrait_url = 'N/A'" .
					' WHERE player_id = ' . (int) $player['player_id']);
			}

			unset($data);
			return array('success' => false, 'error_code' => $error_code, 'stop_batch' => $http_code >= 500);
		}

		$avatar_url = '';
		$render_url = '';
		if (isset($data['assets']) && is_array($data['assets']))
		{
			foreach ($data['assets'] as $asset)
			{
				if (isset($asset['key']) && isset($asset['value']))
				{
					if ($asset['key'] === 'avatar')
					{
						$avatar_url = $asset['value'];
					}
					else if ($asset['key'] === 'main-raw')
					{
						$render_url = $asset['value'];
					}
				}
			}
		}
		unset($data);

		if (empty($avatar_url))
		{
			return array('success' => false, 'error_code' => 'no_avatar', 'stop_batch' => false);
		}

		$local_path = $this->download_portrait($avatar_url, $portrait_dir, $portrait_rel, (int) $player['player_id']);
		$stored_url = !empty($local_path) ? $local_path : $avatar_url;

		$render_rel = $upload_path . '/bbguildwow/renders/';
		$render_dir = $phpbb_root_path . $render_rel;
		$this->ensure_dir($render_dir);
		$stored_render = '';
		if (!empty($render_url))
		{
			$render_local = $this->download_portrait($render_url, $render_dir, $render_rel, (int) $player['player_id']);
			$stored_render = !empty($render_local) ? $render_local : $render_url;
		}

		$sql_update = "SET player_portrait_url = '" . $this->db->sql_escape($stored_url) . "'";
		if (!empty($stored_render))
		{
			$sql_update .= ", player_render_url = '" . $this->db->sql_escape($stored_render) . "'";
		}
		$this->db->sql_query('UPDATE ' . $this->bb_players_table . ' ' . $sql_update .
			' WHERE player_id = ' . (int) $player['player_id']);

		return array('success' => true, 'error_code' => null, 'stop_batch' => false);
	}

	/**
	 * @param array     $player
	 * @param battlenet $api
	 * @return array{success: bool, error_code: string|int|null, stop_batch: bool}
	 */
	public function sync_one_achievements(array $player, battlenet $api): array
	{
		$response = $api->character->getCharacterAchievements(
			$player['player_realm'],
			$player['player_name']
		);
		$data = isset($response['response']) ? $response['response'] : null;
		$http_code = isset($response['response_headers']['http_code']) ? (int) $response['response_headers']['http_code'] : 0;
		unset($response);

		if (!is_array($data) || isset($data['code']))
		{
			$error_code = isset($data['code']) ? (int) $data['code'] : $http_code;
			if ($error_code === 0)
			{
				$error_code = 'unknown';
			}

			unset($data);
			return array('success' => false, 'error_code' => $error_code, 'stop_batch' => $http_code >= 500);
		}

		if ($this->achievement_model === null)
		{
			unset($data);
			return array('success' => false, 'error_code' => 'unknown', 'stop_batch' => true);
		}

		$this->achievement_model->setGameId('wow');
		$result = $this->achievement_model->set_player_achievements((int) $player['player_id'], $data);
		unset($data);

		return array('success' => $result['success'], 'error_code' => $result['success'] ? null : 'unknown', 'stop_batch' => false);
	}

	// ───────── Private helpers ─────────

	private function error_label($code): string
	{
		$keys = array(
			404         => 'WOW_API_ERR_404',
			403         => 'WOW_API_ERR_403',
			500         => 'WOW_API_ERR_500',
			502         => 'WOW_API_ERR_502',
			503         => 'WOW_API_ERR_503',
			504         => 'WOW_API_ERR_504',
			'no_avatar' => 'WOW_API_ERR_NO_AVATAR',
			'no_spec'   => 'WOW_API_ERR_NO_SPEC',
			'unknown'   => 'WOW_API_ERR_UNKNOWN',
		);

		if (isset($keys[$code]))
		{
			return $this->lang($keys[$code]);
		}

		return $this->lang('WOW_API_ERR_HTTP_CODE', $code);
	}

	private function download_portrait(string $url, string $portrait_dir, string $portrait_rel, int $player_id): string
	{
		$image_data = @file_get_contents($url);
		if ($image_data === false || strlen($image_data) < 100)
		{
			return '';
		}

		$filename = $player_id . '.jpg';
		$local_file = $portrait_dir . $filename;

		if (!$this->write_file($local_file, $image_data))
		{
			return '';
		}

		return $portrait_rel . $filename;
	}

	private function ensure_dir(string $dir): void
	{
		if ($this->filesystem->exists($dir))
		{
			return;
		}

		try
		{
			$this->filesystem->mkdir($dir, 0755);
		}
		catch (\phpbb\filesystem\exception\filesystem_exception $e)
		{
			// best-effort
		}
	}

	private function write_file(string $path, string $content): bool
	{
		try
		{
			$this->filesystem->dump_file($path, $content);
			return true;
		}
		catch (\phpbb\filesystem\exception\filesystem_exception $e)
		{
			return false;
		}
	}

	/**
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

	private const LANG_FALLBACK = array(
		'WOW_API_PORTRAITS_UP_TO_DATE' => 'All player portraits are up to date.',
		'WOW_API_PORTRAITS_FETCHED'    => 'Fetched %d portraits.',
		'WOW_API_SPECS_UP_TO_DATE'     => 'All player specs are up to date.',
		'WOW_API_SPECS_FETCHED'        => 'Fetched %d specs.',
		'WOW_API_EQUIPMENT_UP_TO_DATE' => 'All player equipment is up to date.',
		'WOW_API_EQUIPMENT_FETCHED'    => 'Fetched equipment for %d players.',
		'WOW_API_ACHIEVEMENTS_UP_TO_DATE' => 'All player achievements are up to date.',
		'WOW_API_ACHIEVEMENTS_FETCHED'    => 'Fetched achievements for %d players.',
		'WOW_API_BATCH_FAILED'         => ' %d failed [%s].',
		'WOW_API_BATCH_REMAINING'      => ' %d remaining.',
		'WOW_API_ERR_404'              => '404 Not Found',
		'WOW_API_ERR_403'              => '403 Forbidden',
		'WOW_API_ERR_500'              => '500 Server Error',
		'WOW_API_ERR_502'              => '502 Bad Gateway',
		'WOW_API_ERR_503'              => '503 Service Unavailable',
		'WOW_API_ERR_504'              => '504 Gateway Timeout',
		'WOW_API_ERR_NO_AVATAR'        => 'No avatar data',
		'WOW_API_ERR_NO_SPEC'          => 'No spec data',
		'WOW_API_ERR_UNKNOWN'          => 'Unknown error',
		'WOW_API_ERR_HTTP_CODE'        => 'HTTP %s',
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
}
