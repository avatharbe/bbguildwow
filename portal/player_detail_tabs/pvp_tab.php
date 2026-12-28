<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * PVP player-detail tab: honor level (#375) + arena/RBG bracket
 * ratings (#23).
 */

namespace avathar\bbguildwow\portal\player_detail_tabs;

use avathar\bbguild\portal\player_detail_tab_interface;
use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\game\wow_provider;
use phpbb\db\driver\driver_interface;
use phpbb\template\template;

class pvp_tab implements player_detail_tab_interface
{
	/** @var wow_api */
	protected $wow_api;

	/** @var driver_interface */
	protected $db;

	/** @var template */
	protected $template;

	/** @var string */
	protected $players_table;

	/** @var string */
	protected $guild_table;

	private const BRACKETS = array('2v2', '3v3', 'rbg');

	public function __construct(
		wow_api $wow_api,
		driver_interface $db,
		template $template,
		string $players_table,
		string $guild_table
	)
	{
		$this->wow_api = $wow_api;
		$this->db = $db;
		$this->template = $template;
		$this->players_table = $players_table;
		$this->guild_table = $guild_table;
	}

	public function get_tab_name(): string
	{
		return 'WOW_PVP';
	}

	public function get_tab_slug(): string
	{
		return 'pvp';
	}

	public function get_tab_order(): int
	{
		return 30;
	}

	public function is_available(int $player_id, string $game_id): bool
	{
		return wow_provider::is_wow_game($game_id);
	}

	public function render(int $player_id): ?string
	{
		$sql = 'SELECT p.player_name, p.player_realm, p.player_region, g.game_id AS guild_game_id
			FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $this->guild_table . ' g ON g.id = p.player_guild_id
			WHERE p.player_id = ' . (int) $player_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row)
		{
			return null;
		}

		$edition = wow_provider::edition_from_game_id(!empty($row['guild_game_id']) ? $row['guild_game_id'] : 'wow');
		$honor_level = 0;
		$brackets = array();

		if ($edition === 'retail')
		{
			try
			{
				$raw_pvp = $this->wow_api->fetch_pvp_summary($row['player_name'], $row['player_realm'], $row['player_region'], $edition);
				if ($raw_pvp && isset($raw_pvp['honor_level']))
				{
					$honor_level = (int) $raw_pvp['honor_level'];
				}
			}
			catch (\Throwable $e)
			{
				$honor_level = 0;
			}

			foreach (self::BRACKETS as $bracket_id)
			{
				try
				{
					$raw = $this->wow_api->fetch_pvp_bracket($row['player_name'], $row['player_realm'], $row['player_region'], $edition, $bracket_id);
					if ($raw && isset($raw['rating']))
					{
						$brackets[] = array(
							'id'           => $bracket_id,
							'rating'       => (int) $raw['rating'],
							'season_won'   => (int) ($raw['season_match_statistics']['won'] ?? 0),
							'season_lost'  => (int) ($raw['season_match_statistics']['lost'] ?? 0),
							'weekly_won'   => (int) ($raw['weekly_match_statistics']['won'] ?? 0),
							'weekly_lost'  => (int) ($raw['weekly_match_statistics']['lost'] ?? 0),
						);
					}
				}
				catch (\Throwable $e)
				{
					// Bracket not available for this character
				}
			}
		}

		foreach ($brackets as $b)
		{
			$season_played = $b['season_won'] + $b['season_lost'];
			$winrate = ($season_played > 0) ? round(($b['season_won'] / $season_played) * 100) : 0;

			$this->template->assign_block_vars('pvp_bracket', array(
				'BRACKET_ID'    => $b['id'],
				'BRACKET_LABEL' => strtoupper($b['id']),
				'RATING'        => $b['rating'],
				'SEASON_WON'    => $b['season_won'],
				'SEASON_LOST'   => $b['season_lost'],
				'SEASON_PLAYED' => $season_played,
				'WINRATE'       => $winrate,
				'WEEKLY_WON'    => $b['weekly_won'],
				'WEEKLY_LOST'   => $b['weekly_lost'],
			));
		}

		$this->template->assign_vars(array(
			'WOW_PVP_HONOR_LEVEL'  => $honor_level,
			'S_WOW_PVP_HAS_BRACKETS' => !empty($brackets),
		));

		return '@avathar_bbguildwow/portal/pvp_tab.html';
	}
}
