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

	private const BRACKETS = array('2v2', '3v3', 'rbg', 'shuffle', 'blitz');


	private const PVP_TIERS = array(
		1 => 'Unranked', 2 => 'Combatant I', 3 => 'Challenger I', 4 => 'Rival I', 5 => 'Duelist', 6 => 'Elite',
		8 => 'Unranked', 9 => 'Combatant I', 11 => 'Challenger I', 12 => 'Rival I', 13 => 'Duelist', 14 => 'Elite',
		16 => 'Unranked', 17 => 'Combatant I', 18 => 'Challenger I', 19 => 'Rival I', 20 => 'Duelist', 21 => 'Elite',
		206 => 'Combatant II', 207 => 'Challenger II', 208 => 'Rival II',
		209 => 'Combatant II', 210 => 'Challenger II', 211 => 'Rival II',
		212 => 'Combatant II', 213 => 'Challenger II', 214 => 'Rival II',
		303 => 'Elite', 304 => 'Duelist', 305 => 'Rival II', 306 => 'Rival I',
		307 => 'Challenger II', 309 => 'Challenger I', 310 => 'Combatant II',
		311 => 'Combatant I', 312 => 'Unranked',
		383 => 'Unranked', 384 => 'Combatant I', 385 => 'Combatant II',
		386 => 'Challenger I', 387 => 'Challenger II', 388 => 'Elite',
		389 => 'Duelist', 390 => 'Rival II', 391 => 'Rival I',
	);

	private const TIER_ICONS = array(
		'Unranked'       => '2023043',
		'Combatant I'    => '2023045',
		'Combatant II'   => '2023045',
		'Challenger I'   => '2023047',
		'Challenger II'  => '2023047',
		'Rival I'        => '2023049',
		'Rival II'       => '2023049',
		'Duelist'        => '2023051',
		'Elite'          => '2023053',
	);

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
		$honorable_kills = 0;
		$brackets = array();
		$map_stats = array();

		$bracket_labels = array(
			'2v2'     => '2v2',
			'3v3'     => '3v3',
			'rbg'     => '10v10',
			'shuffle' => 'Solo Shuffle',
			'blitz'   => 'BG Blitz',
		);

		$bracket_types = array(
			'2v2'     => 'ARENA',
			'3v3'     => 'ARENA',
			'rbg'     => 'BATTLEGROUNDS',
			'shuffle' => 'ARENA',
			'blitz'   => 'BATTLEGROUNDS',
		);

		if ($edition === 'retail')
		{
			try
			{
				$raw_pvp = $this->wow_api->fetch_pvp_summary($row['player_name'], $row['player_realm'], $row['player_region'], $edition);
				if ($raw_pvp)
				{
					$honor_level = (int) ($raw_pvp['honor_level'] ?? 0);
					$honorable_kills = (int) ($raw_pvp['honorable_kills'] ?? 0);

					if (!empty($raw_pvp['pvp_map_statistics']))
					{
						foreach ($raw_pvp['pvp_map_statistics'] as $map)
						{
							$played = (int) ($map['match_statistics']['played'] ?? 0);
							$won = (int) ($map['match_statistics']['won'] ?? 0);
							$map_stats[] = array(
								'name'    => $map['world_map']['name'] ?? '',
								'played'  => $played,
								'won'     => $won,
								'winrate' => ($played > 0) ? (int) floor(($won / $played) * 100) : 0,
							);
						}
					}
				}
			}
			catch (\Throwable $e)
			{
				$honor_level = 0;
			}

			$season_data = $this->wow_api->fetch_current_pvp_season($row['player_region'] ?: 'eu');
			$current_season = $season_data['id'];
			$current_season_name = $season_data['name'];

			foreach (self::BRACKETS as $bracket_id)
			{
				$bracket_data = array(
					'id'           => $bracket_id,
					'rating'       => 0,
					'tier_id'      => 0,
					'season_id'    => 0,
					'season_won'   => 0,
					'season_lost'  => 0,
					'weekly_won'   => 0,
					'weekly_lost'  => 0,
				);

				try
				{
					$raw = $this->wow_api->fetch_pvp_bracket($row['player_name'], $row['player_realm'], $row['player_region'], $edition, $bracket_id);
					if ($raw && isset($raw['rating']))
					{
						$bracket_data['rating']      = (int) $raw['rating'];
						$bracket_data['tier_id']     = (int) ($raw['tier']['id'] ?? 0);
						$bracket_data['season_id']   = (int) ($raw['season']['id'] ?? 0);
						$bracket_data['season_won']  = (int) ($raw['season_match_statistics']['won'] ?? 0);
						$bracket_data['season_lost'] = (int) ($raw['season_match_statistics']['lost'] ?? 0);
						$bracket_data['weekly_won']  = (int) ($raw['weekly_match_statistics']['won'] ?? 0);
						$bracket_data['weekly_lost'] = (int) ($raw['weekly_match_statistics']['lost'] ?? 0);
					}
				}
				catch (\Throwable $e)
				{
				}

				$brackets[] = $bracket_data;
			}
		}

		$region = !empty($row['player_region']) ? $row['player_region'] : 'eu';

		foreach ($brackets as $b)
		{
			$season_played = $b['season_won'] + $b['season_lost'];
			$winrate = ($season_played > 0) ? (int) floor(($b['season_won'] / $season_played) * 100) : 0;

			$tier_name = self::PVP_TIERS[$b['tier_id']] ?? '';
			$tier_icon_id = self::TIER_ICONS[$tier_name] ?? '';
			$tier_icon_url = $tier_icon_id
				? 'https://render.worldofwarcraft.com/' . $region . '/icons/56/' . $tier_icon_id . '.jpg'
				: '';

			$has_rating = ($b['rating'] > 0 || $season_played > 0);
			$is_current_season = ($b['season_id'] === 0 || $b['season_id'] === $current_season);

			if (!$tier_icon_url)
			{
				$unranked_icon_id = self::TIER_ICONS['Unranked'] ?? '';
				$tier_icon_url = $unranked_icon_id
					? 'https://render.worldofwarcraft.com/' . $region . '/icons/56/' . $unranked_icon_id . '.jpg'
					: '';
			}

			$this->template->assign_block_vars('pvp_bracket', array(
				'BRACKET_ID'    => $b['id'],
				'BRACKET_LABEL' => $bracket_labels[$b['id']] ?? strtoupper($b['id']),
				'BRACKET_TYPE'  => $bracket_types[$b['id']] ?? '',
				'RATING'        => $b['rating'],
				'TIER_NAME'     => $tier_name,
				'TIER_ICON'     => $tier_icon_url,
				'S_HAS_RATING'  => $has_rating,
				'S_CURRENT_SEASON' => $is_current_season,
				'SEASON_ID'     => $b['season_id'],
				'SEASON_WON'    => $b['season_won'],
				'SEASON_LOST'   => $b['season_lost'],
				'SEASON_PLAYED' => $season_played,
				'WINRATE'       => $winrate,
				'WEEKLY_WON'    => $b['weekly_won'],
				'WEEKLY_LOST'   => $b['weekly_lost'],
			));
		}

		foreach ($map_stats as $m)
		{
			$this->template->assign_block_vars('pvp_map', array(
				'MAP_NAME' => $m['name'],
				'PLAYED'   => $m['played'],
				'WON'      => $m['won'],
				'WINRATE'  => $m['winrate'],
			));
		}

		$this->template->assign_vars(array(
			'WOW_PVP_HONOR_LEVEL'      => $honor_level,
			'WOW_PVP_HONORABLE_KILLS'  => $honorable_kills,
			'WOW_PVP_CURRENT_SEASON'   => $current_season ?? 0,
			'WOW_PVP_SEASON_NAME'      => $current_season_name ?? '',
			'S_WOW_PVP_HAS_BRACKETS'   => ($edition === 'retail'),
			'S_WOW_PVP_HAS_MAP_STATS'  => !empty($map_stats),
		));

		return '@avathar_bbguildwow/portal/pvp_tab.html';
	}
}
