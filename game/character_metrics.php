<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * Achievement points and average item level of characters, shared by the main
 * character block (event/main_character_listener.php) and the hover card
 * (controller/character_card_controller.php) so both show the same numbers (#368).
 */

namespace avathar\bbguildwow\game;

use phpbb\db\driver\driver_interface;

class character_metrics
{
	/** @var driver_interface */
	protected $db;

	/** @var string */
	protected $players_table;

	/** @var string */
	protected $equipment_table;

	/** @var string */
	protected $achievement_table;

	/** @var string */
	protected $achievement_track_table;

	/** @var string */
	protected $achievement_category_table;

	/** @var array<int, int>|null player_id => earned achievement points */
	protected $points;

	/** @var array<int, array>|null player_id => ['ilvl' => int, 'render' => string] */
	protected $gear;

	public function __construct(driver_interface $db, $players_table, $equipment_table, $achievement_table, $achievement_track_table, $achievement_category_table)
	{
		$this->db = $db;
		$this->players_table = $players_table;
		$this->equipment_table = $equipment_table;
		$this->achievement_table = $achievement_table;
		$this->achievement_track_table = $achievement_track_table;
		$this->achievement_category_table = $achievement_category_table;
	}

	/**
	 * @param int[] $ids
	 */
	public function load(array $ids): void
	{
		$this->do_load($ids);
	}

	public function points(int $player_id): int
	{
		return $this->points[$player_id] ?? 0;
	}

	/**
	 * @return array ['ilvl' => int, 'render' => string]
	 */
	public function gear(int $player_id): array
	{
		return $this->gear[$player_id] ?? ['ilvl' => 0, 'render' => ''];
	}

	/**
	 * One query each for achievement points and gear, once per request.
	 *
	 * @param int[] $ids
	 */
	protected function do_load(array $ids): void
	{
		if ($this->points !== null)
		{
			return;
		}

		$in = $this->db->sql_in_set('t.player_id', $ids);
		$this->points = [];

		// Must equal the achievements tab's WOW_ACHIEVEMENT_POINTS
		// (achievements_tab.php:89 = sum of the root EARNED_POINTS of
		// model/achievement.php::get_player_achievement_tree(), l.1875-1976).
		// That sum is: completed achievements (track.achievements_completed > 0)
		// of game 'wow' sitting in a character-scope category of that game
		// (get_character_category_tree l.1750 + get_player_category_totals
		// l.1782 INNER JOIN, is_guild_category = 0), PLUS the "uncategorized"
		// root (l.1950-1963: completed rows with category_id = 0). Achievements
		// whose category_id points to a missing or guild category are dropped.
		// (Categories unreachable via parent_id are also dropped by the tree;
		// not reproducible in SQL, only malformed data.)
		$sql = 'SELECT t.player_id, SUM(a.points) AS earned
			FROM ' . $this->achievement_track_table . ' t
			INNER JOIN ' . $this->achievement_table . ' a ON a.id = t.achievement_id
			LEFT JOIN ' . $this->achievement_category_table . ' cat
				ON cat.id = a.category_id AND cat.game_id = \'wow\' AND cat.is_guild_category = 0
			WHERE t.achievements_completed > 0
				AND a.game_id = \'wow\'
				AND (a.category_id = 0 OR cat.id IS NOT NULL)
				AND ' . $in . '
			GROUP BY t.player_id';
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$this->points[(int) $row['player_id']] = (int) $row['earned'];
		}
		$this->db->sql_freeresult($result);

		$this->gear = [];
		$sums = [];
		$sql = 'SELECT p.player_id, p.player_render_url, e.slot_type, e.item_level
			FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $this->equipment_table . ' e ON e.player_id = p.player_id
			WHERE ' . $this->db->sql_in_set('p.player_id', $ids);
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$pid = (int) $row['player_id'];
			if (!isset($this->gear[$pid]))
			{
				$this->gear[$pid] = ['ilvl' => 0, 'render' => (string) $row['player_render_url']];
				$sums[$pid] = [0, 0];
			}

			$slot = strtoupper((string) ($row['slot_type'] ?? ''));
			$level = (int) ($row['item_level'] ?? 0);
			if ($level > 0 && $slot !== 'SHIRT' && $slot !== 'TABARD')
			{
				$sums[$pid][0] += $level;
				$sums[$pid][1]++;
			}
		}
		$this->db->sql_freeresult($result);

		foreach ($sums as $pid => [$total, $count])
		{
			$this->gear[$pid]['ilvl'] = $count > 0 ? (int) round($total / $count) : 0;
		}
	}
}
