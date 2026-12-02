<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * Official WoW class colours, keyed by the class ids seeded in wow_installer.
 */

namespace avathar\bbguildwow\game;

class class_colours
{
	/** @var array<int, string> */
	const COLOURS = [
		1  => '#C69B6D', // Warrior
		2  => '#F48CBA', // Paladin
		3  => '#AAD372', // Hunter
		4  => '#FFF468', // Rogue
		5  => '#FFFFFF', // Priest
		6  => '#C41E3A', // Death Knight
		7  => '#0070DD', // Shaman
		8  => '#3FC7EB', // Mage
		9  => '#8788EE', // Warlock
		10 => '#00FF98', // Monk
		11 => '#FF7C0A', // Druid
		12 => '#A330C9', // Demon Hunter
		13 => '#33937F', // Evoker
	];

	/**
	 * @param int $class_id
	 * @return string|null #RRGGBB, or null for an unknown class
	 */
	public static function by_class_id(int $class_id): ?string
	{
		$colour = self::COLOURS[$class_id] ?? null;

		return ($colour !== null && preg_match('/^#[0-9A-F]{6}$/', $colour)) ? $colour : null;
	}
}
