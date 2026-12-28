<?php
/**
 * Portrait sync AJAX controller
 *
 * Processes a batch of character portrait fetches per request.
 * Designed to be called repeatedly by JS until all portraits are synced.
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\controller;

use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\game\wow_provider;
use avathar\bbguild\model\admin\log;
use phpbb\auth\auth;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use phpbb\request\request;
use Symfony\Component\HttpFoundation\JsonResponse;

class portrait_controller
{
	/** @var wow_api */
	protected $wow_api;

	/** @var driver_interface */
	protected $db;

	/** @var log */
	protected $bbguildlog;

	/** @var auth */
	protected $auth;

	/** @var language */
	protected $language;

	/** @var request */
	protected $request;

	/** @var string */
	protected $players_table;

	/** @var string */
	protected $guild_table;

	/** @var string */
	protected $games_table;

	public function __construct(
		wow_api $wow_api,
		driver_interface $db,
		log $bbguildlog,
		auth $auth,
		language $language,
		request $request,
		string $players_table,
		string $guild_table,
		string $games_table
	)
	{
		$this->wow_api = $wow_api;
		$this->db = $db;
		$this->bbguildlog = $bbguildlog;
		$this->auth = $auth;
		$this->language = $language;
		$this->request = $request;
		$this->players_table = $players_table;
		$this->guild_table = $guild_table;
		$this->games_table = $games_table;
	}

	/**
	 * Reject the request unless the current user holds the bbGuild ACP
	 * permission and the link hash is valid. The hash ties the URL to
	 * the current session so a cross-site request cannot trigger a sync.
	 *
	 * @param int $guild_id Guild id from the route, used to verify the hash.
	 * @return JsonResponse|null Null if authorized, an error response otherwise.
	 */
	private function check_auth(int $guild_id): ?JsonResponse
	{
		$this->language->add_lang('wow', 'avathar/bbguildwow');

		if (!$this->auth->acl_get('a_bbguild'))
		{
			return new JsonResponse(array('error' => $this->language->lang('WOW_SYNC_INSUFFICIENT_PERMISSIONS'), 'done' => true), 403);
		}

		$hash = $this->request->variable('hash', '');
		if (!check_link_hash($hash, 'bbguildwow_sync_' . $guild_id))
		{
			return new JsonResponse(array('error' => 'Invalid link hash', 'done' => true), 403);
		}

		return null;
	}

	/**
	 * Sync guild roster from Battle.net API and return result as JSON.
	 *
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	public function sync_roster($guild_id)
	{
		if ($auth_error = $this->check_auth((int) $guild_id))
		{
			return $auth_error;
		}

		try
		{
			return $this->do_sync_roster((int) $guild_id);
		}
		catch (\Exception $e)
		{
			return new JsonResponse(array('success' => false, 'message' => $e->getMessage()), 500);
		}
	}

	/**
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	private function do_sync_roster(int $guild_id): JsonResponse
	{
		// Get guild data
		$sql = 'SELECT name, realm, region, min_armory, game_id FROM ' . $this->guild_table .
			' WHERE id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$guild_row || !wow_provider::is_wow_game($guild_row['game_id']))
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => 'L_ERROR_ROSTER_SYNCED',
				'log_result' => 'L_ERROR',
				'log_action' => ['(unknown)', $this->language->lang('WOW_SYNC_GUILD_NOT_WOW')],
			));
			return new JsonResponse(array('success' => false, 'message' => $this->language->lang('WOW_SYNC_GUILD_NOT_WOW')));
		}

		// Get game API credentials
		$sql = 'SELECT apikey, privkey, apilocale, region FROM ' . $this->games_table .
			" WHERE game_id = 'wow'";
		$result = $this->db->sql_query($sql);
		$game_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$game_row || empty($game_row['apikey']))
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => 'L_ERROR_ROSTER_SYNCED',
				'log_result' => 'L_ERROR',
				'log_action' => [$guild_row['name'], $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING')],
			));
			return new JsonResponse(array('success' => false, 'message' => $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING')));
		}

		$region = !empty($guild_row['region']) ? $guild_row['region'] : $game_row['region'];
		$edition = wow_provider::edition_from_game_id($guild_row['game_id']);

		// Fetch guild data + roster
		$params = array('members');
		$params['edition'] = $edition;
		$data = $this->wow_api->fetch_guild_data(
			$guild_row['name'],
			$guild_row['realm'],
			$region,
			$params
		);

		if (!is_array($data) || isset($data['code']))
		{
			$detail = isset($data['code']) ? $this->language->lang('WOW_SYNC_API_ERROR', $data['code']) : $this->language->lang('WOW_SYNC_EMPTY_RESPONSE');
			// Capture the exact Battle.net request URL (region host, namespace and
			// guild slug) so a 404/region/slug mismatch is self-diagnosing.
			$request_url = (is_array($data) && isset($data['_request_url'])) ? (string) $data['_request_url'] : '';
			$log_detail = $guild_row['name'] . '-' . $guild_row['realm'] . ': ' . $detail;
			if ($request_url !== '')
			{
				$log_detail .= ' — ' . $request_url;
			}
			$this->bbguildlog->log_insert(array(
				'log_type'   => 'L_ERROR_ARMORY_DOWN',
				'log_result' => 'L_ERROR',
				'log_action' => [$log_detail],
			));
			return new JsonResponse(array('success' => false, 'message' => $request_url !== '' ? $this->language->lang('WOW_SYNC_DETAIL_WITH_URL', $detail, $request_url) : $detail));
		}

		// Process and save guild data
		$processed = $this->wow_api->process_guild_data($data, array('members'));
		$this->wow_api->save_guild_extension($guild_id, $processed);

		// Update core guild fields
		$update = array(
			'armoryresult' => 'OK',
			'faction'      => isset($processed['faction']) ? $processed['faction'] : 2,
		);
		if (isset($processed['emblempath']))
		{
			$update['emblemurl'] = $processed['emblempath'];
		}
		if (isset($processed['playercount']))
		{
			$update['players'] = $processed['playercount'];
		}
		$this->db->sql_query('UPDATE ' . $this->guild_table .
			' SET ' . $this->db->sql_build_array('UPDATE', $update) .
			' WHERE id = ' . $guild_id);

		// Sync members
		$member_count = 0;
		if (isset($data['members']))
		{
			$min_level = isset($guild_row['min_armory']) ? (int) $guild_row['min_armory'] : 0;
			$this->wow_api->sync_guild_members($data['members'], $guild_id, $region, $min_level);
			$member_count = count($data['members']);
		}

		$this->bbguildlog->log_insert(array(
			'log_type'   => 'L_ACTION_ROSTER_SYNCED',
			'log_action' => [$guild_row['name'], $this->language->lang('WOW_SYNC_LOG_MEMBERS_COUNT', $member_count)],
		));

		return new JsonResponse(array(
			'success'      => true,
			'message'      => $this->language->lang('WOW_SYNC_ROSTER_RESULT', $member_count),
			'member_count' => $member_count,
		));
	}

	/**
	 * Process a batch of specialization syncs and return progress as JSON.
	 *
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	public function sync_specs($guild_id)
	{
		if ($auth_error = $this->check_auth((int) $guild_id))
		{
			return $auth_error;
		}

		try
		{
			return $this->do_sync_specs((int) $guild_id);
		}
		catch (\Exception $e)
		{
			return new JsonResponse(array('error' => $e->getMessage(), 'done' => true), 500);
		}
	}

	/**
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	private function do_sync_specs(int $guild_id): JsonResponse
	{
		$sql = 'SELECT apikey, privkey, apilocale, region FROM ' . $this->games_table .
			" WHERE game_id = 'wow'";
		$result = $this->db->sql_query($sql);
		$game_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$game_row || empty($game_row['apikey']))
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => 'L_ERROR_SPECS_SYNCED',
				'log_result' => 'L_ERROR',
				'log_action' => ['(unknown)', $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING')],
			));
			return new JsonResponse(array('error' => $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING'), 'done' => true), 400);
		}

		$sql = 'SELECT name, region, game_id FROM ' . $this->guild_table . ' WHERE id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$guild_name = $guild_row ? $guild_row['name'] : '(unknown)';
		$region = (!empty($guild_row['region'])) ? $guild_row['region'] : $game_row['region'];
		$edition = wow_provider::edition_from_game_id(!empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow');

		// Count total and remaining
		$sql = 'SELECT COUNT(*) AS total FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1';
		$result = $this->db->sql_query($sql);
		$total = (int) $this->db->sql_fetchfield('total');
		$this->db->sql_freeresult($result);

		$sql = 'SELECT COUNT(*) AS remaining FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1' .
			" AND (player_spec = '' OR player_spec IS NULL)";
		$result = $this->db->sql_query($sql);
		$remaining_before = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		if ($remaining_before === 0)
		{
			return new JsonResponse(array(
				'done' => true, 'fetched' => 0, 'total' => $total, 'remaining' => 0,
				'message' => $this->language->lang('WOW_SYNC_SPECS_UP_TO_DATE'),
			));
		}

		$sync_result = $this->wow_api->sync_specs(
			$guild_id, $region,
			$game_row['apikey'], $game_row['apilocale'], $game_row['privkey'], $edition
		);

		$sql = 'SELECT COUNT(*) AS remaining FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1' .
			" AND (player_spec = '' OR player_spec IS NULL)";
		$result = $this->db->sql_query($sql);
		$remaining_after = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		$has_server_errors = $this->has_server_errors($sync_result);
		$is_done = $remaining_after === 0 || $has_server_errors;

		// Only log on final batch or server errors to avoid flooding
		if ($is_done || $has_server_errors)
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_ACTION_SPECS_SYNCED' : 'L_ERROR_SPECS_SYNCED',
				'log_result' => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_SUCCESS' : 'L_ERROR',
				'log_action' => [$guild_name, $sync_result['message']],
			));

			if ($has_server_errors)
			{
				$this->bbguildlog->log_insert(array(
					'log_type'   => 'L_ERROR_ARMORY_DOWN',
					'log_result' => 'L_ERROR',
					'log_action' => [$guild_name . ': specs sync interrupted by server error'],
				));
			}
		}

		return new JsonResponse(array(
			'done'      => $is_done,
			'fetched'   => $sync_result['count'],
			'total'     => $total,
			'remaining' => $remaining_after,
			'message'   => $sync_result['message'],
		));
	}

	/**
	 * Process a batch of portrait syncs and return progress as JSON.
	 *
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	public function sync($guild_id)
	{
		if ($auth_error = $this->check_auth((int) $guild_id))
		{
			return $auth_error;
		}

		try
		{
			return $this->do_sync_portraits((int) $guild_id);
		}
		catch (\Exception $e)
		{
			return new JsonResponse(array('error' => $e->getMessage(), 'done' => true), 500);
		}
	}

	/**
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	private function do_sync_portraits(int $guild_id): JsonResponse
	{
		// Get game API credentials
		$sql = 'SELECT apikey, privkey, apilocale, region FROM ' . $this->games_table .
			" WHERE game_id = 'wow'";
		$result = $this->db->sql_query($sql);
		$game_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$game_row || empty($game_row['apikey']))
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => 'L_ERROR_PORTRAITS_SYNCED',
				'log_result' => 'L_ERROR',
				'log_action' => ['(unknown)', $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING')],
			));
			return new JsonResponse(array(
				'error' => $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING'),
				'done' => true,
			), 400);
		}

		// Get guild name, region, and game_id (fall back to game region)
		$sql = 'SELECT name, region, game_id FROM ' . $this->guild_table .
			' WHERE id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$guild_name = $guild_row ? $guild_row['name'] : '(unknown)';
		$region = (!empty($guild_row['region'])) ? $guild_row['region'] : $game_row['region'];
		$edition = wow_provider::edition_from_game_id(!empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow');

		// Count total and remaining
		$sql = 'SELECT COUNT(*) AS total FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1';
		$result = $this->db->sql_query($sql);
		$total = (int) $this->db->sql_fetchfield('total');
		$this->db->sql_freeresult($result);

		$sql = 'SELECT COUNT(*) AS remaining FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1' .
			" AND (player_portrait_url = '' OR player_portrait_url IS NULL OR player_portrait_url LIKE 'http%')";
		$result = $this->db->sql_query($sql);
		$remaining_before = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		if ($remaining_before === 0)
		{
			return new JsonResponse(array(
				'done'      => true,
				'fetched'   => 0,
				'failed'    => 0,
				'total'     => $total,
				'remaining' => 0,
				'message'   => $this->language->lang('WOW_SYNC_PORTRAITS_UP_TO_DATE'),
			));
		}

		// Run a batch
		$sync_result = $this->wow_api->sync_portraits(
			$guild_id,
			$region,
			$game_row['apikey'],
			$game_row['apilocale'],
			$game_row['privkey'],
			$edition
		);

		// Recount remaining
		$sql = 'SELECT COUNT(*) AS remaining FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1' .
			" AND (player_portrait_url = '' OR player_portrait_url IS NULL OR player_portrait_url LIKE 'http%')";
		$result = $this->db->sql_query($sql);
		$remaining_after = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		$has_server_errors = $this->has_server_errors($sync_result);
		$is_done = $remaining_after === 0 || $has_server_errors;

		// Only log on final batch or server errors to avoid flooding
		if ($is_done || $has_server_errors)
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_ACTION_PORTRAITS_SYNCED' : 'L_ERROR_PORTRAITS_SYNCED',
				'log_result' => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_SUCCESS' : 'L_ERROR',
				'log_action' => [$guild_name, $sync_result['message']],
			));

			if ($has_server_errors)
			{
				$this->bbguildlog->log_insert(array(
					'log_type'   => 'L_ERROR_ARMORY_DOWN',
					'log_result' => 'L_ERROR',
					'log_action' => [$guild_name . ': portrait sync interrupted by server error'],
				));
			}
		}

		return new JsonResponse(array(
			'done'      => $is_done,
			'fetched'   => $sync_result['count'],
			'total'     => $total,
			'remaining' => $remaining_after,
			'message'   => $sync_result['message'],
		));
	}

	/**
	 * Process a batch of equipment syncs and return progress as JSON.
	 *
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	public function sync_equipment($guild_id)
	{
		if ($auth_error = $this->check_auth((int) $guild_id))
		{
			return $auth_error;
		}

		try
		{
			return $this->do_sync_equipment((int) $guild_id);
		}
		catch (\Exception $e)
		{
			return new JsonResponse(array('error' => $e->getMessage(), 'done' => true), 500);
		}
	}

	/**
	 * @param int $guild_id
	 * @return JsonResponse
	 */
	private function do_sync_equipment(int $guild_id): JsonResponse
	{
		global $phpbb_container;

		$sql = 'SELECT apikey, privkey, apilocale, region FROM ' . $this->games_table .
			" WHERE game_id = 'wow'";
		$result = $this->db->sql_query($sql);
		$game_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$game_row || empty($game_row['apikey']))
		{
			return new JsonResponse(array('error' => $this->language->lang('WOW_SYNC_CREDENTIALS_MISSING'), 'done' => true), 400);
		}

		$sql = 'SELECT name, region, game_id FROM ' . $this->guild_table . ' WHERE id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$guild_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		$guild_name = $guild_row ? $guild_row['name'] : '(unknown)';
		$region = (!empty($guild_row['region'])) ? $guild_row['region'] : $game_row['region'];
		$edition = wow_provider::edition_from_game_id(!empty($guild_row['game_id']) ? $guild_row['game_id'] : 'wow');

		$equipment_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_equipment');
		$stale_threshold = time() - 86400;

		// Count total and remaining
		$sql = 'SELECT COUNT(*) AS total FROM ' . $this->players_table .
			' WHERE player_guild_id = ' . $guild_id .
			' AND ' . wow_provider::wow_game_id_sql() . ' AND player_status = 1';
		$result = $this->db->sql_query($sql);
		$total = (int) $this->db->sql_fetchfield('total');
		$this->db->sql_freeresult($result);

		$sql = 'SELECT COUNT(DISTINCT p.player_id) AS remaining FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $equipment_table . ' e
				ON e.player_id = p.player_id AND e.slot_type = \'HEAD\'
			WHERE p.player_guild_id = ' . $guild_id . '
				AND p.game_id = \'wow\' AND p.player_status = 1
				AND (e.player_id IS NULL OR e.last_update < ' . $stale_threshold . ')';
		$result = $this->db->sql_query($sql);
		$remaining_before = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		if ($remaining_before === 0)
		{
			return new JsonResponse(array(
				'done' => true, 'fetched' => 0, 'total' => $total, 'remaining' => 0,
				'message' => $this->language->lang('WOW_SYNC_EQUIPMENT_UP_TO_DATE'),
			));
		}

		$sync_result = $this->wow_api->sync_equipment(
			$guild_id, $region,
			$game_row['apikey'], $game_row['apilocale'], $game_row['privkey'], $edition
		);

		// Recount remaining
		$sql = 'SELECT COUNT(DISTINCT p.player_id) AS remaining FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $equipment_table . ' e
				ON e.player_id = p.player_id AND e.slot_type = \'HEAD\'
			WHERE p.player_guild_id = ' . $guild_id . '
				AND p.game_id = \'wow\' AND p.player_status = 1
				AND (e.player_id IS NULL OR e.last_update < ' . $stale_threshold . ')';
		$result = $this->db->sql_query($sql);
		$remaining_after = (int) $this->db->sql_fetchfield('remaining');
		$this->db->sql_freeresult($result);

		$has_server_errors = $this->has_server_errors($sync_result);
		$is_done = $remaining_after === 0 || $has_server_errors;

		if ($is_done)
		{
			$this->bbguildlog->log_insert(array(
				'log_type'   => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_ACTION_EQUIPMENT_SYNCED' : 'L_ERROR_EQUIPMENT_SYNCED',
				'log_result' => ($sync_result['count'] > 0 && !$has_server_errors) ? 'L_SUCCESS' : 'L_ERROR',
				'log_action' => [$guild_name, $sync_result['message']],
			));
		}

		return new JsonResponse(array(
			'done'      => $is_done,
			'fetched'   => $sync_result['count'],
			'total'     => $total,
			'remaining' => $remaining_after,
			'message'   => $sync_result['message'],
		));
	}

	/**
	 * Check if a sync result contains server-side (5xx) errors.
	 *
	 * @param array $sync_result Result from wow_api sync methods
	 * @return bool
	 */
	private function has_server_errors(array $sync_result): bool
	{
		if (empty($sync_result['errors']))
		{
			return false;
		}
		foreach (array_keys($sync_result['errors']) as $code)
		{
			if (is_int($code) && $code >= 500)
			{
				return true;
			}
		}
		return false;
	}
}
