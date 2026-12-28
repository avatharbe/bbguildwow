<?php
/**
 * Character stats AJAX controller (#364)
 *
 * Exposes the Battle.net-backed sections of the player detail page (stats,
 * professions, Mythic+ profile, PvP summary) as a JSON endpoint, fetched
 * async by the page's JS after initial render — these are live API calls
 * (1h-cached at the HTTP layer, but uncached on first view per character),
 * and previously ran synchronously inside on_player_detail_display(),
 * blocking every character page view on up to 4 live Battle.net requests.
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\controller;

use avathar\bbguildwow\game\wow_api;
use phpbb\auth\auth;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use Symfony\Component\HttpFoundation\JsonResponse;

class character_stats_controller
{
	/** @var auth */
	protected $auth;

	/** @var wow_api */
	protected $wow_api;

	/** @var driver_interface */
	protected $db;

	/** @var string */
	protected $players_table;

	/** @var string */
	protected $guild_table;

	/** @var language */
	protected $language;

	public function __construct(
		auth $auth,
		wow_api $wow_api,
		driver_interface $db,
		string $players_table,
		string $guild_table,
		language $language
	)
	{
		$this->auth = $auth;
		$this->wow_api = $wow_api;
		$this->db = $db;
		$this->players_table = $players_table;
		$this->guild_table = $guild_table;
		$this->language = $language;
	}

	/**
	 * Reject the request unless the current user holds the bbGuild
	 * page-view permission. This endpoint feeds the player-detail page,
	 * which requires u_bbguild, but the route itself has no auth of its
	 * own, so it must check explicitly instead of relying on the page
	 * gate alone.
	 *
	 * @return JsonResponse|null Null if authorized, an error response otherwise.
	 */
	private function check_auth(): ?JsonResponse
	{
		$this->language->add_lang('wow', 'avathar/bbguildwow');

		if (!$this->auth->acl_get('u_bbguild'))
		{
			return new JsonResponse(array('error' => $this->language->lang('WOW_SYNC_INSUFFICIENT_PERMISSIONS'), 'done' => true), 403);
		}
		return null;
	}

	/**
	 * @param int $player_id
	 * @return JsonResponse
	 */
	public function stats($player_id)
	{
		if ($auth_error = $this->check_auth())
		{
			return $auth_error;
		}

		$player_id = (int) $player_id;

		$sql = 'SELECT p.game_id, p.player_name, p.player_realm, p.player_region, g.game_id AS guild_game_id
			FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $this->guild_table . ' g ON g.id = p.player_guild_id
			WHERE p.player_id = ' . $player_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row || !\avathar\bbguildwow\game\wow_provider::is_wow_game($row['game_id']))
		{
			return new JsonResponse(array('error' => 'not_found'), 404);
		}

		$name = $row['player_name'];
		$realm = $row['player_realm'];
		$region = $row['player_region'];
		$edition = \avathar\bbguildwow\game\wow_provider::edition_from_game_id(!empty($row['guild_game_id']) ? $row['guild_game_id'] : $row['game_id']);
		$is_retail = ($edition === 'retail');

		return new JsonResponse(array(
			'stats'       => $this->build_stats($name, $realm, $region, $edition),
			'professions' => $this->build_professions($name, $realm, $region, $edition),
			'mplus'       => $is_retail ? $this->build_mplus($name, $realm, $region, $edition) : null,
			'pvp'         => $is_retail ? $this->build_pvp($name, $realm, $region, $edition) : null,
		));
	}

	protected function build_stats(string $name, string $realm, string $region, string $edition): array
	{
		$raw_stats = $this->wow_api->fetch_character_stats($name, $realm, $region, $edition);
		if (!$raw_stats)
		{
			return array();
		}

		$out = array();

		$stat_groups = array(
			'strength'    => 'base',
			'agility'     => 'base',
			'intellect'   => 'base',
			'stamina'     => 'base',
			'armor'       => 'base',
			'versatility' => 'base',
		);
		foreach ($stat_groups as $key => $group)
		{
			if (isset($raw_stats[$key]))
			{
				$value = is_array($raw_stats[$key]) ? ($raw_stats[$key]['effective'] ?? $raw_stats[$key]['value'] ?? 0) : $raw_stats[$key];
				$out[] = array('name' => str_replace('_', ' ', ucfirst($key)), 'key' => $key, 'value' => (int) $value, 'pct' => false, 'group' => $group);
			}
		}

		$rating_groups = array(
			'melee_crit'                     => array('crit', 'melee'),
			'melee_haste'                    => array('haste', 'melee'),
			'mastery'                        => array('mastery', 'spell'),
			'versatility_damage_done_bonus'  => array('versatility', 'spell'),
		);
		foreach ($rating_groups as $api_key => [$display_key, $group])
		{
			if (isset($raw_stats[$api_key]))
			{
				$val = is_array($raw_stats[$api_key]) ? ($raw_stats[$api_key]['value'] ?? 0) : $raw_stats[$api_key];
				$out[] = array('name' => str_replace('_', ' ', ucfirst($display_key)), 'key' => $display_key . '_pct', 'value' => round((float) $val, 2), 'pct' => true, 'group' => $group);
			}
		}

		return $out;
	}

	protected function build_professions(string $name, string $realm, string $region, string $edition): array
	{
		$raw_prof = $this->wow_api->fetch_character_professions($name, $realm, $region, $edition);
		if (!$raw_prof)
		{
			return array();
		}

		$out = array();

		foreach (array('primaries', 'secondaries') as $group)
		{
			if (!isset($raw_prof[$group]))
			{
				continue;
			}

			foreach ($raw_prof[$group] as $prof)
			{
				$skill_points = 0;
				$max_points = 0;
				if (!empty($prof['tiers']))
				{
					$last_tier = end($prof['tiers']);
					$skill_points = (int) ($last_tier['skill_points'] ?? 0);
					$max_points = (int) ($last_tier['max_skill_points'] ?? 0);
				}

				if ($group === 'secondaries' && $skill_points <= 0)
				{
					continue;
				}

				$out[] = array('name' => $prof['profession']['name'] ?? '', 'skill' => $skill_points, 'max' => $max_points);
			}
		}

		return $out;
	}

	protected function build_mplus(string $name, string $realm, string $region, string $edition): array
	{
		$raw_mplus = $this->wow_api->fetch_mythic_keystone_profile($name, $realm, $region, $edition);
		$rating = 0;
		$color = '';
		$runs = array();

		if ($raw_mplus)
		{
			if (isset($raw_mplus['current_mythic_rating']))
			{
				$r = $raw_mplus['current_mythic_rating'];
				$rating = (int) round((float) ($r['rating'] ?? 0));
				if (isset($r['color']))
				{
					$c = $r['color'];
					$color = sprintf('#%02x%02x%02x', $c['r'] ?? 0, $c['g'] ?? 0, $c['b'] ?? 0);
				}
			}

			if (isset($raw_mplus['current_period']['best_runs']))
			{
				foreach ($raw_mplus['current_period']['best_runs'] as $run)
				{
					$upgrades = (int) ($run['keystone_upgrades'] ?? 0);
					$duration_ms = (int) ($run['duration'] ?? 0);
					$minutes = floor($duration_ms / 60000);
					$seconds = floor(($duration_ms % 60000) / 1000);

					$runs[] = array(
						'dungeon'  => $run['dungeon']['name'] ?? '',
						'level'    => (int) ($run['keystone_level'] ?? 0),
						'time'     => sprintf('%d:%02d', $minutes, $seconds),
						'upgrades' => str_repeat('+', $upgrades),
						'timed'    => $upgrades > 0,
					);
				}
			}
		}

		return array('rating' => $rating, 'color' => $color, 'runs' => $runs);
	}

	protected function build_pvp(string $name, string $realm, string $region, string $edition): array
	{
		$raw_pvp = $this->wow_api->fetch_pvp_summary($name, $realm, $region, $edition);
		$honor_level = 0;
		$honorable_kills = 0;
		$map_stats = array();

		if ($raw_pvp)
		{
			$honor_level = (int) ($raw_pvp['honor_level'] ?? 0);
			$honorable_kills = (int) ($raw_pvp['honorable_kills'] ?? 0);

			foreach ($raw_pvp['pvp_map_statistics'] ?? array() as $map)
			{
				$played = (int) ($map['match_statistics']['played'] ?? 0);
				$won = (int) ($map['match_statistics']['won'] ?? 0);
				$map_stats[] = array(
					'name'    => $map['world_map']['name'] ?? '',
					'played'  => $played,
					'won'     => $won,
					'winrate' => ($played > 0) ? round(($won / $played) * 100) : 0,
				);
			}
		}

		$brackets = array();
		foreach (array('2v2', '3v3', 'rbg', 'shuffle', 'blitz') as $bracket_id)
		{
			try
			{
				$raw = $this->wow_api->fetch_pvp_bracket($name, $realm, $region, $edition, $bracket_id);
				if ($raw && isset($raw['rating']))
				{
					$season_won = (int) ($raw['season_match_statistics']['won'] ?? 0);
					$season_lost = (int) ($raw['season_match_statistics']['lost'] ?? 0);
					$season_played = $season_won + $season_lost;
					$brackets[$bracket_id] = array(
						'rating'        => (int) $raw['rating'],
						'tier_id'       => (int) ($raw['tier']['id'] ?? 0),
						'season_won'    => $season_won,
						'season_lost'   => $season_lost,
						'season_played' => $season_played,
						'winrate'       => ($season_played > 0) ? (int) floor(($season_won / $season_played) * 100) : 0,
						'weekly_won'    => (int) ($raw['weekly_match_statistics']['won'] ?? 0),
						'weekly_lost'   => (int) ($raw['weekly_match_statistics']['lost'] ?? 0),
					);
				}
			}
			catch (\Throwable $e)
			{
			}
		}

		return array(
			'honor_level'     => $honor_level,
			'honorable_kills' => $honorable_kills,
			'brackets'        => $brackets,
			'map_stats'       => $map_stats,
		);
	}
}
