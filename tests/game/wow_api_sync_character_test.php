<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\character_sync_service;
use avathar\bbguildwow\game\equipment_parser;
use avathar\bbguildwow\api\battlenet;

/**
 * character_sync_service subclass overriding the sync_one_* methods and
 * get_game_from_db()/get_ext_path()/create_battlenet() so sync_character()'s
 * orchestration logic can be tested without a real Symfony container or
 * Battle.net API.
 */
class character_sync_service_with_stubbed_sync_one extends character_sync_service
{
	public $specs_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $profile_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $equipment_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $portrait_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $stub_game;
	public $create_battlenet_called = false;

	/** @var string|null Edition argument captured from the last create_battlenet() call */
	public $create_battlenet_edition_arg;

	/** @var int */
	public $profile_call_count = 0;
	/** @var int */
	public $equipment_call_count = 0;
	/** @var int */
	public $portrait_call_count = 0;

	public function sync_one_specs(array $player, battlenet $api, bool $mark_unavailable = true): array
	{
		return $this->specs_result;
	}

	public function sync_one_profile(array $player, battlenet $api, string $edition = 'retail'): array
	{
		$this->profile_call_count++;
		return $this->profile_result;
	}

	public function sync_one_equipment(array $player, battlenet $api, string $equipment_table, string $stat_table, bool $mark_unavailable = true): array
	{
		$this->equipment_call_count++;
		return $this->equipment_result;
	}

	public function sync_one_portrait(array $player, battlenet $api, string $portrait_dir, string $portrait_rel, string $upload_path, string $phpbb_root_path, bool $mark_unavailable = true): array
	{
		$this->portrait_call_count++;
		return $this->portrait_result;
	}

	protected function get_game_from_db($container)
	{
		return $this->stub_game;
	}

	protected function get_ext_path($container)
	{
		return '/ext/path/';
	}

	protected function create_battlenet(string $api, string $region, string $apikey, string $locale, string $privkey, string $ext_path = '', int $cache_ttl = 3600, string $edition = 'retail'): battlenet
	{
		$this->create_battlenet_called = true;
		$this->create_battlenet_edition_arg = $edition;
		return (new \ReflectionClass(battlenet::class))->newInstanceWithoutConstructor();
	}
}

class stub_game
{
	private $apikey;

	public function __construct(string $apikey)
	{
		$this->apikey = $apikey;
	}

	public function getApikey(): string { return $this->apikey; }
	public function get_apilocale(): string { return 'en_US'; }
	public function get_privkey(): string { return 'secret'; }
}

class wow_api_sync_character_test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		global $phpbb_container, $phpbb_root_path;

		$phpbb_root_path = '/tmp/';

		$container = $this->createMock(\Symfony\Component\DependencyInjection\ContainerInterface::class);
		$container->method('getParameter')->willReturnMap(array(
			array('avathar.bbguildwow.tables.bb_player_equipment', 'bb_player_equipment'),
			array('avathar.bbguildwow.tables.bb_player_item_stat', 'bb_player_item_stat'),
			array('avathar.bbguild.tables.bb_guild', 'bb_guild'),
		));
		$container->method('get')->with('config')->willReturn(array('upload_path' => 'files'));
		$phpbb_container = $container;
	}

	private function make_service(array $guild_row = null): character_sync_service_with_stubbed_sync_one
	{
		$cache = $this->createMock(\phpbb\cache\service::class);
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		if ($guild_row !== null)
		{
			$db->method('sql_fetchrow')->willReturn($guild_row);
		}
		$filesystem = new \phpbb\filesystem\filesystem();
		$parser = new equipment_parser($cache);

		return new character_sync_service_with_stubbed_sync_one($db, 'phpbb_players', $filesystem, $parser);
	}

	public function test_sync_character_true_when_all_three_succeed(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertTrue($svc->create_battlenet_called);
		$this->assertSame('retail', $svc->create_battlenet_edition_arg);
	}

	public function test_sync_character_resolves_and_passes_guild_edition(): void
	{
		$svc = $this->make_service(array('game_id' => 'wow_classic_era'));
		$svc->stub_game = new stub_game('client-id');

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame('classic_era', $svc->create_battlenet_edition_arg);
	}

	public function test_sync_character_stop_batch_short_circuits_remaining_syncs(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->specs_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(0, $svc->profile_call_count);
		$this->assertSame(0, $svc->equipment_call_count);
		$this->assertSame(0, $svc->portrait_call_count);
	}

	public function test_sync_character_profile_stop_batch_short_circuits_remaining_syncs(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->profile_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(0, $svc->equipment_call_count);
		$this->assertSame(0, $svc->portrait_call_count);
	}

	public function test_sync_character_true_even_when_profile_fails_without_stop_batch(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->profile_result = array('success' => false, 'error_code' => 404, 'stop_batch' => false);

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(1, $svc->equipment_call_count);
		$this->assertSame(1, $svc->portrait_call_count);
	}

	public function test_sync_character_false_when_specs_fails(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->specs_result = array('success' => false, 'error_code' => 404, 'stop_batch' => false);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_equipment_fails(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->equipment_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_portrait_fails(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game('client-id');
		$svc->portrait_result = array('success' => false, 'error_code' => 'no_avatar', 'stop_batch' => false);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_credentials_missing_and_never_calls_create_battlenet(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = new stub_game(''); // empty apikey

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu')));
		$this->assertFalse($svc->create_battlenet_called);
	}

	public function test_sync_character_false_when_game_row_missing(): void
	{
		$svc = $this->make_service();
		$svc->stub_game = null;

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu')));
		$this->assertFalse($svc->create_battlenet_called);
	}
}
