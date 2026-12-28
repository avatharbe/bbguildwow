<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\cron;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\api_credentials;

class sync_guild_test extends TestCase
{
	/** @var \phpbb\config\config */
	protected $config;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $db;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $log;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $wow_api;

	protected function get_task(array $config_data = array())
	{
		$defaults = array(
			'bbguild_wow_sync_enabled'     => 0,
			'bbguild_wow_sync_interval'    => 21600,
			'bbguild_wow_last_sync'        => 0,
			'bbguild_wow_last_sync_result' => '',
		);

		$this->config = new \phpbb\config\config(array_merge($defaults, $config_data));
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->log = $this->getMockBuilder(\avathar\bbguild\model\admin\log::class)
			->disableOriginalConstructor()
			->getMock();
		$this->wow_api = $this->getMockBuilder(\avathar\bbguildwow\game\wow_api::class)
			->disableOriginalConstructor()
			->getMock();

		$this->db->method('sql_query')->willReturn(true);
		$this->db->method('sql_freeresult')->willReturn(null);
		$this->db->method('sql_build_array')->willReturn("'dummy'");

		// Benign defaults for the activity-feed step so tests focused on
		// roster-sync behavior aren't affected by it. Tests that actually
		// exercise activity sync override these explicitly.
		$this->wow_api->method('fetch_guild_activity')->willReturn(array('activities' => array()));
		$this->wow_api->method('sync_guild_activity')->willReturn(array('inserted' => 0, 'skipped' => 0, 'total' => 0));

		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn(true);
		$credentials->method('get_default_region')->willReturn('us');

		return new \avathar\bbguildwow\cron\task\sync_guild(
			$this->config,
			$this->db,
			$this->log,
			$this->wow_api,
			'phpbb_bb_guild',
			$credentials
		);
	}

	private function make_guild_row(array $overrides = array()): array
	{
		return array_merge(array(
			'id'           => 5,
			'name'         => 'Test Guild',
			'realm'        => 'Area 52',
			'region'       => '',
			'min_armory'   => 0,
			'game_id'      => 'wow',
		), $overrides);
	}

	public function test_is_runnable_false_when_disabled()
	{
		$task = $this->get_task(array('bbguild_wow_sync_enabled' => 0));

		$this->assertFalse($task->is_runnable());
	}

	public function test_is_runnable_true_when_enabled()
	{
		$task = $this->get_task(array('bbguild_wow_sync_enabled' => 1));

		$this->assertTrue($task->is_runnable());
	}

	public function test_should_run_true_when_never_synced()
	{
		$task = $this->get_task(array('bbguild_wow_last_sync' => 0));

		$this->assertTrue($task->should_run());
	}

	public function test_should_run_true_after_interval_elapsed()
	{
		$task = $this->get_task(array(
			'bbguild_wow_sync_interval' => 3600,
			'bbguild_wow_last_sync'     => time() - 3601,
		));

		$this->assertTrue($task->should_run());
	}

	public function test_should_run_false_within_interval()
	{
		$task = $this->get_task(array(
			'bbguild_wow_sync_interval' => 3600,
			'bbguild_wow_last_sync'     => time() - 60,
		));

		$this->assertFalse($task->should_run());
	}

	public function test_should_run_uses_default_interval_when_zero()
	{
		$task = $this->get_task(array(
			'bbguild_wow_sync_interval' => 0,
			'bbguild_wow_last_sync'     => time() - 100,
		));

		// 100s ago is within the 21600s (6h) default, so no run yet.
		$this->assertFalse($task->should_run());
	}

	public function test_run_skips_and_logs_when_credentials_missing()
	{
		$config = new \phpbb\config\config(array(
			'bbguild_wow_sync_enabled'  => 1,
			'bbguild_wow_sync_interval' => 21600,
			'bbguild_wow_last_sync'     => 0,
		));
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$log = $this->getMockBuilder(\avathar\bbguild\model\admin\log::class)->disableOriginalConstructor()->getMock();
		$wow_api = $this->getMockBuilder(\avathar\bbguildwow\game\wow_api::class)->disableOriginalConstructor()->getMock();
		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn(false);

		$task = new \avathar\bbguildwow\cron\task\sync_guild(
			$config, $db, $log, $wow_api, 'phpbb_bb_guild', $credentials
		);

		$wow_api->expects($this->never())->method('fetch_guild_data');

		$log->expects($this->once())
			->method('log_insert')
			->with($this->callback(function ($values) {
				return $values['log_type'] === 'L_ERROR_ROSTER_SYNCED' && $values['log_result'] === 'L_ERROR';
			}));

		$task->run();

		$this->assertGreaterThan(0, (int) $config['bbguild_wow_last_sync']);
	}

	public function test_run_syncs_single_guild_success()
	{
		$task = $this->get_task();

		$guild_row = $this->make_guild_row();

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			$guild_row,
			false
		);

		$member_data = array(array('character' => array('name' => 'Player1')));

		$this->wow_api->expects($this->once())
			->method('fetch_guild_data')
			->with('Test Guild', 'Area 52', 'us', $this->anything())
			->willReturn(array('members' => $member_data));

		$this->wow_api->expects($this->once())
			->method('process_guild_data')
			->willReturn(array('faction' => 2, 'playercount' => 1));

		$this->wow_api->expects($this->once())
			->method('save_guild_extension')
			->with(5, $this->anything());

		$this->wow_api->expects($this->once())
			->method('sync_guild_members')
			->with($member_data, 5, 'us', 0);

		$this->log->expects($this->once())
			->method('log_insert')
			->with($this->callback(function ($values) {
				return $values['log_type'] === 'L_ACTION_ROSTER_SYNCED';
			}));

		$task->run();

		$this->assertGreaterThan(0, (int) $this->config['bbguild_wow_last_sync']);
	}

	public function test_run_logs_error_and_continues_when_guild_api_errors()
	{
		$task = $this->get_task();

		$guild_row = $this->make_guild_row();

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			$guild_row,
			false
		);

		$this->wow_api->expects($this->once())
			->method('fetch_guild_data')
			->willReturn(array('code' => 404, 'detail' => 'Not found'));

		$this->wow_api->expects($this->never())->method('sync_guild_members');

		$this->log->expects($this->once())
			->method('log_insert')
			->with($this->callback(function ($values) {
				return $values['log_type'] === 'L_ERROR_ARMORY_DOWN';
			}));

		$task->run();

		$this->assertGreaterThan(0, (int) $this->config['bbguild_wow_last_sync']);
	}

	public function test_run_isolates_exception_per_guild_and_continues()
	{
		$task = $this->get_task();

		$guild_row_1 = $this->make_guild_row(array('id' => 5, 'name' => 'Guild One'));
		$guild_row_2 = $this->make_guild_row(array('id' => 6, 'name' => 'Guild Two'));

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			$guild_row_1,
			$guild_row_2,
			false
		);

		$member_data = array(array('character' => array('name' => 'Player1')));

		$fetch_call_count = 0;
		$this->wow_api->expects($this->exactly(2))
			->method('fetch_guild_data')
			->willReturnCallback(function () use (&$fetch_call_count, $member_data) {
				$fetch_call_count++;
				if ($fetch_call_count === 1)
				{
					throw new \avathar\bbguildwow\api\battlenet_api_exception('boom');
				}
				return array('members' => $member_data);
			});

		$this->wow_api->method('process_guild_data')->willReturn(array());

		$this->wow_api->expects($this->once())
			->method('sync_guild_members')
			->with($member_data, 6, 'us', 0);

		$log_types = array();
		$this->log->expects($this->exactly(2))
			->method('log_insert')
			->willReturnCallback(function ($values) use (&$log_types) {
				$log_types[] = $values['log_type'];
				return true;
			});

		$task->run();

		$this->assertContains('L_ERROR_ROSTER_SYNCED', $log_types);
		$this->assertContains('L_ACTION_ROSTER_SYNCED', $log_types);
	}

	public function test_run_records_last_sync_result_summary_on_success()
	{
		$task = $this->get_task();

		$guild_row = $this->make_guild_row();

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			$guild_row,
			false
		);

		$this->wow_api->method('fetch_guild_data')->willReturn(array('members' => array()));
		$this->wow_api->method('process_guild_data')->willReturn(array());

		$task->run();

		$this->assertStringContainsString('1 guild', (string) $this->config['bbguild_wow_last_sync_result']);
	}

	public function test_run_records_last_sync_result_when_credentials_missing()
	{
		$config = new \phpbb\config\config(array(
			'bbguild_wow_sync_enabled'  => 1,
			'bbguild_wow_sync_interval' => 21600,
			'bbguild_wow_last_sync'     => 0,
		));
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$log = $this->getMockBuilder(\avathar\bbguild\model\admin\log::class)->disableOriginalConstructor()->getMock();
		$wow_api = $this->getMockBuilder(\avathar\bbguildwow\game\wow_api::class)->disableOriginalConstructor()->getMock();
		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn(false);

		$task = new \avathar\bbguildwow\cron\task\sync_guild(
			$config, $db, $log, $wow_api, 'phpbb_bb_guild', $credentials
		);

		$task->run();

		$this->assertStringContainsString('credentials', (string) $config['bbguild_wow_last_sync_result']);
	}

	public function test_run_syncs_activity_feed_for_each_guild()
	{
		$activities = array(array('activity' => array('type' => 'CHARACTER_ACHIEVEMENT')));

		$task = $this->get_task_with_activity_behavior(function ($wow_api) use ($activities) {
			$wow_api->expects($this->once())
				->method('fetch_guild_activity')
				->with('Test Guild', 'Area 52', 'us', 'retail')
				->willReturn(array('activities' => $activities));

			$wow_api->expects($this->once())
				->method('sync_guild_activity')
				->with(5, $activities);
		});

		$task->run();
	}

	/**
	 * Builds a task with a fresh wow_api mock whose fetch_guild_activity()
	 * behaves per $activity_behavior (a callable applied to the mock's
	 * expectation), independent of the shared get_task() defaults — used
	 * by the two isolation tests below.
	 */
	private function get_task_with_activity_behavior(callable $activity_behavior, array $guild_row = null)
	{
		$defaults = array(
			'bbguild_wow_sync_enabled'     => 0,
			'bbguild_wow_sync_interval'    => 21600,
			'bbguild_wow_last_sync'        => 0,
			'bbguild_wow_last_sync_result' => '',
		);
		$this->config = new \phpbb\config\config($defaults);
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->db->method('sql_query')->willReturn(true);
		$this->db->method('sql_freeresult')->willReturn(null);
		$this->db->method('sql_build_array')->willReturn("'dummy'");
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			$guild_row ?? $this->make_guild_row(),
			false
		);

		$this->log = $this->getMockBuilder(\avathar\bbguild\model\admin\log::class)
			->disableOriginalConstructor()
			->getMock();

		$this->wow_api = $this->getMockBuilder(\avathar\bbguildwow\game\wow_api::class)
			->disableOriginalConstructor()
			->getMock();
		$this->wow_api->method('fetch_guild_data')->willReturn(array('members' => array()));
		$this->wow_api->method('process_guild_data')->willReturn(array());
		$activity_behavior($this->wow_api);

		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn(true);
		$credentials->method('get_default_region')->willReturn('us');

		return new \avathar\bbguildwow\cron\task\sync_guild(
			$this->config,
			$this->db,
			$this->log,
			$this->wow_api,
			'phpbb_bb_guild',
			$credentials
		);
	}

	public function test_run_uses_edition_from_guild_game_id()
	{
		$guild = $this->make_guild_row(array('name' => 'Forever Guild', 'realm' => 'Mankrik', 'game_id' => 'wow_forever'));
		$task = $this->get_task_with_activity_behavior(function ($wow_api) {
			$wow_api->expects($this->once())
				->method('fetch_guild_activity')
				->with('Forever Guild', 'Mankrik', 'us', 'forever')
				->willReturn(array('activities' => array()));
		}, $guild);

		$task->run();
	}

	public function test_run_logs_error_and_continues_when_activity_fetch_fails()
	{
		$task = $this->get_task_with_activity_behavior(function ($wow_api) {
			$wow_api->method('fetch_guild_activity')->willReturn(false);
			$wow_api->expects($this->never())->method('sync_guild_activity');
		});

		$log_types = array();
		$this->log->method('log_insert')->willReturnCallback(function ($values) use (&$log_types) {
			$log_types[] = $values['log_type'];
			return true;
		});

		$task->run();

		$this->assertContains('L_ACTION_ROSTER_SYNCED', $log_types);
		$this->assertContains('L_ERROR_ARMORY_DOWN', $log_types);
	}

	public function test_run_isolates_activity_exception_from_roster_sync()
	{
		$task = $this->get_task_with_activity_behavior(function ($wow_api) {
			$wow_api->method('fetch_guild_activity')->willThrowException(new \RuntimeException('boom'));
		});

		$log_types = array();
		$this->log->method('log_insert')->willReturnCallback(function ($values) use (&$log_types) {
			$log_types[] = $values['log_type'];
			return true;
		});

		$task->run();

		// Roster sync must still succeed despite the activity-feed exception.
		$this->assertContains('L_ACTION_ROSTER_SYNCED', $log_types);
		$this->assertContains('L_ERROR_ARMORY_DOWN', $log_types);
	}
}
