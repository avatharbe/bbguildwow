<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\api_credentials;
use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\api\battlenet;

class stub_guild_activity_resource
{
	public $activity_response;
	public $last_realm_slug;
	public $last_name_slug;

	public function getActivity(string $realm_slug, string $name_slug): array
	{
		$this->last_realm_slug = $realm_slug;
		$this->last_name_slug = $name_slug;

		return $this->activity_response;
	}
}

class wow_api_fetch_guild_activity_test extends TestCase
{
	private function make_api(bool $configured = true, ?object $guild_resource = null): wow_api
	{
		$cache = $this->createMock(\phpbb\cache\service::class);
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);

		$api = new wow_api($cache, $db, 'phpbb_guild_wow');

		$credentials = $this->createMock(api_credentials::class);
		$credentials->method('is_configured')->willReturn($configured);
		$credentials->method('get_locale')->willReturn('en_US');

		if ($guild_resource)
		{
			$battlenet_instance = (new \ReflectionClass(battlenet::class))->newInstanceWithoutConstructor();
			$battlenet_instance->guild = $guild_resource;
			$credentials->method('create_battlenet')->willReturn($battlenet_instance);
		}

		$api->set_credentials($credentials);

		return $api;
	}

	public function test_returns_false_when_credentials_missing(): void
	{
		$api = $this->make_api(false);

		$result = $api->fetch_guild_activity('Test Guild', 'Area 52', 'us');

		$this->assertFalse($result);
	}

	public function test_returns_activity_response_on_success(): void
	{
		$guild_resource = new stub_guild_activity_resource();
		$guild_resource->activity_response = array(
			'response' => array(
				'activities' => array(
					array('activity' => array('type' => 'CHARACTER_ACHIEVEMENT'), 'timestamp' => 1700000000000),
				),
			),
		);

		$api = $this->make_api(true, $guild_resource);

		$result = $api->fetch_guild_activity('Test Guild', 'Area 52', 'us');

		$this->assertIsArray($result);
		$this->assertCount(1, $result['activities']);
		$this->assertSame('area-52', $guild_resource->last_realm_slug);
		$this->assertSame('test-guild', $guild_resource->last_name_slug);
	}

	public function test_returns_false_when_response_missing(): void
	{
		$guild_resource = new stub_guild_activity_resource();
		$guild_resource->activity_response = array('code' => 404, 'detail' => 'Not found');

		$api = $this->make_api(true, $guild_resource);

		$result = $api->fetch_guild_activity('Test Guild', 'Area 52', 'us');

		$this->assertFalse($result);
	}
}
