<?php
/**
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 *
 * Adds WoW details (class colour, achievement points, item level, render,
 * faction icon, hover card) to the bbGuild main character block (#368).
 */

namespace avathar\bbguildwow\event;

use avathar\bbguild\model\admin\asset_url_resolver;
use avathar\bbguildwow\game\character_metrics;
use avathar\bbguildwow\game\class_colours;
use phpbb\controller\helper;
use phpbb\path_helper;
use phpbb\template\template;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class main_character_listener implements EventSubscriberInterface
{
	// Faction ids as seeded in game/wow_installer.php:39-40.
	const FACTION_ALLIANCE = 1;
	const FACTION_HORDE = 2;

	/** @var character_metrics */
	protected $metrics;

	/** @var asset_url_resolver */
	protected $asset_url_resolver;

	/** @var path_helper */
	protected $path_helper;

	/** @var helper */
	protected $helper;

	/** @var template */
	protected $template;

	public function __construct(character_metrics $metrics, asset_url_resolver $asset_url_resolver, path_helper $path_helper, helper $helper, template $template)
	{
		$this->helper = $helper;
		$this->template = $template;
		$this->metrics = $metrics;
		$this->asset_url_resolver = $asset_url_resolver;
		$this->path_helper = $path_helper;
	}

	public static function getSubscribedEvents()
	{
		return [
			'avathar.bbguild.main_character_display' => 'on_display',
		];
	}

	public function on_display($event)
	{
		$player_row = $event['player_row'];
		if (($player_row['game_id'] ?? '') !== 'wow')
		{
			return;
		}

		$tpl_ary = $event['tpl_ary'];
		$player_id = (int) $player_row['player_id'];

		$ids = array_map('intval', $player_row['page_player_ids'] ?? []);
		if (!in_array($player_id, $ids, true))
		{
			$ids[] = $player_id;
		}
		$this->metrics->load($ids);

		$colour = class_colours::by_class_id((int) ($player_row['player_class_id'] ?? 0));
		$gear = $this->metrics->gear($player_id);

		$tpl_ary['BBGUILD_CHAR_CLASS_COLOUR'] = $colour ?? '';
		$tpl_ary['BBGUILD_CHAR_ACHIEVEMENTS'] = $this->metrics->points($player_id);
		$tpl_ary['BBGUILD_CHAR_ITEM_LEVEL'] = $gear['ilvl'];
		$tpl_ary['BBGUILD_CHAR_RENDER'] = $this->asset_url_resolver->resolve_render_url($gear['render'], $player_id);
		$tpl_ary['BBGUILD_CHAR_FACTION_ICON'] = $this->faction_icon((int) ($player_row['faction_id'] ?? 0));

		// The card only makes sense where core left the link in place.
		if (($tpl_ary['U_BBGUILD_CHAR'] ?? '') !== '')
		{
			$tpl_ary['S_BBGUILD_CHAR_CARD'] = true;

			// Page-level: tells overall_footer_after.html to load the card
			// script once, and where to fetch from (player id 0 = base).
			$this->template->assign_var('U_BBGUILDWOW_CARD', $this->helper->route('avathar_bbguildwow_character_card', ['player_id' => 0], false));
		}

		$event['tpl_ary'] = $tpl_ary;
	}

	protected function faction_icon(int $faction_id): string
	{
		if ($faction_id === self::FACTION_ALLIANCE)
		{
			$file = 'wow_alliance.png';
		}
		else if ($faction_id === self::FACTION_HORDE)
		{
			$file = 'wow_horde.png';
		}
		else
		{
			return '';
		}

		return $this->path_helper->get_web_root_path() . 'ext/avathar/bbguildwow/images/roster_classes/' . $file;
	}
}
