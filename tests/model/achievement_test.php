<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 * Unit tests for achievement_sync::set_player_achievements() and
 * achievement_repository::get_player_achievement_tree(). Split from
 * the former model/achievement_test as part of #66.
 */

namespace avathar\bbguildwow\tests\model;

use avathar\bbguildwow\game\achievement_sync;
use avathar\bbguildwow\game\achievement_repository;
use PHPUnit\Framework\TestCase;

class achievement_test extends TestCase
{
	private function make_sync($db): achievement_sync
	{
		$cache = $this->getMockBuilder(\phpbb\cache\service::class)
			->disableOriginalConstructor()->getMock();

		return new achievement_sync(
			$db, $cache,
			'bb_achievement_track', 'bb_achievement', 'bb_achievement_rewards',
			'bb_criteria_track', 'bb_achievement_criteria', 'bb_relations', 'bb_guild_wow',
			'bb_achievement_category'
		);
	}

	private function make_repository($db): achievement_repository
	{
		$cache = $this->getMockBuilder(\phpbb\cache\service::class)
			->disableOriginalConstructor()->getMock();
		$util = $this->getMockBuilder(\avathar\bbguild\model\admin\util::class)
			->disableOriginalConstructor()->getMock();

		return new achievement_repository(
			$db, $cache, $util,
			'bb_achievement_track', 'bb_achievement', 'bb_achievement_rewards',
			'bb_criteria_track', 'bb_achievement_criteria', 'bb_relations', 'bb_guild_wow',
			'bb_achievement_category'
		);
	}

	public function test_set_player_achievements_deletes_old_rows_and_inserts_new_ones(): void
	{
		$deleted_sql = '';
		$multi_insert_calls = array();

		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->method('sql_query')->willReturnCallback(function ($sql) use (&$deleted_sql) {
			if (str_starts_with($sql, 'DELETE'))
			{
				$deleted_sql = $sql;
			}
			return true;
		});
		$db->method('sql_escape')->willReturnArgument(0);
		$db->method('sql_fetchrow')->willReturnOnConsecutiveCalls(array('id' => 6), false);
		$db->method('sql_multi_insert')->willReturnCallback(function ($table, $rows) use (&$multi_insert_calls) {
			$multi_insert_calls[] = array('table' => $table, 'rows' => $rows);
		});

		$sync = $this->make_sync($db);

		$result = $sync->set_player_achievements('wow', 42, array('achievements' => array(
			array('achievement' => array('id' => 6, 'name' => 'Level 10'), 'completed_timestamp' => 1000),
			array('achievement' => array('id' => 7, 'name' => 'Level 20'), 'completed_timestamp' => 0),
		)));

		$this->assertSame(array('success' => true, 'count' => 2), $result);
		$this->assertStringContainsString('DELETE FROM bb_achievement_track', $deleted_sql);
		$this->assertStringContainsString('WHERE player_id = 42', $deleted_sql);

		$this->assertCount(2, $multi_insert_calls);
		$this->assertSame('bb_achievement_track', $multi_insert_calls[0]['table']);
		$this->assertSame(
			array(
				array('guild_id' => 0, 'player_id' => 42, 'achievement_id' => 6, 'achievements_completed' => 1000),
				array('guild_id' => 0, 'player_id' => 42, 'achievement_id' => 7, 'achievements_completed' => 0),
			),
			$multi_insert_calls[0]['rows']
		);

		$this->assertSame('bb_achievement', $multi_insert_calls[1]['table']);
		$this->assertCount(1, $multi_insert_calls[1]['rows']);
		$this->assertSame(7, $multi_insert_calls[1]['rows'][0]['id']);
		$this->assertSame('Level 20', $multi_insert_calls[1]['rows'][0]['title']);
		$this->assertSame('wow', $multi_insert_calls[1]['rows'][0]['game_id']);
	}

	public function test_set_player_achievements_empty_response_is_a_no_op(): void
	{
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->expects($this->never())->method('sql_query');
		$db->expects($this->never())->method('sql_multi_insert');

		$sync = $this->make_sync($db);
		$result = $sync->set_player_achievements('wow', 42, array('achievements' => array()));

		$this->assertSame(array('success' => false, 'count' => 0), $result);
	}

	public function test_set_player_achievements_skips_entries_with_no_achievement_id(): void
	{
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->method('sql_query')->willReturn(true);
		$db->method('sql_escape')->willReturnArgument(0);
		$db->method('sql_fetchrow')->willReturn(false);

		$inserted_rows = null;
		$db->method('sql_multi_insert')->willReturnCallback(function ($table, $rows) use (&$inserted_rows) {
			if ($table === 'bb_achievement_track')
			{
				$inserted_rows = $rows;
			}
		});

		$sync = $this->make_sync($db);
		$result = $sync->set_player_achievements('wow', 42, array('achievements' => array(
			array('completed_timestamp' => 1000),
		)));

		$this->assertSame(array('success' => true, 'count' => 0), $result);
		$this->assertNull($inserted_rows);
	}

	/**
	 * Routes each of get_player_achievement_tree()'s three queries
	 * to its own queued dataset by matching a distinctive SQL substring.
	 */
	private function make_tree_db(array $categories, array $totals, array $completed): \PHPUnit\Framework\MockObject\MockObject
	{
		$data = array();
		$next_id = 0;

		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->method('sql_escape')->willReturnArgument(0);
		$db->method('sql_query')->willReturnCallback(function ($sql) use (&$data, &$next_id, $categories, $totals, $completed) {
			$id = $next_id++;
			if (str_contains($sql, 'is_guild_category = 0 ORDER BY display_order'))
			{
				$data[$id] = $categories;
			}
			else if (str_contains($sql, 'GROUP BY a.category_id'))
			{
				$data[$id] = $totals;
			}
			else if (str_contains($sql, 'ac.achievements_completed > 0'))
			{
				$data[$id] = $completed;
			}
			else
			{
				$data[$id] = array();
			}
			return $id;
		});
		$db->method('sql_fetchrow')->willReturnCallback(function ($result) use (&$data) {
			return empty($data[$result]) ? false : array_shift($data[$result]);
		});
		$db->method('sql_freeresult')->willReturn(true);

		return $db;
	}

	public function test_get_player_achievement_tree_rolls_up_children_and_surfaces_uncategorized(): void
	{
		$categories = array(
			array('id' => 1, 'name' => 'Quests', 'parent_id' => 0, 'display_order' => 0),
			array('id' => 11, 'name' => 'Outland', 'parent_id' => 1, 'display_order' => 0),
			array('id' => 2, 'name' => 'Exploration', 'parent_id' => 0, 'display_order' => 1),
		);
		$totals = array(
			array('category_id' => 1, 'total_count' => 5, 'completed_count' => 1, 'total_points' => 50, 'earned_points' => 10),
			array('category_id' => 11, 'total_count' => 3, 'completed_count' => 1, 'total_points' => 30, 'earned_points' => 5),
			array('category_id' => 2, 'total_count' => 5, 'completed_count' => 1, 'total_points' => 50, 'earned_points' => 10),
		);
		$completed = array(
			array('id' => 201, 'title' => 'Quest A', 'description' => '', 'points' => 10, 'icon' => '', 'category_id' => 1, 'achievements_completed' => 3000),
			array('id' => 202, 'title' => 'Outland Quest B', 'description' => '', 'points' => 5, 'icon' => '', 'category_id' => 11, 'achievements_completed' => 2000),
			array('id' => 203, 'title' => 'Explore C', 'description' => '', 'points' => 10, 'icon' => '', 'category_id' => 2, 'achievements_completed' => 1000),
			array('id' => 204, 'title' => 'Mystery D', 'description' => '', 'points' => 5, 'icon' => '', 'category_id' => 0, 'achievements_completed' => 500),
		);

		$repo = $this->make_repository($this->make_tree_db($categories, $totals, $completed));
		$tree = $repo->get_player_achievement_tree('wow', 42);

		$this->assertCount(3, $tree);

		$quests = $tree[0];
		$this->assertSame(1, $quests['id']);
		$this->assertSame(8, $quests['total_count']);
		$this->assertSame(2, $quests['completed_count']);
		$this->assertSame(80, $quests['total_points']);
		$this->assertSame(15, $quests['earned_points']);
		$this->assertSame(25, $quests['percent']);
		$this->assertCount(1, $quests['achievements']);
		$this->assertSame(201, $quests['achievements'][0]['id']);
		$this->assertSame('Quest A', $quests['achievements'][0]['title']);

		$this->assertCount(1, $quests['children']);
		$outland = $quests['children'][0];
		$this->assertSame('Outland', $outland['name']);
		$this->assertSame(3, $outland['total_count']);
		$this->assertSame('Outland Quest B', $outland['achievements'][0]['title']);
		$this->assertSame(array(), $outland['children']);

		$exploration = $tree[1];
		$this->assertSame('Exploration', $exploration['name']);
		$this->assertSame(array(), $exploration['children']);

		$uncategorized = $tree[2];
		$this->assertSame(0, $uncategorized['id']);
		$this->assertSame('Uncategorized', $uncategorized['name']);
		$this->assertSame(1, $uncategorized['total_count']);
		$this->assertSame('Mystery D', $uncategorized['achievements'][0]['title']);
	}

	public function test_get_player_achievement_tree_drops_categories_with_no_achievements(): void
	{
		$categories = array(
			array('id' => 9, 'name' => 'Empty Category', 'parent_id' => 0, 'display_order' => 0),
		);

		$repo = $this->make_repository($this->make_tree_db($categories, array(), array()));
		$tree = $repo->get_player_achievement_tree('wow', 42);

		$this->assertSame(array(), $tree);
	}
}
