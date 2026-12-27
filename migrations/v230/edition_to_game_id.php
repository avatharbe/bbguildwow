<?php
/**
 * bbGuild WoW Extension — migrate game_edition to separate game_id entries
 *
 * Widens game_id from VCHAR:10 to VCHAR:20 across all bbGuild tables
 * (the longest new value is 'wow_classic_prog' at 16 chars), then
 * converts guilds using game_id='wow' with a non-retail game_edition to
 * use edition-specific game_ids (wow_forever, wow_classic_era, etc.).
 * Retail guilds keep game_id='wow' unchanged.
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\migrations\v230;

class edition_to_game_id extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return [
			'\avathar\bbguildwow\migrations\v220\enable_avatar_driver',
		];
	}

	public function update_schema()
	{
		$tables = [
			$this->table_prefix . 'bb_guild',
			$this->table_prefix . 'bb_language',
			$this->table_prefix . 'bb_factions',
			$this->table_prefix . 'bb_classes',
			$this->table_prefix . 'bb_races',
			$this->table_prefix . 'bb_players',
			$this->table_prefix . 'bb_games',
			$this->table_prefix . 'bb_gameroles',
		];

		$change = [];
		foreach ($tables as $table)
		{
			$change[$table] = [
				'columns' => [
					'game_id' => ['VCHAR:20', ''],
				],
			];
		}

		if ($this->db_tools->sql_table_exists($this->table_prefix . 'bb_specializations'))
		{
			$change[$this->table_prefix . 'bb_specializations'] = [
				'columns' => [
					'game_id' => ['VCHAR:20', ''],
				],
			];
		}

		return ['change_columns' => $change];
	}

	public function revert_schema()
	{
		$tables = [
			$this->table_prefix . 'bb_guild',
			$this->table_prefix . 'bb_language',
			$this->table_prefix . 'bb_factions',
			$this->table_prefix . 'bb_classes',
			$this->table_prefix . 'bb_races',
			$this->table_prefix . 'bb_players',
			$this->table_prefix . 'bb_games',
			$this->table_prefix . 'bb_gameroles',
		];

		$change = [];
		foreach ($tables as $table)
		{
			$change[$table] = [
				'columns' => [
					'game_id' => ['VCHAR:10', ''],
				],
			];
		}

		if ($this->db_tools->sql_table_exists($this->table_prefix . 'bb_specializations'))
		{
			$change[$this->table_prefix . 'bb_specializations'] = [
				'columns' => [
					'game_id' => ['VCHAR:10', ''],
				],
			];
		}

		return ['change_columns' => $change];
	}

	public function update_data()
	{
		return [
			['custom', [[$this, 'migrate_editions']]],
		];
	}

	public function migrate_editions()
	{
		$guild_table = $this->table_prefix . 'bb_guild';
		$players_table = $this->table_prefix . 'bb_players';

		$editions = ['forever', 'classic_era', 'classic_prog', 'classic_ann'];
		foreach ($editions as $edition)
		{
			$new_game_id = 'wow_' . $this->db->sql_escape($edition);

			$sql = 'UPDATE ' . $guild_table . "
				SET game_id = '" . $new_game_id . "'
				WHERE game_id = 'wow'
					AND game_edition = '" . $this->db->sql_escape($edition) . "'";
			$this->db->sql_query($sql);

			$sql = 'UPDATE ' . $players_table . "
				SET game_id = '" . $new_game_id . "'
				WHERE game_id = 'wow'
					AND player_guild_id IN (
						SELECT id FROM " . $guild_table . "
						WHERE game_id = '" . $new_game_id . "'
					)";
			$this->db->sql_query($sql);
		}
	}

	public function revert_data()
	{
		return [
			['custom', [[$this, 'revert_editions']]],
		];
	}

	public function revert_editions()
	{
		$guild_table = $this->table_prefix . 'bb_guild';
		$players_table = $this->table_prefix . 'bb_players';

		$editions = ['forever', 'classic_era', 'classic_prog', 'classic_ann'];
		foreach ($editions as $edition)
		{
			$old_game_id = 'wow_' . $this->db->sql_escape($edition);

			$sql = 'UPDATE ' . $players_table . "
				SET game_id = 'wow'
				WHERE game_id = '" . $old_game_id . "'";
			$this->db->sql_query($sql);

			$sql = 'UPDATE ' . $guild_table . "
				SET game_id = 'wow',
					game_edition = '" . $this->db->sql_escape($edition) . "'
				WHERE game_id = '" . $old_game_id . "'";
			$this->db->sql_query($sql);
		}
	}
}
