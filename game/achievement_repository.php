<?php
/**
 * Achievement repository — database query methods extracted from the
 * former model/achievement God class (#66).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguildwow\model\achievement;
use phpbb\language\language;

class achievement_repository
{
	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var \phpbb\cache\service */
	private $cache;

	/** @var \avathar\bbguild\model\admin\util */
	private $util;

	public $bb_achievement_track_table;
	public $bb_achievement_table;
	public $bb_achievement_rewards_table;
	public $bb_criteria_track_table;
	public $bb_achievement_criteria_table;
	public $bb_relations_table;
	public $bb_guild_wow_table;
	public $bb_achievement_category_table;

	/**
	 * @var language|null
	 */
	private $language;

	public function set_language(language $language): void
	{
		$this->language = $language;
	}

	private const LANG_FALLBACK = array(
		'WOW_ACHIEVEMENTS_UNCATEGORIZED' => 'Uncategorized',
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
		\avathar\bbguild\model\admin\util $util,
		$bb_achievement_track_table, $bb_achievement_table,
		$bb_achievement_rewards_table, $bb_criteria_track_table, $bb_achievement_criteria_table,
		$bb_relations_table, $bb_guild_wow_table, $bb_achievement_category_table)
	{
		$this->db = $db;
		$this->cache = $cache;
		$this->util = $util;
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
	 * Load a single achievement with its criteria, rewards and tracking info.
	 *
	 * @param string $game_id
	 * @param int    $id
	 * @return achievement|null Populated entity, or null if not found.
	 */
	public function get_achievement(string $game_id, int $id): ?achievement
	{
		$db = $this->db;

		$sql_array = array(
			'SELECT' => '
			a.id   AS achievement_id,
			a.game_id,
			a.title,
			a.points,
			a.description,
			a.icon,
			a.factionid,
			a.reward,
			ac.achievements_completed,
			r2.rel_value      AS rewards_item_id ,
			w.description     AS rewardsdescription,
			w.rewards_item_id AS rewards_item_id,
			w.itemlevel       AS itemlevel,
			w.quality         AS quality,
			r1.rel_value      AS criteria_id,
			c.description     AS criteriadescription,
			c.orderindex      AS criteriaorder,
			c.max             AS criteriamax,
			ct.criteria_quantity,
			ct.criteria_timestamp,
			ct.criteria_created ',
			'FROM' => array(
				$this->bb_achievement_table => 'a',
				$this->bb_achievement_track_table => 'ac',
			),
			'LEFT_JOIN' => array(
				array(
					'FROM'  => array($this->bb_relations_table => 'r2'),
					'ON'    => "  a.id = r2.att_value AND r2.attribute_id = 'ACH' AND r2.rel_attr_id = 'REW' ",
				),
				array(
					'FROM'  => array($this->bb_achievement_rewards_table => 'w'),
					'ON'    => " w.rewards_item_id = r2.rel_value ",
				),
				array(
					'FROM'  => array($this->bb_relations_table => 'r1'),
					'ON'    => " a.id = r1.att_value AND r1.attribute_id = 'ACH' AND r1.rel_attr_id = 'CRI' ",
				),
				array(
					'FROM'  => array($this->bb_achievement_criteria_table => 'c'),
					'ON'    => " c.criteria_id = r1.rel_value ",
				),
				array(
					'FROM'  => array($this->bb_criteria_track_table => 'ct'),
					'ON'    => " ct.criteria_id = c.criteria_id AND ct.guild_id = ac.guild_id ",
				)),
			'WHERE' => 'a.id = ac.achievement_id AND a.id = ' . (int) $id . " AND a.game_id = '" . $db->sql_escape($game_id) . "'",
		);

		$sql = $db->sql_build_query('SELECT', $sql_array);
		$result = $db->sql_query($sql);
		$row = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);

		if (!$row)
		{
			return null;
		}

		$entity = new achievement();
		$entity->from_row($row);
		return $entity;
	}

	/**
	 * Get tracked achievements from the local database (paginated).
	 *
	 * @param int    $start
	 * @param string $game_id
	 * @param int    $guild_id
	 * @param int    $player_id
	 * @param bool   $completed_only
	 * @param string $default_order
	 * @return array [achievements_array, current_order, total_count]
	 */
	public function get_tracked_achievements($start, string $game_id, $guild_id, $player_id = 0, $completed_only = false, $default_order = '0.0')
	{
		$db = $this->db;
		$per_page = 15;

		if ((int) $player_id > 0)
		{
			$owner_filter = 'ac.player_id = ' . (int) $player_id;
		}
		else
		{
			$owner_filter = 'ac.guild_id = ' . (int) $guild_id;
		}

		if ($completed_only)
		{
			$owner_filter .= ' AND ac.achievements_completed > 0';
		}

		$sql = 'SELECT COUNT(*) AS total
			FROM ' . $this->bb_achievement_track_table . ' ac
			INNER JOIN ' . $this->bb_achievement_table . ' a ON a.id = ac.achievement_id
			WHERE ' . $owner_filter . '
				AND a.game_id = \'' . $db->sql_escape($game_id) . '\'';
		$result = $db->sql_query($sql);
		$achievcount = (int) $db->sql_fetchfield('total');
		$db->sql_freeresult($result);

		$sort_order = array(
			0 => array('a.id', 'a.id desc'),
			1 => array('a.title', 'a.title desc'),
			2 => array('a.description', 'a.description desc'),
			3 => array('a.points', 'a.points desc'),
			4 => array('ac.achievements_completed', 'ac.achievements_completed desc'),
		);
		$current_order = $this->util->switch_order($sort_order, \avathar\bbguild\model\admin\constants::URI_ORDER, $default_order);

		$sql = 'SELECT a.id AS achievement_id, a.game_id, a.title, a.points,
				a.description, a.icon, a.factionid, a.reward,
				ac.achievements_completed, ac.guild_id, ac.player_id
			FROM ' . $this->bb_achievement_track_table . ' ac
			INNER JOIN ' . $this->bb_achievement_table . ' a ON a.id = ac.achievement_id
			WHERE ' . $owner_filter . '
				AND a.game_id = \'' . $db->sql_escape($game_id) . '\'
			ORDER BY ' . $current_order['sql'];
		$result = $db->sql_query_limit($sql, $per_page, $start);

		$achievements = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$achievements[] = array(
				'achievement_id'         => $row['achievement_id'],
				'guild_id'               => $row['guild_id'],
				'player_id'              => $row['player_id'],
				'game_id'                => $row['game_id'],
				'title'                  => $row['title'],
				'points'                 => $row['points'],
				'description'            => $row['description'],
				'icon'                   => $row['icon'],
				'factionId'              => $row['factionid'],
				'reward'                 => $row['reward'],
				'achievements_completed' => $row['achievements_completed'],
			);
		}
		$db->sql_freeresult($result);

		return array($achievements, $current_order, $achievcount);
	}

	/**
	 * Get per-root-category achievement progress for a guild.
	 *
	 * @param int $guild_id
	 * @return array
	 */
	public function getCategoryProgress(int $guild_id): array
	{
		$db = $this->db;

		$sql = 'SELECT ac.id, ac.name, ac.display_order,
				COUNT(a.id) AS total_count,
				SUM(CASE WHEN at.achievements_completed > 0 THEN 1 ELSE 0 END) AS completed_count,
				SUM(a.points) AS total_points,
				COALESCE(SUM(CASE WHEN at.achievements_completed > 0 THEN a.points ELSE 0 END), 0) AS earned_points
			FROM ' . $this->bb_achievement_category_table . ' ac
			INNER JOIN ' . $this->bb_achievement_category_table . ' child
				ON (child.parent_id = ac.id OR child.id = ac.id)
			INNER JOIN ' . $this->bb_achievement_table . ' a
				ON a.category_id = child.id AND a.game_id = \'wow\'
			LEFT JOIN ' . $this->bb_achievement_track_table . ' at
				ON at.achievement_id = a.id AND at.guild_id = ' . (int) $guild_id . '
			WHERE ac.parent_id = 0 AND ac.game_id = \'wow\'
			GROUP BY ac.id, ac.name, ac.display_order
			ORDER BY ac.display_order';
		$result = $db->sql_query($sql);

		$categories = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$categories[] = array(
				'id'              => (int) $row['id'],
				'name'            => $row['name'],
				'display_order'   => (int) $row['display_order'],
				'total_count'     => (int) $row['total_count'],
				'completed_count' => (int) $row['completed_count'],
				'total_points'    => (int) $row['total_points'],
				'earned_points'   => (int) $row['earned_points'],
			);
		}
		$db->sql_freeresult($result);

		return $categories;
	}

	/**
	 * Character-scope achievement categories for a game.
	 *
	 * @param string $game_id
	 * @return array id => ['id', 'name', 'parent_id', 'display_order']
	 */
	private function get_character_category_tree(string $game_id): array
	{
		$db = $this->db;

		$sql = 'SELECT id, name, parent_id, display_order FROM ' . $this->bb_achievement_category_table .
			' WHERE game_id = \'' . $db->sql_escape($game_id) . '\' AND is_guild_category = 0' .
			' ORDER BY display_order';
		$result = $db->sql_query($sql);

		$categories = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$categories[(int) $row['id']] = array(
				'id'            => (int) $row['id'],
				'name'          => $row['name'],
				'parent_id'     => (int) $row['parent_id'],
				'display_order' => (int) $row['display_order'],
			);
		}
		$db->sql_freeresult($result);

		return $categories;
	}

	/**
	 * Per-category achievement totals for a player.
	 *
	 * @param string $game_id
	 * @param int    $player_id
	 * @return array category_id => ['total_count', 'completed_count', 'total_points', 'earned_points']
	 */
	private function get_player_category_totals(string $game_id, int $player_id): array
	{
		$db = $this->db;

		$sql = 'SELECT a.category_id,
				COUNT(*) AS total_count,
				SUM(CASE WHEN at.achievements_completed > 0 THEN 1 ELSE 0 END) AS completed_count,
				SUM(a.points) AS total_points,
				COALESCE(SUM(CASE WHEN at.achievements_completed > 0 THEN a.points ELSE 0 END), 0) AS earned_points
			FROM ' . $this->bb_achievement_table . ' a
			INNER JOIN ' . $this->bb_achievement_category_table . ' cat
				ON cat.id = a.category_id AND cat.is_guild_category = 0
			LEFT JOIN ' . $this->bb_achievement_track_table . ' at
				ON at.achievement_id = a.id AND at.player_id = ' . $player_id . '
			WHERE a.game_id = \'' . $db->sql_escape($game_id) . '\'
			GROUP BY a.category_id';
		$result = $db->sql_query($sql);

		$totals = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$totals[(int) $row['category_id']] = array(
				'total_count'     => (int) $row['total_count'],
				'completed_count' => (int) $row['completed_count'],
				'total_points'    => (int) $row['total_points'],
				'earned_points'   => (int) $row['earned_points'],
			);
		}
		$db->sql_freeresult($result);

		return $totals;
	}

	/**
	 * A player's completed achievements.
	 *
	 * @param string $game_id
	 * @param int    $player_id
	 * @return array
	 */
	private function get_player_completed_achievements(string $game_id, int $player_id): array
	{
		$db = $this->db;

		$sql = 'SELECT a.id, a.title, a.description, a.points, a.icon, a.category_id, ac.achievements_completed
			FROM ' . $this->bb_achievement_track_table . ' ac
			INNER JOIN ' . $this->bb_achievement_table . ' a ON a.id = ac.achievement_id
			LEFT JOIN ' . $this->bb_achievement_category_table . ' cat ON cat.id = a.category_id
			WHERE ac.player_id = ' . $player_id . '
				AND ac.achievements_completed > 0
				AND a.game_id = \'' . $db->sql_escape($game_id) . '\'
				AND (cat.id IS NULL OR cat.is_guild_category = 0)
			ORDER BY ac.achievements_completed DESC';
		$result = $db->sql_query($sql);

		$rows = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$rows[] = array(
				'id'                     => (int) $row['id'],
				'title'                  => $row['title'],
				'description'            => $row['description'],
				'points'                 => (int) $row['points'],
				'icon'                   => $row['icon'],
				'category_id'            => (int) $row['category_id'],
				'achievements_completed' => (int) $row['achievements_completed'],
			);
		}
		$db->sql_freeresult($result);

		return $rows;
	}

	/**
	 * A player's character-scope achievement categories as a tree.
	 *
	 * @param string $game_id
	 * @param int    $player_id
	 * @return array
	 */
	public function get_player_achievement_tree(string $game_id, int $player_id): array
	{
		$categories = $this->get_character_category_tree($game_id);
		$totals = $this->get_player_category_totals($game_id, $player_id);
		$rows = $this->get_player_completed_achievements($game_id, $player_id);

		$achievements_by_category = array();
		foreach ($rows as $row)
		{
			$achievements_by_category[$row['category_id']][] = $row;
		}

		$children_by_parent = array();
		foreach ($categories as $cat)
		{
			$children_by_parent[$cat['parent_id']][] = $cat['id'];
		}

		$build = function ($cat_id, $depth) use (&$build, $categories, $totals, $achievements_by_category, $children_by_parent) {
			if ($depth > 8 || !isset($categories[$cat_id]))
			{
				return null;
			}

			$own = isset($totals[$cat_id]) ? $totals[$cat_id] :
				array('total_count' => 0, 'completed_count' => 0, 'total_points' => 0, 'earned_points' => 0);
			$total_count = $own['total_count'];
			$completed_count = $own['completed_count'];
			$total_points = $own['total_points'];
			$earned_points = $own['earned_points'];

			$children = array();
			foreach (($children_by_parent[$cat_id] ?? array()) as $child_id)
			{
				$child_node = $build($child_id, $depth + 1);
				if ($child_node === null || $child_node['total_count'] === 0)
				{
					continue;
				}
				$children[] = $child_node;
				$total_count += $child_node['total_count'];
				$completed_count += $child_node['completed_count'];
				$total_points += $child_node['total_points'];
				$earned_points += $child_node['earned_points'];
			}

			return array(
				'id'              => $cat_id,
				'name'            => $categories[$cat_id]['name'],
				'total_count'     => $total_count,
				'completed_count' => $completed_count,
				'total_points'    => $total_points,
				'earned_points'   => $earned_points,
				'percent'         => $total_count > 0 ? (int) round($completed_count / $total_count * 100) : 0,
				'achievements'    => $achievements_by_category[$cat_id] ?? array(),
				'children'        => $children,
			);
		};

		$roots = array();
		foreach (($children_by_parent[0] ?? array()) as $root_id)
		{
			$node = $build($root_id, 0);
			if ($node !== null && $node['total_count'] > 0)
			{
				$roots[] = $node;
			}
		}

		$uncategorized = $achievements_by_category[0] ?? array();
		if (!empty($uncategorized))
		{
			$roots[] = array(
				'id'              => 0,
				'name'            => $this->lang('WOW_ACHIEVEMENTS_UNCATEGORIZED'),
				'total_count'     => count($uncategorized),
				'completed_count' => count($uncategorized),
				'total_points'    => array_sum(array_column($uncategorized, 'points')),
				'earned_points'   => array_sum(array_column($uncategorized, 'points')),
				'percent'         => 100,
				'achievements'    => $uncategorized,
				'children'        => array(),
			);
		}

		return $roots;
	}
}
