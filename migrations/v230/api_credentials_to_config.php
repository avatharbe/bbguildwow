<?php
/**
 * Migrate Battle.net API credentials from bb_games to phpBB config
 *
 * Credentials are application-level (not edition-specific), so they
 * belong in phpBB config rather than on a specific game record.
 * This fixes #68: non-retail-only guilds couldn't sync because
 * get_game_from_db() hardcoded game_id='wow' (the retail row).
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\migrations\v230;

class api_credentials_to_config extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return [
			'\avathar\bbguildwow\migrations\v230\edition_to_game_id',
		];
	}

	public function update_data()
	{
		return [
			['config.add', ['bbguildwow_api_client_id', '']],
			['config.add', ['bbguildwow_api_client_secret', '']],
			['config.add', ['bbguildwow_api_locale', '']],
			['config.add', ['bbguildwow_api_region', '']],
			['custom', [[$this, 'migrate_from_game_record']]],
		];
	}

	public function migrate_from_game_record()
	{
		$games_table = $this->table_prefix . 'bb_games';

		if (!$this->db_tools->sql_table_exists($games_table))
		{
			return;
		}

		$sql = "SELECT apikey, privkey, apilocale, region
			FROM $games_table
			WHERE game_id = 'wow'";
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row)
		{
			return;
		}

		if (!empty($row['apikey']))
		{
			$this->config->set('bbguildwow_api_client_id', $row['apikey']);
		}
		if (!empty($row['privkey']))
		{
			$this->config->set('bbguildwow_api_client_secret', $row['privkey']);
		}
		if (!empty($row['apilocale']))
		{
			$this->config->set('bbguildwow_api_locale', $row['apilocale']);
		}
		if (!empty($row['region']))
		{
			$this->config->set('bbguildwow_api_region', $row['region']);
		}
	}

	public function revert_data()
	{
		return [
			['config.remove', ['bbguildwow_api_client_id']],
			['config.remove', ['bbguildwow_api_client_secret']],
			['config.remove', ['bbguildwow_api_locale']],
			['config.remove', ['bbguildwow_api_region']],
		];
	}
}
