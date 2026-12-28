<?php
/**
 * Guild roster and rank sync.
 *
 * Synchronises guild members and ranks from Battle.net API roster data
 * into the bb_players and bb_ranks tables. Extracted from wow_api (#67).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use phpbb\language\language;

class roster_sync
{
	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var string */
	private $bb_players_table;

	/** @var string */
	private $bb_ranks_table;

	/**
	 * @var language|null Set via set_language().
	 */
	private $language;

	/**
	 * @var wow_api Used for get_player_armory_url() during roster updates.
	 */
	private $wow_api;

	public function __construct(\phpbb\db\driver\driver_interface $db, string $bb_players_table, string $bb_ranks_table, wow_api $wow_api)
	{
		$this->db = $db;
		$this->bb_players_table = $bb_players_table;
		$this->bb_ranks_table = $bb_ranks_table;
		$this->wow_api = $wow_api;
	}

	public function set_language(language $language): void
	{
		$this->language = $language;
	}

	/**
	 * Synchronise guild members: ranks + roster.
	 *
	 * @param array  $member_data Raw member array from Battle.net API
	 * @param int    $guild_id
	 * @param string $region
	 * @param int    $min_level
	 */
	public function sync_guild_members(array $member_data, int $guild_id, string $region, int $min_level): void
	{
		if (empty($member_data))
		{
			return;
		}

		$this->sync_wow_ranks($member_data, $guild_id);
		$this->update_wow_roster($member_data, $guild_id, $region, $min_level);
	}

	/**
	 * Synchronise WoW guild ranks from Battle.net API data.
	 *
	 * @param array $member_data Raw member array from Battle.net API
	 * @param int   $guild_id
	 */
	private function sync_wow_ranks(array $member_data, int $guild_id): void
	{
		$newranks = array();
		foreach ($member_data as $new)
		{
			$rank = (int) $new['rank'];
			if (!isset($newranks[$rank]))
			{
				$newranks[$rank] = 0;
			}
			$newranks[$rank]++;
		}
		ksort($newranks);

		$sql = 'SELECT rank_id FROM ' . $this->bb_ranks_table . '
				WHERE guild_id = ' . (int) $guild_id . ' AND rank_id < 90
				ORDER BY rank_id ASC';
		$result = $this->db->sql_query($sql);
		$oldranks = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$oldranks[(int) $row['rank_id']] = 0;
		}
		$this->db->sql_freeresult($result);

		$diff = array_diff_key($newranks, $oldranks);
		foreach ($diff as $rank_id => $count)
		{
			$sql = 'DELETE FROM ' . $this->bb_ranks_table . '
					WHERE rank_id = ' . (int) $rank_id . '
					AND guild_id = ' . (int) $guild_id;
			$this->db->sql_query($sql);

			$query = $this->db->sql_build_array('INSERT', array(
				'rank_id'     => (int) $rank_id,
				'rank_name'   => $this->lang('WOW_API_DEFAULT_RANK_NAME', $rank_id),
				'rank_hide'   => 0,
				'rank_prefix' => '',
				'rank_suffix' => '',
				'guild_id'    => (int) $guild_id,
			));
			$this->db->sql_query('INSERT INTO ' . $this->bb_ranks_table . $query);
		}
	}

	/**
	 * Update the WoW guild roster from Battle.net API data.
	 *
	 * @param array  $member_data Raw member array from Battle.net API
	 * @param int    $guild_id
	 * @param string $region
	 * @param int    $min_level
	 */
	private function update_wow_roster(array $member_data, int $guild_id, string $region, int $min_level): void
	{
		global $user, $phpbb_container;

		$phpbb_container->get('language')->add_lang('admin', 'avathar/bbguild');

		$sql = 'SELECT game_id FROM ' . $phpbb_container->getParameter('avathar.bbguild.tables.bb_guild') .
			' WHERE id = ' . (int) $guild_id;
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);
		$edition = wow_provider::edition_from_game_id(!empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow');
		$is_forever = ($edition === 'forever');
		$level_cap = isset(wow_provider::EDITION_LEVEL_CAP[$edition]) ? wow_provider::EDITION_LEVEL_CAP[$edition] : PHP_INT_MAX;

		$player_ids = array();
		$oldplayers = array();
		$newplayers = array();

		$guild_game_id = !empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow';

		$sql = 'SELECT player_name, player_id, player_realm FROM ' . $this->bb_players_table . '
				WHERE player_guild_id = ' . (int) $guild_id . '
				AND ' . wow_provider::wow_game_id_sql() . '
				ORDER BY player_name ASC';
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$oldplayers[] = $row['player_name'] . '-' . $row['player_realm'];
			$player_ids[bin2hex($row['player_name'] . '-' . $row['player_realm'])] = $row['player_id'];
		}
		$this->db->sql_freeresult($result);

		foreach ($member_data as $mb)
		{
			$char = $mb['character'];
			$char_name = $this->resolve_forever_character_name($char, $is_forever);
			$realm_slug = $this->resolve_roster_realm($char, $is_forever);
			$newplayers[] = $char_name . '-' . $realm_slug;
		}

		$to_add = array_diff($newplayers, $oldplayers);

		$this->db->sql_transaction('begin');

		foreach ($member_data as $mb)
		{
			$char = $mb['character'];
			$char_name = $this->resolve_forever_character_name($char, $is_forever);
			$realm_slug = $this->resolve_roster_realm($char, $is_forever);
			$player_key = $char_name . '-' . $realm_slug;
			$level = isset($char['level']) ? min((int) $char['level'], $level_cap) : 0;

			if (in_array($player_key, $to_add) && $level >= $min_level)
			{
				$class_id = isset($char['playable_class']['id']) ? (int) $char['playable_class']['id'] : 0;
				$race_id = isset($char['playable_race']['id']) ? (int) $char['playable_race']['id'] : 0;
				$armory_url = $this->wow_api->get_player_armory_url($char_name, $realm_slug, $region, $edition);

				$query = $this->db->sql_build_array('INSERT', array(
					'player_name'         => ucwords($char_name),
					'player_status'       => 1,
					'player_level'        => $level,
					'player_race_id'      => $race_id,
					'player_class_id'     => $class_id,
					'player_rank_id'      => isset($mb['rank']) ? (int) $mb['rank'] : 1,
					'player_role'         => 'NA',
					'player_realm'        => $realm_slug,
					'player_region'       => $region,
					'player_comment'      => sprintf($user->lang['ADMIN_ADD_PLAYER_SUCCESS'], $char_name, date('F j, Y, g:i a')),
					'player_joindate'     => time(),
					'player_outdate'      => mktime(0, 0, 0, 12, 31, 2030),
					'player_guild_id'     => (int) $guild_id,
					'player_gender_id'    => 0,
					'player_achiev'       => 0,
					'player_armory_url'   => $armory_url,
					'phpbb_user_id'       => 0,
					'game_id'             => $guild_game_id,
					'player_portrait_url' => '',
					'player_title'        => '',
					'last_update'         => time(),
				));
				$this->db->sql_query('INSERT INTO ' . $this->bb_players_table . $query);
			}
		}

		$to_update = array_intersect($newplayers, $oldplayers);
		foreach ($member_data as $mb)
		{
			$char = $mb['character'];
			$char_name = $this->resolve_forever_character_name($char, $is_forever);
			$realm_slug = $this->resolve_roster_realm($char, $is_forever);
			$player_key = $char_name . '-' . $realm_slug;

			if (in_array($player_key, $to_update))
			{
				$player_id = (int) $player_ids[bin2hex($player_key)];
				$class_id = isset($char['playable_class']['id']) ? (int) $char['playable_class']['id'] : 0;
				$race_id = isset($char['playable_race']['id']) ? (int) $char['playable_race']['id'] : 0;

				$sql_ary = array(
					'player_name'         => ucwords($char_name),
					'player_level'        => isset($char['level']) ? min((int) $char['level'], $level_cap) : 0,
					'player_race_id'      => $race_id,
					'player_realm'        => $realm_slug,
					'player_region'       => $region,
					'player_class_id'     => $class_id,
					'player_rank_id'      => (int) $mb['rank'],
					'player_guild_id'     => (int) $guild_id,
					'player_status'       => 1,
					'player_armory_url'   => $this->wow_api->get_player_armory_url($char_name, $realm_slug, $region, $edition),
					'last_update'         => time(),
				);

				$sql = 'UPDATE ' . $this->bb_players_table . '
						SET ' . $this->db->sql_build_array('UPDATE', $sql_ary) . '
						WHERE player_id = ' . $player_id;
				$this->db->sql_query($sql);
			}
		}

		$to_deactivate = array_diff($oldplayers, $newplayers);
		if (!empty($to_deactivate))
		{
			$departed_ids = array();
			foreach ($to_deactivate as $player_key)
			{
				$hex = bin2hex($player_key);
				if (isset($player_ids[$hex]))
				{
					$departed_ids[] = (int) $player_ids[$hex];
				}
			}

			if (!empty($departed_ids))
			{
				$sql = 'UPDATE ' . $this->bb_players_table . '
						SET player_status = 0, last_update = ' . time() . '
						WHERE ' . $this->db->sql_in_set('player_id', $departed_ids);
				$this->db->sql_query($sql);
			}
		}

		$this->db->sql_transaction('commit');
	}

	/**
	 * @param array $char
	 * @param bool  $is_forever
	 * @return string
	 */
	private function resolve_forever_character_name(array $char, bool $is_forever): string
	{
		$name = isset($char['name']) ? $char['name'] : '';
		if ($is_forever && isset($char['surname']) && $char['surname'] !== '')
		{
			return $name . '-' . $char['surname'];
		}
		return $name;
	}

	/**
	 * @param array $char
	 * @param bool  $is_forever
	 * @return string
	 */
	private function resolve_roster_realm(array $char, bool $is_forever): string
	{
		if ($is_forever)
		{
			return '';
		}
		return isset($char['realm']['slug']) ? $char['realm']['slug'] : 'unknown';
	}

	private const LANG_FALLBACK = array(
		'WOW_API_DEFAULT_RANK_NAME' => 'Rank%d',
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
