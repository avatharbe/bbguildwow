<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * Reputation player-detail tab (#69): character reputation standings
 * grouped by expansion, with progress bars matching the Armory layout.
 */

namespace avathar\bbguildwow\portal\player_detail_tabs;

use avathar\bbguild\portal\player_detail_tab_interface;
use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\game\wow_provider;
use phpbb\db\driver\driver_interface;
use phpbb\template\template;

class reputation_tab implements player_detail_tab_interface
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

	private const STANDING_COLORS = array(
		'Hated'      => '#cc2222',
		'Hostile'    => '#cc2222',
		'Unfriendly' => '#ee6622',
		'Neutral'    => '#f8b700',
		'Friendly'   => '#4caf50',
		'Honored'    => '#4caf50',
		'Revered'    => '#4caf50',
		'Exalted'    => '#1dbab4',
	);

	private const CATEGORY_ORDER = array(
		'Guild', 'Midnight', 'The War Within', 'Dragonflight',
		'Shadowlands', 'Battle for Azeroth', 'Legion',
		'Warlords of Draenor', 'Mists of Pandaria', 'Cataclysm',
		'Wrath of the Lich King', 'The Burning Crusade', 'Classic',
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
		return 'WOW_REPUTATION';
	}

	public function get_tab_slug(): string
	{
		return 'reputation';
	}

	public function get_tab_order(): int
	{
		return 50;
	}

	public function is_available(int $player_id, string $game_id): bool
	{
		return wow_provider::is_wow_game($game_id) && wow_provider::edition_from_game_id($game_id) === 'retail';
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
		if ($edition !== 'retail')
		{
			return null;
		}

		$region = !empty($row['player_region']) ? $row['player_region'] : 'eu';

		$raw_reps = $this->wow_api->fetch_reputations($row['player_name'], $row['player_realm'], $region, $edition);
		if (!$raw_reps)
		{
			$this->template->assign_var('S_WOW_REP_NO_DATA', true);
			return '@avathar_bbguildwow/portal/reputation_tab.html';
		}

		$categories = $this->wow_api->fetch_reputation_categories($region);

		$grouped = array();
		$uncategorized = array();

		foreach ($raw_reps as $rep)
		{
			$faction_id = (int) ($rep['faction']['id'] ?? 0);
			$faction_name = $rep['faction']['name'] ?? '';
			$standing = $rep['standing'] ?? array();

			$standing_name = $standing['name'] ?? '';
			$value = (int) ($standing['value'] ?? 0);
			$max = (int) ($standing['max'] ?? 0);
			$renown_level = $standing['renown_level'] ?? null;

			$is_max_standing = ($standing_name === 'Exalted' || ($max === 0 && $value === 0 && !$renown_level));
			if ($is_max_standing && $standing_name === 'Exalted')
			{
				$percent = 100;
			}
			else if ($max > 0)
			{
				$percent = (int) floor(($value / $max) * 100);
			}
			else
			{
				$percent = ($renown_level !== null) ? 100 : 0;
			}

			$color = self::STANDING_COLORS[$standing_name] ?? '';
			if (!$color)
			{
				if ($renown_level !== null)
				{
					$color = '#00bfff';
				}
				else
				{
					$tier = (int) ($standing['tier'] ?? 0);
					if ($tier >= 7)
					{
						$color = '#1dbab4';
					}
					else if ($tier >= 4)
					{
						$color = '#4caf50';
					}
					else if ($tier >= 3)
					{
						$color = '#f8b700';
					}
					else
					{
						$color = '#888';
					}
				}
			}

			$entry = array(
				'name'     => $faction_name,
				'standing' => $standing_name,
				'value'    => $value,
				'max'      => $max,
				'percent'  => $percent,
				'color'    => $color,
				'renown'   => $renown_level,
			);

			$cat = $categories[$faction_id] ?? '';
			if ($cat)
			{
				$grouped[$cat][] = $entry;
			}
			else
			{
				$uncategorized[] = $entry;
			}
		}

		$order = array_flip(self::CATEGORY_ORDER);
		uksort($grouped, function ($a, $b) use ($order)
		{
			$oa = $order[$a] ?? 999;
			$ob = $order[$b] ?? 999;
			return $oa - $ob;
		});

		if (!empty($uncategorized))
		{
			$grouped['Other'] = $uncategorized;
		}

		foreach ($grouped as $cat_name => $reps)
		{
			usort($reps, function ($a, $b) {
				return strnatcasecmp($a['name'], $b['name']);
			});

			$this->template->assign_block_vars('rep_category', array(
				'NAME' => $cat_name,
			));

			foreach ($reps as $rep)
			{
				$this->template->assign_block_vars('rep_category.rep', array(
					'FACTION_NAME'  => $rep['name'],
					'STANDING_NAME' => $rep['standing'],
					'VALUE'         => $rep['value'],
					'MAX'           => $rep['max'],
					'PERCENT'       => $rep['percent'],
					'COLOR'         => $rep['color'],
					'S_IS_RENOWN'   => ($rep['renown'] !== null),
				));
			}
		}

		$this->template->assign_vars(array(
			'WOW_REP_TOTAL'    => count($raw_reps),
			'S_WOW_REP_NO_DATA' => false,
		));

		return '@avathar_bbguildwow/portal/reputation_tab.html';
	}
}
