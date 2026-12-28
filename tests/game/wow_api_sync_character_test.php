<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\api_credentials;
use avathar\bbguildwow\game\character_sync_service;
use avathar\bbguildwow\game\equipment_parser;
use avathar\bbguildwow\api\battlenet;

class character_sync_service_with_stubbed_sync_one extends character_sync_service
{
	public $specs_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $profile_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $equipment_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);
	public $portrait_result = array('success' => true, 'error_code' => null, 'stop_batch' => false);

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

	private function make_service(array $guild_row = null, bool $configured = true): character_sync_service_with_stubbed_sync_one
	{
		$cache = $this->createMock(\phpbb\cache\service::class);
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		if ($guild_row !== null)
		{
			$db->method('sql_fetchrow')->willReturn($guild_row);
		}
		$filesystem = new \phpbb\filesystem\filesystem();
		$parser = new equipment_parser($cache);

		$svc = new character_sync_service_with_stubbed_sync_one($db, 'phpbb_players', $filesystem, $parser);

		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn($configured);
		$credentials->method('create_battlenet')->willReturn(
			(new \ReflectionClass(battlenet::class))->newInstanceWithoutConstructor()
		);
		$svc->set_credentials($credentials);

		return $svc;
	}

	public function test_sync_character_true_when_all_three_succeed(): void
	{
		$svc = $this->make_service();

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
	}

	public function test_sync_character_resolves_and_passes_guild_edition(): void
	{
		$svc = $this->make_service(array('game_id' => 'wow_classic_era'));

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
	}

	public function test_sync_character_stop_batch_short_circuits_remaining_syncs(): void
	{
		$svc = $this->make_service();
		$svc->specs_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(0, $svc->profile_call_count);
		$this->assertSame(0, $svc->equipment_call_count);
		$this->assertSame(0, $svc->portrait_call_count);
	}

	public function test_sync_character_profile_stop_batch_short_circuits_remaining_syncs(): void
	{
		$svc = $this->make_service();
		$svc->profile_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(0, $svc->equipment_call_count);
		$this->assertSame(0, $svc->portrait_call_count);
	}

	public function test_sync_character_true_even_when_profile_fails_without_stop_batch(): void
	{
		$svc = $this->make_service();
		$svc->profile_result = array('success' => false, 'error_code' => 404, 'stop_batch' => false);

		$this->assertTrue($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 7)));
		$this->assertSame(1, $svc->equipment_call_count);
		$this->assertSame(1, $svc->portrait_call_count);
	}

	public function test_sync_character_false_when_specs_fails(): void
	{
		$svc = $this->make_service();
		$svc->specs_result = array('success' => false, 'error_code' => 404, 'stop_batch' => false);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_equipment_fails(): void
	{
		$svc = $this->make_service();
		$svc->equipment_result = array('success' => false, 'error_code' => 500, 'stop_batch' => true);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_portrait_fails(): void
	{
		$svc = $this->make_service();
		$svc->portrait_result = array('success' => false, 'error_code' => 'no_avatar', 'stop_batch' => false);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu', 'player_guild_id' => 1)));
	}

	public function test_sync_character_false_when_credentials_not_configured(): void
	{
		$svc = $this->make_service(null, false);

		$this->assertFalse($svc->sync_character(array('player_id' => 1, 'player_name' => 'Sajaki', 'player_realm' => 'argent-dawn', 'player_region' => 'eu')));
	}
}
