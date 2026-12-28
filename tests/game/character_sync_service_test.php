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

class character_sync_service_test extends TestCase
{
	/** @var character_sync_service */
	protected $service;

	protected function setUp(): void
	{
		parent::setUp();

		$cache = $this->createMock(\phpbb\cache\service::class);
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$filesystem = new \phpbb\filesystem\filesystem();
		$parser = new equipment_parser($cache);

		$this->service = new character_sync_service($db, 'phpbb_players', $filesystem, $parser);
	}

	// ── error_label() (private — via reflection) ───────────

	public function error_label_data(): array
	{
		return array(
			'404'        => array(404, '404 Not Found'),
			'403'        => array(403, '403 Forbidden'),
			'500'        => array(500, '500 Server Error'),
			'503'        => array(503, '503 Service Unavailable'),
			'no_avatar'  => array('no_avatar', 'No avatar data'),
			'no_spec'    => array('no_spec', 'No spec data'),
			'unknown'    => array('unknown', 'Unknown error'),
			'unmapped'   => array(429, 'HTTP 429'),
		);
	}

	/**
	 * @dataProvider error_label_data
	 */
	public function test_error_label($code, string $expected): void
	{
		$method = new \ReflectionMethod(character_sync_service::class, 'error_label');
		$method->setAccessible(true);

		$this->assertSame($expected, $method->invoke($this->service, $code));
	}
}
