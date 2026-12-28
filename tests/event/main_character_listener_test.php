<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\tests\event;

use avathar\bbguildwow\event\main_character_listener;
use avathar\bbguildwow\game\class_colours;
use PHPUnit\Framework\TestCase;

class main_character_listener_test extends TestCase
{
	/** @var string[] */
	private $queries = [];

	/** @var \PHPUnit\Framework\MockObject\MockObject */
	private $template;

	/**
	 * @param array $points rows of the achievement query
	 * @param array $gear   rows of the equipment query
	 */
	private function make_listener(array $points = [], array $gear = []): main_character_listener
	{
		$this->queries = [];
		$queue = [];
		$test = $this;

		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->method('sql_in_set')->willReturnCallback(function ($col, $ids) {
			return $col . ' IN (' . implode(',', $ids) . ')';
		});
		$db->method('sql_query')->willReturnCallback(function ($sql) use (&$queue, $points, $gear, $test) {
			$test->queries[] = $sql;
			$queue = (strpos($sql, 'bb_achievement_track') !== false) ? $points : $gear;

			return $sql;
		});
		$db->method('sql_fetchrow')->willReturnCallback(function () use (&$queue) {
			return array_shift($queue) ?? false;
		});

		$resolver = $this->createMock(\avathar\bbguild\model\admin\asset_url_resolver::class);
		$resolver->method('resolve_render_url')->willReturnCallback(function ($url) {
			return $url === '' ? '' : 'resolved:' . $url;
		});
		$path_helper = $this->createMock(\phpbb\path_helper::class);
		$path_helper->method('get_web_root_path')->willReturn('./');

		$metrics = new \avathar\bbguildwow\game\character_metrics(
			$db, 'bb_players', 'bb_player_equipment', 'bb_achievement', 'bb_achievement_track', 'bb_achievement_category'
		);

		$helper = $this->createMock(\phpbb\controller\helper::class);
		$helper->method('route')->willReturn('/guild/character/0/card');
		$this->template = $this->createMock(\phpbb\template\template::class);
		$template = $this->template;

		return new main_character_listener($metrics, $resolver, $path_helper, $helper, $template, $this->createMock(\avathar\bbguildwow\sync\character_sync_handler::class));
	}

	private function make_event(array $row = [], array $tpl = []): \phpbb\event\data
	{
		$row += [
			'game_id' => 'wow', 'player_id' => 7, 'player_class_id' => 10,
			'faction_id' => 1, 'page_player_ids' => [7],
		];
		$tpl += ['U_BBGUILD_CHAR' => 'http://x/char', 'S_BBGUILD_CHAR_CARD' => false];

		return new \phpbb\event\data(['player_row' => $row, 'tpl_ary' => $tpl, 'context' => 'viewtopic']);
	}

	private function gear_row(int $pid, string $slot, int $level, string $render = ''): array
	{
		return ['player_id' => $pid, 'player_render_url' => $render, 'slot_type' => $slot, 'item_level' => $level];
	}

	public function test_non_wow_character_untouched(): void
	{
		$listener = $this->make_listener();
		$event = $this->make_event(['game_id' => 'aion']);
		$before = $event['tpl_ary'];

		$listener->on_display($event);

		$this->assertSame($before, $event['tpl_ary']);
		$this->assertSame([], $this->queries);
	}

	public function test_edition_game_id_is_accepted(): void
	{
		$listener = $this->make_listener();
		$event = $this->make_event(['game_id' => 'wow_forever']);

		$listener->on_display($event);

		$this->assertArrayHasKey('BBGUILD_CHAR_CLASS_COLOUR', $event['tpl_ary']);
	}

	public function test_class_colour_for_monk(): void
	{
		$listener = $this->make_listener();
		$event = $this->make_event();

		$listener->on_display($event);

		$this->assertSame('#00FF98', $event['tpl_ary']['BBGUILD_CHAR_CLASS_COLOUR']);
		$this->assertSame('#00FF98', class_colours::by_class_id(10));
	}

	public function test_class_colour_unknown_class_is_null(): void
	{
		$this->assertNull(class_colours::by_class_id(0));
		$this->assertNull(class_colours::by_class_id(99));

		$event = $this->make_event(['player_class_id' => 99]);
		$this->make_listener()->on_display($event);
		$this->assertSame('', $event['tpl_ary']['BBGUILD_CHAR_CLASS_COLOUR']);
	}

	public function test_all_colours_are_valid_hex(): void
	{
		foreach (class_colours::COLOURS as $id => $colour)
		{
			$this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $colour);
			$this->assertSame($colour, class_colours::by_class_id($id));
		}
		$this->assertCount(13, class_colours::COLOURS);
	}

	public function test_item_level_average_excludes_shirt_and_tabard(): void
	{
		$listener = $this->make_listener([], [
			$this->gear_row(7, 'HEAD', 600),
			$this->gear_row(7, 'CHEST', 611),
			$this->gear_row(7, 'SHIRT', 1),
			$this->gear_row(7, 'TABARD', 1),
			$this->gear_row(7, 'FEET', 0),
		]);
		$event = $this->make_event();

		$listener->on_display($event);

		// (600 + 611) / 2 = 605.5 -> 606
		$this->assertSame(606, $event['tpl_ary']['BBGUILD_CHAR_ITEM_LEVEL']);
	}

	public function test_achievement_points_summed(): void
	{
		$listener = $this->make_listener([['player_id' => 7, 'earned' => '1250']]);
		$event = $this->make_event();

		$listener->on_display($event);

		$this->assertSame(1250, $event['tpl_ary']['BBGUILD_CHAR_ACHIEVEMENTS']);
	}

	/**
	 * The points query must select the same set as the achievements tab
	 * (character categories + the category_id = 0 "uncategorized" root).
	 */
	public function test_achievement_points_sql_matches_the_tab_rule(): void
	{
		$listener = $this->make_listener();
		$listener->on_display($this->make_event(['page_player_ids' => [7, 8]]));

		$sql = preg_replace('/\s+/', ' ', $this->queries[0]);
		$this->assertStringContainsString('SUM(a.points)', $sql);
		$this->assertStringContainsString('t.achievements_completed > 0', $sql);
		$this->assertStringContainsString("a.game_id = 'wow'", $sql);
		$this->assertStringContainsString('LEFT JOIN bb_achievement_category cat', $sql);
		$this->assertStringContainsString("cat.game_id = 'wow'", $sql);
		$this->assertStringContainsString('cat.is_guild_category = 0', $sql);
		$this->assertStringContainsString('(a.category_id = 0 OR cat.id IS NOT NULL)', $sql);
		$this->assertStringContainsString('t.player_id IN (7,8)', $sql);
		$this->assertStringContainsString('GROUP BY t.player_id', $sql);
	}

	public function test_render_and_faction_icon(): void
	{
		$listener = $this->make_listener([], [$this->gear_row(7, 'HEAD', 600, 'https://r/x.png')]);
		$event = $this->make_event(['faction_id' => 2]);
		$listener->on_display($event);

		$this->assertSame('resolved:https://r/x.png', $event['tpl_ary']['BBGUILD_CHAR_RENDER']);
		$this->assertSame('./ext/avathar/bbguildwow/images/roster_classes/wow_horde.png', $event['tpl_ary']['BBGUILD_CHAR_FACTION_ICON']);

		$event = $this->make_event(['faction_id' => 1]);
		$listener->on_display($event);
		$this->assertStringEndsWith('wow_alliance.png', $event['tpl_ary']['BBGUILD_CHAR_FACTION_ICON']);

		$event = $this->make_event(['faction_id' => 0]);
		$listener->on_display($event);
		$this->assertSame('', $event['tpl_ary']['BBGUILD_CHAR_FACTION_ICON']);
	}

	public function test_card_flag_set_when_link_present(): void
	{
		$event = $this->make_event();
		$this->make_listener()->on_display($event);

		$this->assertTrue($event['tpl_ary']['S_BBGUILD_CHAR_CARD']);
	}

	public function test_card_flag_respects_core_false(): void
	{
		$event = $this->make_event([], ['U_BBGUILD_CHAR' => '']);
		$this->make_listener()->on_display($event);

		$this->assertFalse($event['tpl_ary']['S_BBGUILD_CHAR_CARD']);
	}

	public function test_one_query_per_page_for_many_characters(): void
	{
		$ids = [7, 8, 9];
		$listener = $this->make_listener(
			[['player_id' => 8, 'earned' => '40']],
			[$this->gear_row(7, 'HEAD', 500), $this->gear_row(8, 'HEAD', 600), $this->gear_row(9, 'HEAD', 700)]
		);

		$results = [];
		foreach ($ids as $id)
		{
			$event = $this->make_event(['player_id' => $id, 'page_player_ids' => $ids]);
			$listener->on_display($event);
			$results[$id] = $event['tpl_ary'];
		}

		$this->assertCount(2, $this->queries);
		$this->assertStringContainsString('IN (7,8,9)', $this->queries[0]);
		$this->assertSame(500, $results[7]['BBGUILD_CHAR_ITEM_LEVEL']);
		$this->assertSame(700, $results[9]['BBGUILD_CHAR_ITEM_LEVEL']);
		$this->assertSame(40, $results[8]['BBGUILD_CHAR_ACHIEVEMENTS']);
		$this->assertSame(0, $results[9]['BBGUILD_CHAR_ACHIEVEMENTS']);
	}

	public function test_page_var_assigned_only_with_link(): void
	{
		$listener = $this->make_listener();
		$this->template->expects($this->once())->method('assign_var')->with('U_BBGUILDWOW_CARD', '/guild/character/0/card');
		$listener->on_display($this->make_event());

		$listener = $this->make_listener();
		$this->template->expects($this->never())->method('assign_var');
		$listener->on_display($this->make_event([], ['U_BBGUILD_CHAR' => '']));
	}

	public function test_main_changed_applies_new_main_avatar(): void
	{
		$handler = $this->createMock(\avathar\bbguildwow\sync\character_sync_handler::class);
		$handler->expects($this->once())->method('apply_avatar')->with(9, 5);
		$listener = $this->make_listener_with_handler($handler);

		$listener->on_main_changed(new \phpbb\event\data(['user_id' => 5, 'old_player_id' => 3, 'new_player_id' => 9]));
	}

	public function test_main_changed_to_none_leaves_avatar(): void
	{
		$handler = $this->createMock(\avathar\bbguildwow\sync\character_sync_handler::class);
		$handler->expects($this->never())->method('apply_avatar');
		$listener = $this->make_listener_with_handler($handler);

		$listener->on_main_changed(new \phpbb\event\data(['user_id' => 5, 'old_player_id' => 3, 'new_player_id' => 0]));
	}

	private function make_listener_with_handler($handler): main_character_listener
	{
		return new main_character_listener(
			$this->createMock(\avathar\bbguildwow\game\character_metrics::class),
			$this->createMock(\avathar\bbguild\model\admin\asset_url_resolver::class),
			$this->createMock(\phpbb\path_helper::class),
			$this->createMock(\phpbb\controller\helper::class),
			$this->createMock(\phpbb\template\template::class),
			$handler
		);
	}
}
