<?php
/**
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace avathar\bbguildwow\tests\game;

use PHPUnit\Framework\TestCase;
use avathar\bbguildwow\game\equipment_parser;

class equipment_parser_test extends TestCase
{
	/** @var equipment_parser */
	protected $parser;

	protected function setUp(): void
	{
		parent::setUp();

		$cache = $this->createMock(\phpbb\cache\service::class);
		$this->parser = new equipment_parser($cache);
	}

	private function sample_head_item(): array
	{
		return array(
			'slot'    => array('type' => 'HEAD'),
			'item'    => array('id' => 50468),
			'name'    => 'Sanctified Lightsworn Headpiece',
			'level'   => array('value' => 277),
			'quality' => array('type' => 'EPIC'),
			'enchantments' => array(
				array('enchantment_id' => 9999, 'enchantment_slot' => array('type' => 'TEMPORARY')),
				array('enchantment_id' => 4800, 'enchantment_slot' => array('type' => 'PERMANENT')),
			),
			'sockets' => array(
				array('item' => array('id' => 40133)),
				array('item' => array('id' => 40132)),
			),
			'bonus_list' => array(6652, 1487),
			'set' => array('items' => array(
				array('item' => array('id' => 50468)),
				array('item' => array('id' => 50469)),
			)),
			'stats' => array(
				array('type' => array('type' => 'STRENGTH'), 'value' => 120),
				array('type' => array('type' => 'CRIT_RATING'), 'value' => 45),
				array('type' => array('type' => 'AGILITY'), 'value' => 5, 'is_negated' => true),
			),
		);
	}

	public function test_parse_equipped_item_core(): void
	{
		$out = $this->parser->parse_equipped_item($this->sample_head_item());
		$this->assertSame('HEAD', $out['slot_type']);
		$eq = $out['equipment'];
		$this->assertSame(50468, $eq['item_id']);
		$this->assertSame(277, $eq['item_level']);
		$this->assertSame('EPIC', $eq['quality']);
		$this->assertSame(4800, $eq['enchant_id']);
		$this->assertSame('40133:40132', $eq['gem_ids']);
		$this->assertSame('6652:1487', $eq['bonus_ids']);
		$this->assertSame('50468:50469', $eq['set_item_ids']);
		$this->assertSame('', $eq['icon_url']);
	}

	public function test_parse_equipped_item_stats_skip_negated(): void
	{
		$out = $this->parser->parse_equipped_item($this->sample_head_item());
		$this->assertSame(
			array(
				array('stat_type' => 'STRENGTH', 'stat_value' => 120),
				array('stat_type' => 'CRIT_RATING', 'stat_value' => 45),
			),
			$out['stats']
		);
	}

	public function test_parse_equipped_item_stats_dedupe(): void
	{
		$item = $this->sample_head_item();
		$item['stats'] = array(
			array('type' => array('type' => 'CRIT_RATING'), 'value' => 10),
			array('type' => array('type' => 'CRIT_RATING'), 'value' => 25),
		);

		$out = $this->parser->parse_equipped_item($item);
		$this->assertSame(
			array(array('stat_type' => 'CRIT_RATING', 'stat_value' => 25)),
			$out['stats']
		);
	}

	public function test_join_item_ids(): void
	{
		$list = array(
			array('item' => array('id' => 100)),
			array('item' => array('id' => 200)),
			array('other' => array('id' => 300)),
		);
		$this->assertSame('100:200', $this->parser->join_item_ids($list, 'item'));
	}

	public function test_resolve_item_icon_url_zero_id(): void
	{
		$this->assertSame('', $this->parser->resolve_item_icon_url(0, 'eu'));
	}
}
