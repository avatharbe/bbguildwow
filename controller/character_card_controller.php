<?php
/**
 * Hover card of a member's main character (#368).
 *
 * Returns a small HTML fragment (no page header or footer) that
 * styles/all/theme/main_character_card.js shows as a tooltip.
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\controller;

use avathar\bbguildwow\game\character_metrics;
use avathar\bbguildwow\game\class_colours;
use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\controller\helper;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

class character_card_controller
{
	/** Gear shown on the card, in display order. */
	const GEAR_SLOTS = ['HEAD', 'CHEST', 'LEGS', 'MAIN_HAND', 'OFF_HAND', 'TRINKET_1'];

	protected $auth;
	protected $config;
	protected $db;
	protected $language;
	protected $helper;
	protected $container;
	protected $metrics;
	protected $players_table;
	protected $guild_table;
	protected $ranks_table;
	protected $classes_table;
	protected $races_table;
	protected $factions_table;
	protected $language_table;
	protected $specs_table;
	protected $equipment_table;

	public function __construct(
		auth $auth,
		config $config,
		driver_interface $db,
		language $language,
		helper $helper,
		ContainerInterface $container,
		character_metrics $metrics,
		$players_table,
		$guild_table,
		$ranks_table,
		$classes_table,
		$races_table,
		$factions_table,
		$language_table,
		$specs_table,
		$equipment_table
	)
	{
		$this->auth = $auth;
		$this->config = $config;
		$this->db = $db;
		$this->language = $language;
		$this->helper = $helper;
		$this->container = $container;
		$this->metrics = $metrics;
		$this->players_table = $players_table;
		$this->guild_table = $guild_table;
		$this->ranks_table = $ranks_table;
		$this->classes_table = $classes_table;
		$this->races_table = $races_table;
		$this->factions_table = $factions_table;
		$this->language_table = $language_table;
		$this->specs_table = $specs_table;
		$this->equipment_table = $equipment_table;
	}

	/**
	 * @param int $player_id
	 * @return Response
	 */
	public function card($player_id)
	{
		$player_id = (int) $player_id;

		if (!$this->auth->acl_get('u_bbguild'))
		{
			return new Response('', 403);
		}

		$row = $this->load_player($player_id);
		if (!$row || ($row['game_id'] ?? '') !== 'wow')
		{
			return new Response('', 404);
		}

		$this->metrics->load([$player_id]);

		return new Response($this->render($row, $player_id, $this->load_gear($player_id)));
	}

	protected function load_player(int $player_id)
	{
		$lang = $this->db->sql_escape((string) ($this->config['bbguild_lang'] ?: 'en'));

		$sql = 'SELECT p.player_id, p.game_id, p.player_name, p.player_title, p.player_level, p.player_realm,
				p.player_region, p.player_armory_url, p.player_class_id, p.player_guild_id,
				g.name AS guild_name, rk.rank_name, f.faction_name, sp.spec_name,
				COALESCE(cl.name, cl_en.name) AS class_name,
				COALESCE(rl.name, rl_en.name) AS race_name
			FROM ' . $this->players_table . ' p
			LEFT JOIN ' . $this->guild_table . ' g ON (g.id = p.player_guild_id)
			LEFT JOIN ' . $this->ranks_table . ' rk ON (rk.guild_id = p.player_guild_id AND rk.rank_id = p.player_rank_id)
			LEFT JOIN ' . $this->races_table . ' r ON (r.game_id = p.game_id AND r.race_id = p.player_race_id)
			LEFT JOIN ' . $this->factions_table . ' f ON (f.game_id = r.game_id AND f.faction_id = r.race_faction_id)
			LEFT JOIN ' . $this->specs_table . ' sp ON (sp.spec_id = p.player_spec_id AND p.player_spec_id > 0)
			LEFT JOIN ' . $this->language_table . " cl ON (cl.attribute_id = p.player_class_id AND cl.game_id = p.game_id AND cl.attribute = 'class' AND cl.language = '" . $lang . "')
			LEFT JOIN " . $this->language_table . " cl_en ON (cl_en.attribute_id = p.player_class_id AND cl_en.game_id = p.game_id AND cl_en.attribute = 'class' AND cl_en.language = 'en')
			LEFT JOIN " . $this->language_table . " rl ON (rl.attribute_id = p.player_race_id AND rl.game_id = p.game_id AND rl.attribute = 'race' AND rl.language = '" . $lang . "')
			LEFT JOIN " . $this->language_table . " rl_en ON (rl_en.attribute_id = p.player_race_id AND rl_en.game_id = p.game_id AND rl_en.attribute = 'race' AND rl_en.language = 'en')
			WHERE p.player_id = " . $player_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $row;
	}

	/**
	 * @return array slot_type => row, only the card's slots with an item
	 */
	protected function load_gear(int $player_id): array
	{
		$sql = 'SELECT slot_type, item_id, item_name
			FROM ' . $this->equipment_table . '
			WHERE player_id = ' . $player_id . '
				AND ' . $this->db->sql_in_set('slot_type', self::GEAR_SLOTS);
		$result = $this->db->sql_query($sql);
		$by_slot = [];
		while ($r = $this->db->sql_fetchrow($result))
		{
			$by_slot[strtoupper((string) $r['slot_type'])] = $r;
		}
		$this->db->sql_freeresult($result);

		$gear = [];
		foreach (self::GEAR_SLOTS as $slot)
		{
			if (isset($by_slot[$slot]) && (string) $by_slot[$slot]['item_name'] !== '')
			{
				$gear[$slot] = $by_slot[$slot];
			}
		}

		return $gear;
	}

	protected function e($value): string
	{
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}

	protected function render(array $row, int $player_id, array $gear): string
	{
		$this->language->add_lang('wow', 'avathar/bbguildwow');

		$colour = class_colours::by_class_id((int) $row['player_class_id']);
		$style = $colour ? ' style="color: ' . $this->e($colour) . '"' : '';

		$url = $this->helper->route('avathar_bbguild_player', [
			'guild_id'  => (int) $row['player_guild_id'],
			'player_id' => $player_id,
		], false);

		$h = '<div class="bbguild-card">';
		$h .= '<div class="bbguild-card-name"><a href="' . $this->e($url) . '"' . $style . '>' . $this->e($row['player_name']) . '</a></div>';
		if ((string) $row['player_title'] !== '')
		{
			$h .= '<div class="bbguild-card-title">' . $this->e($row['player_title']) . '</div>';
		}

		$line = trim(((int) $row['player_level'] > 0 ? (int) $row['player_level'] . ' ' : '') . $row['race_name'] . ' ' . $row['class_name']);
		$h .= '<div class="bbguild-card-class"' . $style . '>' . $this->e($line) . '</div>';
		if ((string) $row['spec_name'] !== '')
		{
			$h .= '<div class="bbguild-card-spec">' . $this->e($row['spec_name']) . '</div>';
		}
		if ((string) $row['guild_name'] !== '')
		{
			$h .= '<div class="bbguild-card-guild">&lt;' . $this->e($row['guild_name']) . '&gt;'
				. ((string) $row['rank_name'] !== '' ? ' ' . $this->e($row['rank_name']) : '') . '</div>';
		}

		$where = (string) $row['player_realm'];
		if ((string) $row['player_region'] !== '')
		{
			$where .= ' (' . strtoupper((string) $row['player_region']) . ')';
		}
		if ((string) $row['faction_name'] !== '')
		{
			$where .= ($where !== '' ? ' · ' : '') . $row['faction_name'];
		}
		if ($where !== '')
		{
			$h .= '<div class="bbguild-card-realm">' . $this->e($where) . '</div>';
		}

		$ilvl = $this->metrics->gear($player_id)['ilvl'];
		$h .= '<div class="bbguild-card-stats"><span>' . $this->e($this->language->lang('WOW_CARD_ITEM_LEVEL')) . ' <b>' . (int) $ilvl . '</b></span> '
			. '<span>' . $this->e($this->language->lang('WOW_CARD_ACHIEVEMENTS')) . ' <b>' . $this->metrics->points($player_id) . '</b></span></div>';

		if ($gear)
		{
			$linker = $this->bbtips();
			$h .= '<ul class="bbguild-card-gear">';
			foreach ($gear as $item)
			{
				$name = (string) $item['item_name'];
				$h .= '<li>' . ($linker ? (string) $linker->build_link('item', (int) $item['item_id'], ['text' => $name]) : $this->e($name)) . '</li>';
			}
			$h .= '</ul>';
		}

		$h .= '<div class="bbguild-card-links"><a href="' . $this->e($url) . '">' . $this->e($this->language->lang('WOW_CARD_PROFILE')) . '</a>';
		$armory = (string) $row['player_armory_url'];
		if (preg_match('#^https?://#i', $armory))
		{
			$h .= ' · <a href="' . $this->e($armory) . '" target="_blank" rel="noopener noreferrer">' . $this->e($this->language->lang('WOW_CARD_ARMORY')) . '</a>';
		}
		$h .= '</div></div>';

		return $h;
	}

	/**
	 * bbTips' WoW linker, or null without bbTips (same detection as
	 * portal/player_detail_tabs/talents_tab.php).
	 */
	protected function bbtips()
	{
		return $this->container->has('avathar.bbtips.linker')
			? $this->container->get('avathar.bbtips.linker')->wow()
			: null;
	}
}
