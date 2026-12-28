<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\integration;

use avathar\bbguild\model\games\game;
use avathar\bbguild\model\player\guilds;
use avathar\bbguildwow\api\battlenet;
use avathar\bbguildwow\api\battlenet_achievement;
use avathar\bbguildwow\api\battlenet_achievement_category;
use avathar\bbguildwow\api\battlenet_achievement_media;
use avathar\bbguildwow\api\battlenet_guild;
use avathar\bbguildwow\game\achievement_sync;
use avathar\bbguildwow\game\api_credentials;

class mock_battlenet_guild_for_achievements extends battlenet_guild
{
	public function __construct(\phpbb\cache\service $cache, string $base_url, string $region = 'us', int $cache_ttl = 3600)
	{
		parent::__construct($cache, $region, $cache_ttl);
		$this->api_url = array($region => $base_url);
		$this->token_url = array($region => $base_url . 'token');
		$this->apikey = 'test_client_id';
		$this->privkey = 'test_client_secret';
		$this->locale = 'en_US';
	}
}

class mock_battlenet_achievement_for_achievements extends battlenet_achievement
{
	public function __construct(\phpbb\cache\service $cache, string $base_url, string $region = 'us', int $cache_ttl = 3600)
	{
		parent::__construct($cache, $region, $cache_ttl);
		$this->api_url = array($region => $base_url);
		$this->token_url = array($region => $base_url . 'token');
		$this->apikey = 'test_client_id';
		$this->privkey = 'test_client_secret';
		$this->locale = 'en_US';
	}
}

class mock_battlenet_achievement_category_for_achievements extends battlenet_achievement_category
{
	public function __construct(\phpbb\cache\service $cache, string $base_url, string $region = 'us', int $cache_ttl = 3600)
	{
		parent::__construct($cache, $region, $cache_ttl);
		$this->api_url = array($region => $base_url);
		$this->token_url = array($region => $base_url . 'token');
		$this->apikey = 'test_client_id';
		$this->privkey = 'test_client_secret';
		$this->locale = 'en_US';
	}
}

class mock_battlenet_achievement_media_for_achievements extends battlenet_achievement_media
{
	public function __construct(\phpbb\cache\service $cache, string $base_url, string $region = 'us', int $cache_ttl = 3600)
	{
		parent::__construct($cache, $region, $cache_ttl);
		$this->api_url = array($region => $base_url);
		$this->token_url = array($region => $base_url . 'token');
		$this->apikey = 'test_client_id';
		$this->privkey = 'test_client_secret';
		$this->locale = 'en_US';
	}
}

class mock_battlenet_facade_for_achievements extends battlenet
{
	public function __construct($guild = null, $achievement_resource = null, $achievement_category = null, $achievement_media = null)
	{
		$this->guild = $guild;
		$this->achievement = $achievement_resource;
		$this->achievement_category = $achievement_category;
		$this->achievement_media = $achievement_media;
	}
}

/**
 * Mock credentials that return pre-built API facades.
 */
class mock_credentials_for_achievements extends api_credentials
{
	public $mock_guild;
	public $mock_achievement;
	public $mock_achievement_category;
	public $mock_achievement_media;

	public function __construct()
	{
		// No parent constructor call — we override everything
	}

	public function is_configured(): bool
	{
		return true;
	}

	public function get_default_region(): string
	{
		return 'us';
	}

	public function create_battlenet(string $api, string $region, int $cache_ttl = 3600, string $edition = 'retail'): battlenet
	{
		return new mock_battlenet_facade_for_achievements(
			$this->mock_guild,
			$this->mock_achievement,
			$this->mock_achievement_category,
			$this->mock_achievement_media
		);
	}
}

/**
 * @group integration
 */
class achievement_sync_test extends mock_battlenet_test_case
{
	private function get_table_prefix(): string
	{
		return self::$config['table_prefix'];
	}

	static protected function setup_extensions()
	{
		return array('avathar/bbguild', 'avathar/bbguildwow');
	}

	/** @var int */
	private $guild_row_id;

	protected function setUp(): void
	{
		parent::setUp();

		$db = $this->get_db();

		$db->sql_query('UPDATE ' . $this->get_table_prefix() . 'bb_games SET ' . $db->sql_build_array('UPDATE', array(
			'region'         => 'us',
			'armory_enabled' => 1,
			'apikey'         => 'test_client_id',
			'apilocale'      => 'en_US',
			'privkey'        => 'test_client_secret',
		)) . " WHERE game_id = 'wow'");

		$max_id_result = $db->sql_query('SELECT MAX(id) AS id FROM ' . $this->get_table_prefix() . 'bb_guild');
		$max_id_row = $db->sql_fetchrow($max_id_result);
		$db->sql_freeresult($max_id_result);
		$this->guild_row_id = (int) $max_id_row['id'] + 1;

		$db->sql_query('INSERT INTO ' . $this->get_table_prefix() . 'bb_guild ' . $db->sql_build_array('INSERT', array(
			'id'             => $this->guild_row_id,
			'name'           => 'My Guild',
			'realm'          => 'Area 52',
			'region'         => 'us',
			'game_id'        => 'wow',
			'game_edition'   => 'retail',
			'armory_enabled' => 1,
		)));

		$GLOBALS['user'] = $this->make_stub_user();
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['user']);
		parent::tearDown();
	}

	private function make_stub_user(): \phpbb\user
	{
		$lang = array(
			'REGIONEU' => 'Europe',
			'REGIONKR' => 'Korea',
			'REGIONSEA' => 'SEA',
			'REGIONTW' => 'Taiwan',
			'REGIONUS' => 'United States',
			'CLOSED' => 'Closed',
			'OPEN'   => 'Open',
		);

		$user = $this->getMockBuilder(\phpbb\user::class)
			->disableOriginalConstructor()
			->getMock();
		$user->method('__get')->willReturnCallback(function ($name) use ($lang) {
			return $name === 'lang' ? $lang : null;
		});

		return $user;
	}

	private function load_game(): game
	{
		$g = new game(
			$this->get_db(),
			$this->get_cache_driver(),
			new \phpbb\config\config(array()),
			$GLOBALS['user'],
			$this->get_extension_manager(),
			$this->get_table_prefix() . 'bb_classes',
			$this->get_table_prefix() . 'bb_races',
			$this->get_table_prefix() . 'bb_language',
			$this->get_table_prefix() . 'bb_factions',
			$this->get_table_prefix() . 'bb_games'
		);
		$g->game_id = 'wow';
		$g->get_game();

		return $g;
	}

	private function load_guild(): guilds
	{
		$log = new \avathar\bbguild\model\admin\log(
			$this->get_table_prefix() . 'bb_logs',
			$this->get_db(),
			$GLOBALS['user']
		);

		return new guilds(
			$this->get_db(),
			$GLOBALS['user'],
			new \phpbb\config\config(array()),
			$this->get_cache_driver(),
			$log,
			$this->get_table_prefix() . 'bb_players',
			$this->get_table_prefix() . 'bb_ranks',
			$this->get_table_prefix() . 'bb_classes',
			$this->get_table_prefix() . 'bb_races',
			$this->get_table_prefix() . 'bb_language',
			$this->get_table_prefix() . 'bb_guild',
			$this->get_table_prefix() . 'bb_factions',
			$this->guild_row_id
		);
	}

	private function load_sync(): achievement_sync
	{
		$sync = new achievement_sync(
			$this->get_db(),
			$this->make_stateful_cache(),
			$this->get_table_prefix() . 'bb_achievement_track',
			$this->get_table_prefix() . 'bb_achievement',
			$this->get_table_prefix() . 'bb_achievement_rewards',
			$this->get_table_prefix() . 'bb_criteria_track',
			$this->get_table_prefix() . 'bb_achievement_criteria',
			$this->get_table_prefix() . 'bb_relations_table',
			$this->get_table_prefix() . 'bb_guild_wow',
			$this->get_table_prefix() . 'bb_achievement_category'
		);
		return $sync;
	}

	private function make_mock_credentials(): mock_credentials_for_achievements
	{
		return new mock_credentials_for_achievements();
	}

	public function test_sync_categories_inserts_root_and_child_hierarchy(): void
	{
		$cache = $this->make_stateful_cache();
		$this->configure_mock_routes(array(
			'/token' => array(array('status' => 200, 'body' => array('access_token' => 'tok', 'expires_in' => 3600))),
			'/data/wow/achievement-category/index' => array(
				array('status' => 200, 'body' => array('root_categories' => array(
					array('id' => 1, 'name' => 'General'),
				))),
			),
			'/data/wow/achievement-category/1' => array(
				array('status' => 200, 'body' => array(
					'achievements'   => array(),
					'subcategories'  => array(array('id' => 2, 'name' => 'Leveling')),
				)),
			),
		));

		$credentials = $this->make_mock_credentials();
		$credentials->mock_achievement_category = new mock_battlenet_achievement_category_for_achievements($cache, self::base_url(), 'us');

		$sync = $this->load_sync();
		$sync->set_credentials($credentials);
		$sync->setEdition('retail');

		$result = $sync->syncCategories($this->load_game());

		$this->assertTrue($result['success']);

		$db = $this->get_db();
		$table = $this->get_table_prefix() . 'bb_achievement_category';
		$sql_result = $db->sql_query("SELECT id, parent_id, name FROM $table WHERE game_id = 'wow' ORDER BY id");
		$rows = array();
		while ($row = $db->sql_fetchrow($sql_result))
		{
			$rows[] = array('id' => (int) $row['id'], 'parent_id' => (int) $row['parent_id'], 'name' => $row['name']);
		}
		$db->sql_freeresult($sql_result);

		$this->assertSame(array(
			array('id' => 1, 'parent_id' => 0, 'name' => 'General'),
			array('id' => 2, 'parent_id' => 1, 'name' => 'Leveling'),
		), $rows);
	}

	public function test_set_achievements_then_sync_categories_backfills_category_id(): void
	{
		$cache = $this->make_stateful_cache();
		$achievement_table = $this->get_table_prefix() . 'bb_achievement';
		$track_table = $this->get_table_prefix() . 'bb_achievement_track';

		$this->configure_mock_routes(array(
			'/token' => array(array('status' => 200, 'body' => array('access_token' => 'tok', 'expires_in' => 3600))),
			'/data/wow/guild/area-52/my-guild' => array(array('status' => 200, 'body' => array('name' => 'My Guild'))),
			'/data/wow/guild/area-52/my-guild/achievements' => array(
				array('status' => 200, 'body' => array(
					'total_points' => 500,
					'achievements' => array(
						array('achievement' => array('id' => 42, 'name' => 'Level 10'), 'completed_timestamp' => 1700000000),
					),
				)),
			),
			'/data/wow/achievement/42' => array(
				array('status' => 200, 'body' => array('id' => 42, 'name' => 'Level 10', 'points' => 10, 'description' => 'Reach level 10.')),
			),
		));

		$credentials = $this->make_mock_credentials();
		$credentials->mock_guild = new mock_battlenet_guild_for_achievements($cache, self::base_url(), 'us');
		$credentials->mock_achievement = new mock_battlenet_achievement_for_achievements($cache, self::base_url(), 'us');

		$sync = $this->load_sync();
		$sync->set_credentials($credentials);
		$sync->setEdition('retail');

		$guild = $this->load_guild();

		$result = $sync->setAchievements($guild, $this->load_game());
		$this->assertTrue($result['success']);

		$db = $this->get_db();
		$sql_result = $db->sql_query("SELECT title, points, category_id FROM $achievement_table WHERE id = 42");
		$row = $db->sql_fetchrow($sql_result);
		$db->sql_freeresult($sql_result);
		$this->assertSame('Level 10', $row['title']);
		$this->assertSame(10, (int) $row['points']);
		$this->assertSame(0, (int) $row['category_id']);

		$this->configure_mock_routes(array(
			'/token' => array(array('status' => 200, 'body' => array('access_token' => 'tok', 'expires_in' => 3600))),
			'/data/wow/achievement-category/index' => array(
				array('status' => 200, 'body' => array('root_categories' => array(array('id' => 5, 'name' => 'Leveling')))),
			),
			'/data/wow/achievement-category/5' => array(
				array('status' => 200, 'body' => array('achievements' => array(array('id' => 42, 'name' => 'Level 10')))),
			),
		));
		$credentials2 = $this->make_mock_credentials();
		$credentials2->mock_achievement_category = new mock_battlenet_achievement_category_for_achievements($cache, self::base_url(), 'us');

		$sync2 = $this->load_sync();
		$sync2->set_credentials($credentials2);
		$sync2->setEdition('retail');
		$cat_result = $sync2->syncCategories($this->load_game());
		$this->assertTrue($cat_result['success']);

		$sql_result = $db->sql_query("SELECT category_id FROM $achievement_table WHERE id = 42");
		$this->assertSame(5, (int) $db->sql_fetchfield('category_id'));
		$db->sql_freeresult($sql_result);

		$this->configure_mock_routes(array(
			'/token' => array(array('status' => 200, 'body' => array('access_token' => 'tok', 'expires_in' => 3600))),
			'/data/wow/guild/area-52/my-guild' => array(array('status' => 200, 'body' => array('name' => 'My Guild'))),
			'/data/wow/guild/area-52/my-guild/achievements' => array(
				array('status' => 200, 'body' => array(
					'total_points' => 500,
					'achievements' => array(
						array('achievement' => array('id' => 42, 'name' => 'Level 10'), 'completed_timestamp' => 1700000000),
					),
				)),
			),
		));

		$credentials3 = $this->make_mock_credentials();
		$credentials3->mock_guild = new mock_battlenet_guild_for_achievements($cache, self::base_url(), 'us');
		$credentials3->mock_achievement = new mock_battlenet_achievement_for_achievements($cache, self::base_url(), 'us');

		$sync3 = $this->load_sync();
		$sync3->set_credentials($credentials3);
		$sync3->setEdition('retail');
		$rerun_result = $sync3->setAchievements($guild, $this->load_game());
		$this->assertTrue($rerun_result['success']);

		$sql_result = $db->sql_query("SELECT COUNT(*) AS cnt FROM $track_table WHERE achievement_id = 42 AND guild_id = " . $this->guild_row_id);
		$this->assertSame(1, (int) $db->sql_fetchfield('cnt'), 're-running must not duplicate the tracking row');
		$db->sql_freeresult($sql_result);
	}

	public function test_set_achievements_backfills_icon_from_the_media_api(): void
	{
		$cache = $this->make_stateful_cache();
		$achievement_table = $this->get_table_prefix() . 'bb_achievement';

		$this->configure_mock_routes(array(
			'/token' => array(array('status' => 200, 'body' => array('access_token' => 'tok', 'expires_in' => 3600))),
			'/data/wow/guild/area-52/my-guild' => array(array('status' => 200, 'body' => array('name' => 'My Guild'))),
			'/data/wow/guild/area-52/my-guild/achievements' => array(
				array('status' => 200, 'body' => array(
					'total_points' => 500,
					'achievements' => array(
						array('achievement' => array('id' => 42, 'name' => 'Level 10'), 'completed_timestamp' => 1700000000),
					),
				)),
			),
			'/data/wow/achievement/42' => array(
				array('status' => 200, 'body' => array(
					'id' => 42, 'name' => 'Level 10', 'points' => 10, 'description' => 'Reach level 10.',
					'media' => array('key' => array('href' => self::base_url() . 'data/wow/media/achievement/42'), 'id' => 42),
				)),
			),
			'/data/wow/media/achievement/42' => array(
				array('status' => 200, 'body' => array(
					'id' => 42,
					'assets' => array(array('key' => 'icon', 'value' => 'https://render.worldofwarcraft.com/eu/icons/56/236562.jpg', 'file_data_id' => 236562)),
				)),
			),
		));

		$credentials = $this->make_mock_credentials();
		$credentials->mock_guild = new mock_battlenet_guild_for_achievements($cache, self::base_url(), 'us');
		$credentials->mock_achievement = new mock_battlenet_achievement_for_achievements($cache, self::base_url(), 'us');
		$credentials->mock_achievement_media = new mock_battlenet_achievement_media_for_achievements($cache, self::base_url(), 'us');

		$sync = $this->load_sync();
		$sync->set_credentials($credentials);
		$sync->setEdition('retail');

		$result = $sync->setAchievements($this->load_guild(), $this->load_game());
		$this->assertTrue($result['success']);

		$db = $this->get_db();
		$sql_result = $db->sql_query("SELECT icon FROM $achievement_table WHERE id = 42");
		$icon = $db->sql_fetchfield('icon');
		$db->sql_freeresult($sql_result);
		$this->assertSame('236562', $icon);
	}
}
