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
	/** @var array assigned template vars */
	private $vars = [];
	/** @var array assigned gear blocks */
	private $blocks = [];
	/** @var \PHPUnit\Framework\MockObject\MockObject */
	private $metrics;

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
		$this->metrics = $metrics;

		$this->vars = [];
		$this->blocks = [];
		$template = $this->createMock(\phpbb\template\template::class);
		$template->method('assign_vars')->willReturnCallback(function ($v) use ($template) {
			$this->vars = $v + $this->vars;

			return $template;
		});
		$template->method('assign_block_vars')->willReturnCallback(function ($name, $v) use ($template) {
			$this->blocks[] = $v;

			return $template;
		});
		$template->method('assign_display')->willReturn('<div class="bbguild-card">rendered</div>');

		return new character_card_controller(
			$auth, $config, $db, $language, $helper, $container, $metrics, $template,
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

	public function test_edition_game_id_returns_200(): void
	{
		$r = $this->make($this->player(['game_id' => 'wow_forever']))->card(7);
		$this->assertSame(200, $r->getStatusCode());
	}

	public function test_card_contains_name_level_and_links(): void
	{
		$c = $this->make($this->player());
		$this->metrics->expects($this->once())->method('load')->with([7]);
		$r = $c->card(7);

		$this->assertSame(200, $r->getStatusCode());
		$this->assertSame('<div class="bbguild-card">rendered</div>', $r->getContent());
		$v = $this->vars;
		$this->assertSame('Th&lt;b&gt;rall', $v['PLAYER_NAME']);
		$this->assertSame('WOW_CARD_LEVEL 80 Orc Shaman', $v['LEVEL_RACE_CLASS']);
		$this->assertSame('Elemental', $v['SPEC_NAME']);
		$this->assertSame('Horde', $v['GUILD_NAME']);
		$this->assertSame('Officer', $v['RANK_NAME']);
		$this->assertSame('Draenor (EU) · Horde', $v['REALM_LINE']);
		$this->assertSame(612, $v['ITEM_LEVEL']);
		$this->assertSame(4321, $v['ACHIEVEMENTS']);
		$this->assertSame('/guild/3/player/7?x=1&amp;y=2', $v['U_PLAYER']);
		$this->assertSame('https://worldofwarcraft.blizzard.com/x?a=1&amp;b=2', $v['U_ARMORY']);
		$this->assertNotSame('', $v['CLASS_COLOUR']);
	}

	public function test_already_encoded_guild_name_is_not_double_encoded(): void
	{
		$c = $this->make($this->player(['guild_name' => 'Ham &amp; Eggs <x>']));
		$c->card(7);
		$this->assertSame('Ham &amp; Eggs &lt;x&gt;', $this->vars['GUILD_NAME']);
	}

	public function test_guildless_player_has_no_guild_or_rank(): void
	{
		$c = $this->make($this->player(['player_guild_id' => 0, 'guild_name' => '<Guildless>', 'rank_name' => 'Member']));
		$c->card(7);
		$this->assertSame('', $this->vars['GUILD_NAME']);
		$this->assertSame('', $this->vars['RANK_NAME']);
	}

	public function test_non_http_armory_url_is_not_linked(): void
	{
		$this->make($this->player(['player_armory_url' => 'javascript:alert(1)']))->card(7);
		$this->assertSame('', $this->vars['U_ARMORY']);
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
		$gear = $this->gear();
		$gear[0]['quality'] = 'EPIC';
		$this->make($this->player(), true, $gear)->card(7);

		$this->assertCount(2, $this->blocks);
		$this->assertSame('Helm &lt;x&gt;', $this->blocks[0]['HTML']);
		$this->assertSame('epic', $this->blocks[0]['QUALITY']);
		$this->assertSame('Legs', $this->blocks[1]['HTML']);
		$this->assertSame('common', $this->blocks[1]['QUALITY']);
	}

	public function test_gear_linked_with_bbtips(): void
	{
		$linker = $this->getMockBuilder(\stdClass::class)->addMethods(['build_link'])->getMock();
		$linker->expects($this->exactly(2))->method('build_link')
			->willReturnCallback(function ($type, $id, $opts) {
				return '<a class="bbtips" href="#' . $id . '">' . $opts['text'] . '</a>';
			});

		$this->make($this->player(), true, $this->gear(), $linker)->card(7);

		$this->assertSame('<a class="bbtips" href="#11">Helm <x></a>', $this->blocks[0]['HTML']);
		$this->assertStringContainsString('href="#14"', $this->blocks[1]['HTML']);
	}
}
