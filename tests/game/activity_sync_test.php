<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\activity_sync;

class activity_sync_test extends TestCase
{
	public function test_sync_guild_activity_inserts_new(): void
	{
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$sync = new activity_sync($db);

		$db->expects($this->atLeastOnce())
			->method('sql_query');
		$db->method('sql_fetchrow')
			->willReturn(false);
		$db->method('sql_freeresult');
		$db->method('sql_build_array')
			->willReturn(" ('value')");

		$activities = array(
			array(
				'timestamp' => '1700000000000',
				'activity' => array('type' => 'CHARACTER_ACHIEVEMENT'),
				'character' => array('name' => 'Arthas'),
			),
		);

		$result = $sync->sync_guild_activity(1, $activities, 'phpbb_news');
		$this->assertSame(1, $result['inserted']);
		$this->assertSame(0, $result['skipped']);
		$this->assertSame(1, $result['total']);
	}

	public function test_sync_guild_activity_empty_input(): void
	{
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$sync = new activity_sync($db);

		$db->method('sql_fetchrow')->willReturn(false);
		$db->method('sql_freeresult');

		$result = $sync->sync_guild_activity(1, array(), 'phpbb_news');
		$this->assertSame(0, $result['inserted']);
		$this->assertSame(0, $result['skipped']);
		$this->assertSame(0, $result['total']);
	}
}
