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
use avathar\bbguildwow\game\wow_provider;
use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\controller\helper;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use phpbb\template\template;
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
	protected $template;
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
		template $template,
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
		$this->template = $template;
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
		if (!$row || !wow_provider::is_wow_game($row['game_id'] ?? ''))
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
				g.name AS guild_name, g.game_id AS guild_game_id, rk.rank_name, f.faction_name, sp.spec_name,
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
		$sql = 'SELECT slot_type, item_id, item_name, quality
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
		// EPV flags htmlspecialchars but utf8_htmlspecialchars lacks double_encode=false,
		// which we need to avoid &amp; → &amp;amp; on pre-encoded Battle.net data.
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
	}

	/** Blizzard quality type => CSS suffix (colours in main_character_card.css). */
	const QUALITIES = ['LEGENDARY' => 'legendary', 'EPIC' => 'epic', 'RARE' => 'rare', 'UNCOMMON' => 'uncommon'];

	protected function render(array $row, int $player_id, array $gear): string
	{
		$this->language->add_lang('wow', 'avathar/bbguildwow');

		$colour = class_colours::by_class_id((int) $row['player_class_id']);

		$url = $this->helper->route('avathar_bbguild_player', [
			'guild_id'  => (int) $row['player_guild_id'],
			'player_id' => $player_id,
		], false);

		$level = (int) $row['player_level'] > 0 ? $this->language->lang('WOW_CARD_LEVEL') . ' ' . (int) $row['player_level'] . ' ' : '';
		$is_forever = (($row['guild_game_id'] ?? '') === 'wow_forever');
		$where = (string) $row['player_realm'];
		if (!$is_forever && (string) $row['player_region'] !== '')
		{
			$where .= ' (' . strtoupper((string) $row['player_region']) . ')';
		}
		if ((string) $row['faction_name'] !== '')
		{
			$where .= ($where !== '' ? ' · ' : '') . $row['faction_name'];
		}

		$armory = (string) $row['player_armory_url'];
		$guildless = (int) $row['player_guild_id'] === 0;

		$this->template->set_filenames(['bbguild_card' => '@avathar_bbguildwow/character_card.html']);
		$this->template->assign_vars([
			'U_PLAYER'         => $this->e($url),
			'U_ARMORY'         => preg_match('#^https?://#i', $armory) ? $this->e($armory) : '',
			'CLASS_COLOUR'     => $colour ? $this->e($colour) : '',
			'PLAYER_NAME'      => $this->e($row['player_name']),
			'PLAYER_TITLE'     => $this->e($row['player_title']),
			'LEVEL_RACE_CLASS' => $this->e(trim($level . $row['race_name'] . ' ' . $row['class_name'])),
			'SPEC_NAME'        => $this->e($row['spec_name']),
			// Guild 0 is the <Guildless> placeholder guild: no guild line.
			'GUILD_NAME'       => $guildless ? '' : $this->e($row['guild_name']),
			'RANK_NAME'        => $guildless ? '' : $this->e($row['rank_name']),
			'REALM_LINE'       => $this->e($where),
			'ITEM_LEVEL'       => (int) $this->metrics->gear($player_id)['ilvl'],
			'ACHIEVEMENTS'     => (int) $this->metrics->points($player_id),
			'LA_ITEM_LEVEL'    => $this->e($this->language->lang('WOW_CARD_ITEM_LEVEL')),
			'LA_ACHIEVEMENTS'  => $this->e($this->language->lang('WOW_CARD_ACHIEVEMENTS')),
			'LA_PROFILE'       => $this->e($this->language->lang('WOW_CARD_PROFILE')),
			'LA_ARMORY'        => $this->e($this->language->lang('WOW_CARD_ARMORY')),
		]);

		$linker = $gear ? $this->bbtips() : null;
		foreach ($gear as $item)
		{
			$name = (string) $item['item_name'];
			$this->template->assign_block_vars('gear', [
				'QUALITY' => self::QUALITIES[strtoupper((string) ($item['quality'] ?? ''))] ?? 'common',
				// bbTips escapes the link text itself
				'HTML'    => $linker ? (string) $linker->build_link('item', (int) $item['item_id'], ['text' => $name]) : $this->e($name),
			]);
		}

		return $this->template->assign_display('bbguild_card');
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
