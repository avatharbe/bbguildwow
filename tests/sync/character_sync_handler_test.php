<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\sync;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\sync\character_sync_handler;

class character_sync_handler_test extends TestCase
{
	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $wow_api;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $db;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $imagesize;

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	protected $resolver;

	/** @var int Player id the mocked resolver returns as main */
	protected $main_id = 1;

	/** @var array Captured UPDATE payloads (data passed to sql_build_array('UPDATE', $data)) */
	protected $update_calls;

	protected function get_handler()
	{
		$this->wow_api = $this->getMockBuilder(\avathar\bbguildwow\game\wow_api::class)
			->disableOriginalConstructor()
			->getMock();
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->imagesize = $this->createMock(\FastImageSize\FastImageSize::class);

		$this->update_calls = array();
		$this->db->method('sql_build_array')->willReturnCallback(function ($mode, $data) {
			$this->update_calls[] = array('mode' => $mode, 'data' => $data);
			return "SET 'dummy'";
		});
		$this->db->method('sql_query')->willReturn(true);
		$this->db->method('sql_freeresult')->willReturn(null);

		$this->resolver = $this->getMockBuilder(\avathar\bbguild\model\player\main_character_resolver::class)
			->disableOriginalConstructor()
			->getMock();
		// By default the synced character (id 1) is the user's main.
		$this->resolver->method('resolve')->willReturnCallback(function ($ids) {
			$out = array();
			foreach ($ids as $id)
			{
				$out[$id] = array('player_id' => $this->main_id);
			}
			return $out;
		});

		return new character_sync_handler($this->wow_api, $this->db, $this->imagesize, 'phpbb_bb_players', $this->resolver);
	}

	private function player_row(array $overrides = array()): array
	{
		return array_merge(array(
			'player_id'      => 1,
			'phpbb_user_id'  => 0,
		), $overrides);
	}

	public function test_get_game_id_returns_wow(): void
	{
		$handler = $this->get_handler();

		$this->assertSame('wow', $handler->get_game_id());
	}

	public function test_get_supported_game_ids_covers_all_editions(): void
	{
		$handler = $this->get_handler();
		$ids = $handler->get_supported_game_ids();

		$this->assertContains('wow', $ids);
		$this->assertContains('wow_forever', $ids);
		$this->assertContains('wow_classic_era', $ids);
		$this->assertContains('wow_classic_prog', $ids);
		$this->assertContains('wow_classic_ann', $ids);
		$this->assertCount(5, $ids);
	}

	public function test_sync_character_delegates_player_row_to_wow_api(): void
	{
		$handler = $this->get_handler();
		$player_row = $this->player_row(array('phpbb_user_id' => 0));

		$this->wow_api->expects($this->once())
			->method('sync_character')
			->with($player_row)
			->willReturn(true);

		$this->assertTrue($handler->sync_character($player_row));
	}

	public function test_returns_false_when_wow_api_sync_fails(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(false);

		$this->db->expects($this->never())->method('sql_fetchrow');

		$result = $handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertFalse($result);
	}

	public function test_returns_true_and_skips_avatar_when_character_unclaimed(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->expects($this->never())->method('sql_fetchrow');

		$result = $handler->sync_character($this->player_row(array('phpbb_user_id' => 0)));

		$this->assertTrue($result);
	}

	public function test_skips_avatar_when_user_already_has_one(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://render.example/char.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => 'avatar.driver.upload')
		);

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(0, $this->update_calls);
	}

	public function test_sets_avatar_from_render_url_when_eligible(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://render.example/char.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);

		$this->imagesize->method('getImageSize')->willReturn(array('width' => 200, 'height' => 200));

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('UPDATE', $this->update_calls[0]['mode']);
		$data = $this->update_calls[0]['data'];
		$this->assertSame('https://render.example/char.jpg', $data['user_avatar']);
		$this->assertSame(200, $data['user_avatar_width']);
		$this->assertSame(200, $data['user_avatar_height']);
		$this->assertSame(character_sync_handler::AVATAR_DRIVER_NAME, $data['user_avatar_type']);
	}

	public function test_falls_back_to_portrait_url_when_render_missing(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'N/A', 'player_portrait_url' => 'https://portrait.example/char.jpg'),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);

		$this->imagesize->method('getImageSize')->willReturn(array('width' => 100, 'height' => 100));

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://portrait.example/char.jpg', $this->update_calls[0]['data']['user_avatar']);
	}

	public function test_skips_avatar_when_no_image_available(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => '', 'player_portrait_url' => 'N/A'),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(0, $this->update_calls);
	}

	public function test_returns_wow_api_result(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);

		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => '', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);

		$this->assertTrue($handler->sync_character($this->player_row(array('phpbb_user_id' => 5))));
	}

	public function test_sync_of_non_main_character_leaves_avatar(): void
	{
		$handler = $this->get_handler();
		$this->main_id = 2;
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db->expects($this->never())->method('sql_fetchrow');

		$this->assertTrue($handler->sync_character($this->player_row(array('phpbb_user_id' => 5))));
		$this->assertCount(0, $this->update_calls);
	}

	public function test_sync_of_main_character_sets_avatar_when_empty(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://render.example/m.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 10, 'height' => 20));

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://render.example/m.jpg', $this->update_calls[0]['data']['user_avatar']);
	}

	public function test_never_overwrites_own_avatar(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://render.example/m.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => 'avatar.driver.upload')
		);

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));
		$this->assertCount(0, $this->update_calls);
	}

	public function test_main_change_replaces_character_avatar(): void
	{
		$handler = $this->get_handler();
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => '', 'player_portrait_url' => 'https://p.example/new.jpg'),
			array('user_avatar' => '', 'user_avatar_type' => character_sync_handler::AVATAR_DRIVER_NAME)
		);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 10, 'height' => 20));

		$handler->apply_avatar(9, 5);

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://p.example/new.jpg', $this->update_calls[0]['data']['user_avatar']);
	}

	public function test_main_change_keeps_own_avatar(): void
	{
		$handler = $this->get_handler();
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://render.example/new.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => 'avatar.driver.local')
		);

		$handler->apply_avatar(9, 5);
		$this->assertCount(0, $this->update_calls);
	}

	public function test_null_resolver_fills_empty_avatar_for_any_character(): void
	{
		$this->wow_api = $this->createMock(\avathar\bbguildwow\game\wow_api::class);
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->imagesize = $this->createMock(\FastImageSize\FastImageSize::class);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 10, 'height' => 10));
		$this->update_calls = array();
		$this->db->method('sql_build_array')->willReturnCallback(function ($mode, $data) {
			$this->update_calls[] = $data;
			return "SET 'x'";
		});
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://r.example/a.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);
		$handler = new character_sync_handler($this->wow_api, $this->db, $this->imagesize, 'phpbb_bb_players');

		$this->assertTrue($handler->sync_character($this->player_row(array('phpbb_user_id' => 5))));
		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://r.example/a.jpg', $this->update_calls[0]['user_avatar']);
	}

	public function test_null_resolver_updates_own_character_avatar(): void
	{
		$this->wow_api = $this->createMock(\avathar\bbguildwow\game\wow_api::class);
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->imagesize = $this->createMock(\FastImageSize\FastImageSize::class);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 10, 'height' => 10));
		$this->update_calls = array();
		$this->db->method('sql_build_array')->willReturnCallback(function ($mode, $data) {
			$this->update_calls[] = $data;
			return "SET 'x'";
		});
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://r.example/new.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => 'https://r.example/old.jpg', 'user_avatar_type' => character_sync_handler::AVATAR_DRIVER_NAME)
		);
		$handler = new character_sync_handler($this->wow_api, $this->db, $this->imagesize, 'phpbb_bb_players');

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));
		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://r.example/new.jpg', $this->update_calls[0]['user_avatar']);
	}

	public function test_null_resolver_does_not_replace_user_chosen_avatar(): void
	{
		$this->wow_api = $this->createMock(\avathar\bbguildwow\game\wow_api::class);
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->imagesize = $this->createMock(\FastImageSize\FastImageSize::class);
		$this->imagesize->expects($this->never())->method('getImageSize');
		$this->db->expects($this->never())->method('sql_build_array');
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://r.example/new.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => 'https://r.example/custom.jpg', 'user_avatar_type' => 'avatar.driver.upload')
		);
		$handler = new character_sync_handler($this->wow_api, $this->db, $this->imagesize, 'phpbb_bb_players');

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));
	}

	public function test_unchanged_character_avatar_skips_fetch_and_update(): void
	{
		$handler = $this->get_handler();
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow', 'player_render_url' => 'https://r.example/same.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => 'https://r.example/same.jpg', 'user_avatar_type' => character_sync_handler::AVATAR_DRIVER_NAME)
		);
		$this->imagesize->expects($this->never())->method('getImageSize');

		$handler->apply_avatar(9, 5);
		$this->assertCount(0, $this->update_calls);
	}

	public function test_non_wow_character_never_sets_avatar(): void
	{
		$handler = $this->get_handler();
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'aion', 'player_render_url' => 'https://r.example/x.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);
		$this->imagesize->expects($this->never())->method('getImageSize');

		$handler->apply_avatar(9, 5);
		$this->assertCount(0, $this->update_calls);
	}

	public function test_edition_game_id_sets_avatar(): void
	{
		$handler = $this->get_handler();
		$this->wow_api->method('sync_character')->willReturn(true);
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow_forever', 'player_render_url' => 'https://r.example/forever.jpg', 'player_portrait_url' => ''),
			array('user_avatar' => '', 'user_avatar_type' => '')
		);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 200, 'height' => 200));

		$handler->sync_character($this->player_row(array('phpbb_user_id' => 5)));

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://r.example/forever.jpg', $this->update_calls[0]['data']['user_avatar']);
	}

	public function test_apply_avatar_accepts_edition_game_id(): void
	{
		$handler = $this->get_handler();
		$this->db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(
			array('game_id' => 'wow_classic_era', 'player_render_url' => '', 'player_portrait_url' => 'https://p.example/classic.jpg'),
			array('user_avatar' => '', 'user_avatar_type' => character_sync_handler::AVATAR_DRIVER_NAME)
		);
		$this->imagesize->method('getImageSize')->willReturn(array('width' => 10, 'height' => 20));

		$handler->apply_avatar(9, 5);

		$this->assertCount(1, $this->update_calls);
		$this->assertSame('https://p.example/classic.jpg', $this->update_calls[0]['data']['user_avatar']);
	}
}
