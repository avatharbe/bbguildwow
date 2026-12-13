<?php
/**
 * bbGuild WoW Extension — enable character avatar driver
 *
 * phpBB's avatar manager checks config['allow_avatar_<config_name>'] to
 * decide whether a driver is active. Without this config entry the driver
 * is silently disabled and forum posts show no avatar even though the
 * user_avatar row is correctly written (#60).
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\migrations\v220;

class enable_avatar_driver extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return [
			'\avathar\bbguildwow\migrations\v210\release_2_1_0',
		];
	}

	public function update_data()
	{
		return [
			['config.add', ['allow_avatar_bbguildwow_character', 1]],
		];
	}

	public function revert_data()
	{
		return [
			['config.remove', ['allow_avatar_bbguildwow_character']],
		];
	}
}
