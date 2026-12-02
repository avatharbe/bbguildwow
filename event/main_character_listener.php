<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * Adds WoW details (class colour, achievement points, item level, render,
 * faction icon, hover card) to the bbGuild main character block (#368).
 */

namespace avathar\bbguildwow\event;

use avathar\bbguild\model\admin\asset_url_resolver;
use avathar\bbguildwow\game\class_colours;
use phpbb\db\driver\driver_interface;
use phpbb\path_helper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class main_character_listener implements EventSubscriberInterface
{
	// Faction ids as seeded in game/wow_installer.php:39-40.
	const FACTION_ALLIANCE = 1;
	const FACTION_HORDE = 2;

	/** @var driver_interface */
	protected $db;

	/** @var asset_url_resolver */
	protected $asset_url_resolver;

	/** @var path_helper */
	protected $path_helper;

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

	public function __construct(
		driver_interface $db,
		asset_url_resolver $asset_url_resolver,
		path_helper $path_helper,
		$players_table,
		$equipment_table,
		$achievement_table,
		$achievement_track_table,
		$achievement_category_table
	)
	{
		$this->db = $db;
		$this->asset_url_resolver = $asset_url_resolver;
		$this->path_helper = $path_helper;
		$this->players_table = $players_table;
		$this->equipment_table = $equipment_table;
		$this->achievement_table = $achievement_table;
		$this->achievement_track_table = $achievement_track_table;
		$this->achievement_category_table = $achievement_category_table;
	}

	public static function getSubscribedEvents()
	{
		return [
			'avathar.bbguild.main_character_display' => 'on_display',
		];
	}

	public function on_display($event)
	{
		$player_row = $event['player_row'];
		if (($player_row['game_id'] ?? '') !== 'wow')
		{
			return;
		}

		$tpl_ary = $event['tpl_ary'];
		$player_id = (int) $player_row['player_id'];

		$ids = array_map('intval', $player_row['page_player_ids'] ?? []);
		if (!in_array($player_id, $ids, true))
		{
			$ids[] = $player_id;
		}
		$this->load($ids);

		$colour = class_colours::by_class_id((int) ($player_row['player_class_id'] ?? 0));
		$gear = $this->gear[$player_id] ?? ['ilvl' => 0, 'render' => ''];

		$tpl_ary['BBGUILD_CHAR_CLASS_COLOUR'] = $colour ?? '';
		$tpl_ary['BBGUILD_CHAR_ACHIEVEMENTS'] = $this->points[$player_id] ?? 0;
		$tpl_ary['BBGUILD_CHAR_ITEM_LEVEL'] = $gear['ilvl'];
		$tpl_ary['BBGUILD_CHAR_RENDER'] = $this->asset_url_resolver->resolve_render_url($gear['render'], $player_id);
		$tpl_ary['BBGUILD_CHAR_FACTION_ICON'] = $this->faction_icon((int) ($player_row['faction_id'] ?? 0));

		// The card only makes sense where core left the link in place.
		if (($tpl_ary['U_BBGUILD_CHAR'] ?? '') !== '')
		{
			$tpl_ary['S_BBGUILD_CHAR_CARD'] = true;
		}

		$event['tpl_ary'] = $tpl_ary;
	}

	protected function faction_icon(int $faction_id): string
	{
		if ($faction_id === self::FACTION_ALLIANCE)
		{
			$file = 'wow_alliance.png';
		}
		else if ($faction_id === self::FACTION_HORDE)
		{
			$file = 'wow_horde.png';
		}
		else
		{
			return '';
		}

		return $this->path_helper->get_web_root_path() . 'ext/avathar/bbguildwow/images/roster_classes/' . $file;
	}

	/**
	 * One query each for achievement points and gear, once per request.
	 *
	 * @param int[] $ids
	 */
	protected function load(array $ids): void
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
