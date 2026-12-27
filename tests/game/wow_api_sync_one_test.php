<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\api\battlenet;
use avathar\bbguildwow\api\battlenet_character;
use avathar\bbguildwow\api\battlenet_static_data;
use avathar\bbguildwow\model\achievement;

/**
 * Test subclass that returns a scripted consume() response instead of
 * making HTTP requests, matching tests/api/battlenet_character_test.php's
 * established wrapper pattern.
 */
class scripted_battlenet_character extends battlenet_character
{
	/** @var array */
	public $scripted_response = array('response' => array(), 'response_headers' => array('http_code' => 200));

	public function __construct()
	{
		// Skip parent's constructor entirely — consume() is overridden below
		// so none of battlenet_resource's HTTP/OAuth setup is needed.
	}

	public function consume($method, array $params): array
	{
		return $this->scripted_response;
	}
}

/**
 * Test subclass that returns a scripted consume() response instead of
 * making HTTP requests, for resolve_item_icon_url()'s getItemMedia() call.
 */
class scripted_battlenet_static_data extends battlenet_static_data
{
	/** @var array */
	public $scripted_response = array('response' => array(), 'response_headers' => array('http_code' => 200));

	/** @var int Number of consume() calls made — lets tests assert the cache was actually consulted. */
	public $call_count = 0;

	public function __construct()
	{
		// Skip parent's constructor entirely — consume() is overridden below.
	}

	public function consume($method, array $params): array
	{
		$this->call_count++;
		return $this->scripted_response;
	}
}

class wow_api_sync_one_test extends TestCase
{
	/** @var \PHPUnit\Framework\MockObject\MockObject|\phpbb\db\driver\driver_interface */
	private $db;

	/** @var wow_api */
	private $api;

	/** @var scripted_battlenet_character */
	private $character;

	/** @var scripted_battlenet_static_data */
	private $static_data;

	/** @var battlenet */
	private $battlenet;

	/** @var battlenet The facade resolve_item_icon_url()'s stubbed create_battlenet() returns */
	private $static_data_facade;

	/** @var \PHPUnit\Framework\MockObject\MockObject|\phpbb\cache\service */
	private $cache;

	protected function setUp(): void
	{
		parent::setUp();

		// service::get()/put() are handled via __call() (forwarded to the
		// driver), not declared directly, so createMock() can't stub them —
		// addMethods() adds them to the mock's surface instead.
		$this->cache = $this->getMockBuilder(\phpbb\cache\service::class)
			->disableOriginalConstructor()
			->addMethods(array('get', 'put'))
			->getMock();
		// No default get()/put() stub: only the item-icon-resolution tests
		// below ever call the cache, and they configure it explicitly.
		$this->db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$this->db->method('sql_escape')->willReturnCallback(function ($s) { return addslashes($s); });
		$this->db->method('sql_build_array')->willReturnCallback(function ($type, $data) {
			return '(' . implode(',', array_keys($data)) . ') VALUES (\'' . implode('\',\'', $data) . '\')';
		});
		$filesystem = new \phpbb\filesystem\filesystem();

		// resolve_item_icon_url() builds its own dedicated 'playable-data'
		// facade internally on a cache miss (see wow_api.php) — get_game_from_db()/
		// get_ext_path()/create_battlenet() are stubbed here, matching
		// wow_api_sync_character_test.php's established seam, so tests can
		// control what that facade resolves to without a real container or
		// Battle.net API. Every other method on $this->api runs for real.
		$this->api = $this->getMockBuilder(wow_api::class)
			->setConstructorArgs(array($this->cache, $this->db, 'phpbb_guild_wow', 'phpbb_players', 'phpbb_ranks', $filesystem))
			->onlyMethods(array('get_game_from_db', 'get_ext_path', 'create_battlenet'))
			->getMock();

		$this->character = new scripted_battlenet_character();
		$this->static_data = new scripted_battlenet_static_data();
		$this->battlenet = $this->getMockBuilder(battlenet::class)
			->disableOriginalConstructor()
			->getMock();
		$this->battlenet->character = $this->character;

		// The facade resolve_item_icon_url() gets back from its stubbed
		// create_battlenet() call — separate from $this->battlenet, which is
		// the 'character'-typed facade passed into sync_one_equipment() etc.
		$this->static_data_facade = (new \ReflectionClass(battlenet::class))->newInstanceWithoutConstructor();
		$this->static_data_facade->static_data = $this->static_data;
	}

	private function invoke_protected(string $method, array $args)
	{
		$reflection = new \ReflectionMethod(wow_api::class, $method);
		$reflection->setAccessible(true);
		return $reflection->invokeArgs($this->api, $args);
	}

	// ── sync_one_specs() ────────────────────────────────────

	public function test_sync_one_specs_success(): void
	{
		$this->character->scripted_response = array(
			'response' => array('active_specialization' => array('name' => 'Fury')),
			'response_headers' => array('http_code' => 200),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_specs', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
		$this->assertStringContainsString("player_spec = 'Fury'", $captured_sql);
		$this->assertStringContainsString('WHERE player_id = 42', $captured_sql);
	}

	public function test_sync_one_specs_404_marks_unavailable(): void
	{
		// Default $mark_unavailable (no 3rd argument) must still write the
		// sentinel — this is the guild-batch path's existing behaviour and
		// must not regress now that sync_character() (#362) needs to opt out.
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_specs', array($player, $this->battlenet));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
		$this->assertStringContainsString("player_spec = 'N/A'", $captured_sql);
	}

	public function test_sync_one_specs_404_with_mark_unavailable_false_skips_sentinel_write(): void
	{
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);
		$this->db->expects($this->never())->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_specs', array($player, $this->battlenet, false));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
	}

	public function test_sync_one_specs_500_sets_stop_batch(): void
	{
		$this->character->scripted_response = array(
			'response' => null,
			'response_headers' => array('http_code' => 500),
		);
		$this->db->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_specs', array($player, $this->battlenet));

		$this->assertFalse($result['success']);
		$this->assertTrue($result['stop_batch']);
	}

	// ── sync_one_profile() ───────────────────────────────────

	public function test_sync_one_profile_female_sets_gender_id_1(): void
	{
		$this->character->scripted_response = array(
			'response' => array('gender' => array('type' => 'FEMALE', 'name' => 'Female')),
			'response_headers' => array('http_code' => 200),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Hegazi', 'player_realm' => 'silvermoon');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
		$this->assertStringContainsString('player_gender_id = 1', $captured_sql);
		$this->assertStringContainsString('WHERE player_id = 42', $captured_sql);
	}

	public function test_sync_one_profile_male_sets_gender_id_0(): void
	{
		$this->character->scripted_response = array(
			'response' => array('gender' => array('type' => 'MALE', 'name' => 'Male')),
			'response_headers' => array('http_code' => 200),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
		$this->assertStringContainsString('player_gender_id = 0', $captured_sql);
	}

	public function test_sync_one_profile_missing_gender_writes_level_only(): void
	{
		$this->character->scripted_response = array(
			'response' => array('level' => 82),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->once())->method('sql_query')
			->with($this->stringContains('player_level = 80'));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_empty_response_skips_write(): void
	{
		$this->character->scripted_response = array(
			'response' => array(),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->never())->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_forever_caps_level_at_60(): void
	{
		$this->character->scripted_response = array(
			'response' => array('gender' => array('type' => 'MALE'), 'level' => 60),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->once())->method('sql_query')
			->with($this->logicalAnd(
				$this->stringContains('player_level = 60'),
				$this->stringContains('player_gender_id = 0')
			));

		$player = array('player_id' => 42, 'player_name' => 'shadowheart-ellwyn', 'player_realm' => '');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet, 'forever'));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_forever_stores_ruleset_in_player_realm(): void
	{
		$this->character->scripted_response = array(
			'response' => array(
				'gender' => array('type' => 'FEMALE'),
				'level' => 42,
				'ruleset' => array(
					'name' => array(
						'en_US' => 'Roleplay PvP',
						'en_GB' => 'Roleplay PvP',
					),
					'id' => 15,
				),
			),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->once())->method('sql_query')
			->with($this->logicalAnd(
				$this->stringContains('player_realm'),
				$this->stringContains('Roleplay PvP'),
				$this->stringContains('player_level = 42')
			));

		$player = array('player_id' => 42, 'player_name' => 'shadowheart-ellwyn', 'player_realm' => '');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet, 'forever'));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_retail_ignores_ruleset(): void
	{
		$this->character->scripted_response = array(
			'response' => array(
				'gender' => array('type' => 'MALE'),
				'level' => 80,
				'ruleset' => array(
					'name' => array('en_GB' => 'Normal'),
					'id' => 2,
				),
			),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->once())->method('sql_query')
			->with($this->logicalAnd(
				$this->logicalNot($this->stringContains('player_realm')),
				$this->stringContains('player_level = 80')
			));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet, 'retail'));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_404_is_failure_without_stop_batch(): void
	{
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);
		$this->db->expects($this->never())->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
	}

	public function test_sync_one_profile_500_sets_stop_batch(): void
	{
		$this->character->scripted_response = array(
			'response' => null,
			'response_headers' => array('http_code' => 500),
		);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_profile', array($player, $this->battlenet));

		$this->assertFalse($result['success']);
		$this->assertTrue($result['stop_batch']);
	}

	// ── sync_one_achievements() ─────────────────────────────

	public function test_sync_one_achievements_success_delegates_to_achievement_model(): void
	{
		$response_data = array('achievements' => array(
			array('achievement' => array('id' => 6, 'name' => 'Level 10'), 'completed_timestamp' => 1000),
		));
		$this->character->scripted_response = array(
			'response' => $response_data,
			'response_headers' => array('http_code' => 200),
		);

		$achievement_model = $this->getMockBuilder(achievement::class)
			->disableOriginalConstructor()->getMock();
		$achievement_model->expects($this->once())->method('set_player_achievements')
			->with(42, $response_data)
			->willReturn(array('success' => true, 'count' => 1));

		$this->api->set_achievement_model($achievement_model);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_achievements', array($player, $this->battlenet));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_achievements_without_achievement_model_stops_batch(): void
	{
		// set_achievement_model() was never called (misconfiguration) --
		// must not fatal on a null method call, and must stop the whole
		// batch rather than repeat the same failure for every player.
		$this->character->scripted_response = array(
			'response' => array('achievements' => array()),
			'response_headers' => array('http_code' => 200),
		);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_achievements', array($player, $this->battlenet));

		$this->assertFalse($result['success']);
		$this->assertTrue($result['stop_batch']);
	}

	public function test_sync_one_achievements_404_is_failure_without_stop_batch(): void
	{
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_achievements', array($player, $this->battlenet));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
	}

	public function test_sync_one_achievements_500_sets_stop_batch(): void
	{
		$this->character->scripted_response = array(
			'response' => null,
			'response_headers' => array('http_code' => 500),
		);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_achievements', array($player, $this->battlenet));

		$this->assertFalse($result['success']);
		$this->assertTrue($result['stop_batch']);
	}

	// ── sync_one_equipment() ────────────────────────────────

	public function test_sync_one_equipment_success(): void
	{
		$this->character->scripted_response = array(
			'response' => array('equipped_items' => array()),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->expects($this->exactly(2))->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_equipment', array($player, $this->battlenet, 'bb_player_equipment', 'bb_player_item_stat'));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
	}

	public function test_sync_one_equipment_missing_equipped_items_is_failure(): void
	{
		$this->character->scripted_response = array(
			'response' => array('some_other_field' => true),
			'response_headers' => array('http_code' => 200),
		);
		$this->db->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_equipment', array($player, $this->battlenet, 'bb_player_equipment', 'bb_player_item_stat'));

		$this->assertFalse($result['success']);
	}

	// ── resolve_item_icon_url() ──────────────────────────────

	/** Minimal game object satisfying what get_game_from_db() normally returns. */
	private function stub_game(string $apikey = 'apikey')
	{
		return new class($apikey) {
			private $apikey;
			public function __construct(string $apikey) { $this->apikey = $apikey; }
			public function getApikey(): string { return $this->apikey; }
			public function get_apilocale(): string { return 'en_US'; }
			public function get_privkey(): string { return 'secret'; }
		};
	}

	public function test_resolve_item_icon_url_zero_item_id_returns_empty_without_api_call(): void
	{
		$this->cache->expects($this->never())->method('get');
		$this->api->expects($this->never())->method('create_battlenet');

		$result = $this->invoke_protected('resolve_item_icon_url', array(0, 'eu'));

		$this->assertSame('', $result);
		$this->assertSame(0, $this->static_data->call_count);
	}

	public function test_resolve_item_icon_url_cache_hit_skips_api_call(): void
	{
		$this->cache->method('get')->willReturn('https://render.worldofwarcraft.com/icons/56/cached.jpg');
		$this->api->expects($this->never())->method('create_battlenet');

		$result = $this->invoke_protected('resolve_item_icon_url', array(50468, 'eu'));

		$this->assertSame('https://render.worldofwarcraft.com/icons/56/cached.jpg', $result);
		$this->assertSame(0, $this->static_data->call_count);
	}

	public function test_resolve_item_icon_url_cache_miss_fetches_and_caches(): void
	{
		$this->cache->method('get')->willReturn(false);
		$this->api->method('get_game_from_db')->willReturn($this->stub_game());
		$this->api->method('get_ext_path')->willReturn('/ext/path/');
		$this->api->method('create_battlenet')->willReturn($this->static_data_facade);
		$this->static_data->scripted_response = array(
			'response' => array('assets' => array(
				array('key' => 'icon', 'value' => 'https://render.worldofwarcraft.com/icons/56/999.jpg'),
			)),
			'response_headers' => array('http_code' => 200),
		);
		$this->cache->expects($this->once())->method('put')->with(
			$this->stringContains('50468'),
			'https://render.worldofwarcraft.com/icons/56/999.jpg',
			$this->anything()
		);

		$result = $this->invoke_protected('resolve_item_icon_url', array(50468, 'eu'));

		$this->assertSame('https://render.worldofwarcraft.com/icons/56/999.jpg', $result);
		$this->assertSame(1, $this->static_data->call_count);
	}

	public function test_resolve_item_icon_url_missing_icon_asset_returns_empty_and_does_not_cache(): void
	{
		$this->cache->method('get')->willReturn(false);
		$this->api->method('get_game_from_db')->willReturn($this->stub_game());
		$this->api->method('get_ext_path')->willReturn('/ext/path/');
		$this->api->method('create_battlenet')->willReturn($this->static_data_facade);
		$this->static_data->scripted_response = array(
			'response' => array('assets' => array(
				array('key' => 'other', 'value' => 'https://example.com/nope.jpg'),
			)),
			'response_headers' => array('http_code' => 200),
		);
		$this->cache->expects($this->never())->method('put');

		$result = $this->invoke_protected('resolve_item_icon_url', array(50468, 'eu'));

		$this->assertSame('', $result);
	}

	public function test_resolve_item_icon_url_facade_without_static_data_returns_empty(): void
	{
		// A caller-overridden create_battlenet() (e.g. an integration test
		// double built only for the 'character' resource type — see
		// tests/integration/equipment_sync_test.php) can hand back a facade
		// that never populated ->static_data. Must degrade gracefully, not
		// fatal on a call to a null property.
		$this->cache->method('get')->willReturn(false);
		$this->api->method('get_game_from_db')->willReturn($this->stub_game());
		$this->api->method('get_ext_path')->willReturn('/ext/path/');
		$facade_without_static_data = (new \ReflectionClass(battlenet::class))->newInstanceWithoutConstructor();
		$this->api->method('create_battlenet')->willReturn($facade_without_static_data);

		$result = $this->invoke_protected('resolve_item_icon_url', array(50468, 'eu'));

		$this->assertSame('', $result);
		$this->assertSame(0, $this->static_data->call_count);
	}

	public function test_resolve_item_icon_url_no_api_key_returns_empty(): void
	{
		$this->cache->method('get')->willReturn(false);
		$this->api->method('get_game_from_db')->willReturn($this->stub_game(''));
		$this->api->expects($this->never())->method('create_battlenet');

		$result = $this->invoke_protected('resolve_item_icon_url', array(50468, 'eu'));

		$this->assertSame('', $result);
	}

	// ── sync_one_equipment() icon resolution wiring ──────────

	public function test_sync_one_equipment_stores_resolved_item_icon_url(): void
	{
		$this->character->scripted_response = array(
			'response' => array('equipped_items' => array(
				array(
					'slot'    => array('type' => 'HEAD'),
					'item'    => array('id' => 50468),
					'name'    => 'Sanctified Lightsworn Headpiece',
					'level'   => array('value' => 277),
					'quality' => array('type' => 'EPIC'),
				),
			)),
			'response_headers' => array('http_code' => 200),
		);
		$this->cache->method('get')->willReturn(false);
		$this->api->method('get_game_from_db')->willReturn($this->stub_game());
		$this->api->method('get_ext_path')->willReturn('/ext/path/');
		$this->api->method('create_battlenet')->willReturn($this->static_data_facade);
		$this->static_data->scripted_response = array(
			'response' => array('assets' => array(
				array('key' => 'icon', 'value' => 'https://render.worldofwarcraft.com/icons/56/999.jpg'),
			)),
			'response_headers' => array('http_code' => 200),
		);

		$captured_sql = array();
		$this->db->method('sql_query')->willReturnCallback(function ($sql) use (&$captured_sql) {
			$captured_sql[] = $sql;
			return true;
		});

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu');
		$result = $this->invoke_protected('sync_one_equipment', array($player, $this->battlenet, 'bb_player_equipment', 'bb_player_item_stat'));

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('https://render.worldofwarcraft.com/icons/56/999.jpg', implode("\n", $captured_sql));
	}

	// ── sync_one_portrait() ─────────────────────────────────

	public function test_sync_one_portrait_success_falls_back_to_remote_url_when_download_fails(): void
	{
		// download_portrait() uses file_get_contents() on the asset URL; a
		// bogus test URL fails gracefully (returns '') and the existing
		// code already falls back to storing the raw remote URL, so this
		// test needs no real network access.
		$this->character->scripted_response = array(
			'response' => array('assets' => array(array('key' => 'avatar', 'value' => 'http://example.invalid/a.jpg'))),
			'response_headers' => array('http_code' => 200),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_portrait', array($player, $this->battlenet, '/tmp/portraits/', 'files/bbguildwow/portraits/', 'files', '/tmp/'));

		$this->assertSame(array('success' => true, 'error_code' => null, 'stop_batch' => false), $result);
		$this->assertStringContainsString("player_portrait_url = 'http://example.invalid/a.jpg'", $captured_sql);
	}

	public function test_sync_one_portrait_no_avatar_asset_is_failure(): void
	{
		$this->character->scripted_response = array(
			'response' => array('assets' => array()),
			'response_headers' => array('http_code' => 200),
		);

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_portrait', array($player, $this->battlenet, '/tmp/portraits/', 'files/bbguildwow/portraits/', 'files', '/tmp/'));

		$this->assertSame(array('success' => false, 'error_code' => 'no_avatar', 'stop_batch' => false), $result);
	}

	public function test_sync_one_portrait_404_marks_unavailable(): void
	{
		// Default $mark_unavailable (no 7th argument) must write the
		// sentinel — matches sync_one_specs()'s default-preserved behaviour
		// for the existing guild-batch path (#362).
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);
		$captured_sql = '';
		$this->db->expects($this->once())->method('sql_query')
			->with($this->callback(function ($sql) use (&$captured_sql) { $captured_sql = $sql; return true; }));

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_portrait', array($player, $this->battlenet, '/tmp/portraits/', 'files/bbguildwow/portraits/', 'files', '/tmp/'));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
		$this->assertStringContainsString("player_portrait_url = 'N/A'", $captured_sql);
	}

	public function test_sync_one_portrait_404_with_mark_unavailable_false_skips_sentinel_write(): void
	{
		$this->character->scripted_response = array(
			'response' => array('code' => 404),
			'response_headers' => array('http_code' => 404),
		);
		$this->db->expects($this->never())->method('sql_query');

		$player = array('player_id' => 42, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn');
		$result = $this->invoke_protected('sync_one_portrait', array($player, $this->battlenet, '/tmp/portraits/', 'files/bbguildwow/portraits/', 'files', '/tmp/', false));

		$this->assertSame(array('success' => false, 'error_code' => 404, 'stop_batch' => false), $result);
	}
}
