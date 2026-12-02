<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\tests\controller;

use avathar\bbguildwow\controller\character_card_controller;
use PHPUnit\Framework\TestCase;

class character_card_controller_test extends TestCase
{
	private function player(array $over = []): array
	{
		return $over + [
			'player_id' => 7, 'game_id' => 'wow', 'player_name' => 'Th<b>rall', 'player_title' => '',
			'player_level' => 80, 'player_realm' => 'Draenor', 'player_region' => 'eu',
			'player_armory_url' => 'https://worldofwarcraft.blizzard.com/x?a=1&b=2', 'player_class_id' => 7,
			'player_guild_id' => 3, 'guild_name' => 'Horde', 'rank_name' => 'Officer', 'faction_name' => 'Horde',
			'spec_name' => 'Elemental', 'class_name' => 'Shaman', 'race_name' => 'Orc',
		];
	}

	/**
	 * @param array|false $player row of the player query
	 * @param array       $gear   rows of the gear query
	 * @param object|null $linker bbTips wow() linker, null = bbTips absent
	 */
	private function make($player, bool $allowed = true, array $gear = [], $linker = null): character_card_controller
	{
		$queue = [];
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->method('sql_escape')->willReturnArgument(0);
		$db->method('sql_in_set')->willReturn('1=1');
		$db->method('sql_query')->willReturnCallback(function ($sql) use (&$queue, $player, $gear) {
			$queue = (strpos($sql, 'item_name') !== false) ? $gear : [$player];

			return $sql;
		});
		$db->method('sql_fetchrow')->willReturnCallback(function () use (&$queue) {
			return array_shift($queue) ?? false;
		});

		$auth = $this->createMock(\phpbb\auth\auth::class);
		$auth->method('acl_get')->willReturn($allowed);
		$config = new \phpbb\config\config(['bbguild_lang' => 'en']);
		$language = $this->createMock(\phpbb\language\language::class);
		$language->method('lang')->willReturnArgument(0);
		$helper = $this->createMock(\phpbb\controller\helper::class);
		$helper->method('route')->willReturn('/guild/3/player/7?x=1&y=2');

		$container = $this->createMock(\Psr\Container\ContainerInterface::class);
		$container->method('has')->willReturn($linker !== null);
		if ($linker !== null)
		{
			$bbtips = new class($linker) {
				private $l;
				public function __construct($l) { $this->l = $l; }
				public function wow() { return $this->l; }
			};
			$container->method('get')->willReturn($bbtips);
		}

		$metrics = $this->createMock(\avathar\bbguildwow\game\character_metrics::class);
		$metrics->method('gear')->willReturn(['ilvl' => 612, 'render' => '']);
		$metrics->method('points')->willReturn(4321);

		return new character_card_controller(
			$auth, $config, $db, $language, $helper, $container, $metrics,
			'p', 'g', 'rk', 'c', 'r', 'f', 'l', 's', 'e'
		);
	}

	public function test_forbidden_without_permission(): void
	{
		$this->assertSame(403, $this->make($this->player(), false)->card(7)->getStatusCode());
	}

	public function test_not_found_for_unknown_player(): void
	{
		$this->assertSame(404, $this->make(false)->card(999)->getStatusCode());
	}

	public function test_not_found_for_non_wow_player(): void
	{
		$this->assertSame(404, $this->make($this->player(['game_id' => 'aion']))->card(7)->getStatusCode());
	}

	public function test_card_contains_name_level_and_links(): void
	{
		$r = $this->make($this->player())->card(7);
		$html = $r->getContent();

		$this->assertSame(200, $r->getStatusCode());
		$this->assertStringContainsString('Th&lt;b&gt;rall', $html);
		$this->assertStringNotContainsString('Th<b>rall', $html);
		$this->assertStringContainsString('80 Orc Shaman', $html);
		$this->assertStringContainsString('Elemental', $html);
		$this->assertStringContainsString('&lt;Horde&gt; Officer', $html);
		$this->assertStringContainsString('Draenor (EU)', $html);
		$this->assertStringContainsString('<b>612</b>', $html);
		$this->assertStringContainsString('<b>4321</b>', $html);
		$this->assertStringContainsString('href="/guild/3/player/7?x=1&amp;y=2"', $html);
		$this->assertStringContainsString('href="https://worldofwarcraft.blizzard.com/x?a=1&amp;b=2"', $html);
		$this->assertStringNotContainsString('<html', $html);
	}

	public function test_non_http_armory_url_is_not_linked(): void
	{
		$html = $this->make($this->player(['player_armory_url' => 'javascript:alert(1)']))->card(7)->getContent();
		$this->assertStringNotContainsString('javascript:', $html);
	}

	private function gear(): array
	{
		return [
			['slot_type' => 'HEAD', 'item_id' => 11, 'item_name' => 'Helm <x>'],
			['slot_type' => 'SHIRT', 'item_id' => 12, 'item_name' => 'Shirt'],
			['slot_type' => 'CHEST', 'item_id' => 13, 'item_name' => ''],
			['slot_type' => 'LEGS', 'item_id' => 14, 'item_name' => 'Legs'],
		];
	}

	public function test_gear_plain_without_bbtips(): void
	{
		$html = $this->make($this->player(), true, $this->gear())->card(7)->getContent();

		$this->assertStringContainsString('<li>Helm &lt;x&gt;</li>', $html);
		$this->assertStringContainsString('<li>Legs</li>', $html);
		$this->assertStringNotContainsString('Shirt', $html);
		$this->assertStringNotContainsString('wowhead', $html);
	}

	public function test_gear_linked_with_bbtips(): void
	{
		$linker = $this->getMockBuilder(\stdClass::class)->addMethods(['build_link'])->getMock();
		$linker->expects($this->exactly(2))->method('build_link')
			->willReturnCallback(function ($type, $id, $opts) {
				return '<a class="bbtips" href="#' . $id . '">' . $opts['text'] . '</a>';
			});

		$html = $this->make($this->player(), true, $this->gear(), $linker)->card(7)->getContent();

		$this->assertStringContainsString('<a class="bbtips" href="#11">Helm <x></a>', $html);
		$this->assertStringContainsString('href="#14"', $html);
	}
}
