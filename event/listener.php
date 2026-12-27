<?php
/**
 * bbGuild WoW plugin - Event listener
 *
 * Provides WoW-specific template variables (achievement points, armory URL)
 * for the bbGuild sidebar when the current guild is a WoW guild.
 * Also handles ACP template events for game/guild/player editing.
 *
 * @package   avathar\bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\event;

use avathar\bbguild\model\admin\asset_url_resolver;
use phpbb\config\config;
use phpbb\controller\helper;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use phpbb\request\request;
use phpbb\template\template;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class listener implements EventSubscriberInterface
{
	/** @var config */
	private $config;

	/** @var template */
	private $template;

	/** @var driver_interface */
	private $db;

	/** @var request */
	private $request;

	/** @var helper */
	private $helper;

	/** @var language */
	private $language;

	/** @var string */
	private $guild_wow_table;

	/** @var string */
	private $bb_players_table;

	/** @var asset_url_resolver */
	private $asset_url_resolver;

	/** @var string */
	private $bb_specializations_table;

	/** @var string */
	private $bb_language_table;

	/**
	 * @param config             $config
	 * @param template           $template
	 * @param driver_interface   $db
	 * @param request            $request
	 * @param helper             $helper
	 * @param language           $language
	 * @param string             $guild_wow_table
	 * @param string             $bb_players_table
	 * @param asset_url_resolver $asset_url_resolver
	 * @param string             $bb_specializations_table
	 * @param string             $bb_language_table
	 */
	public function __construct(config $config, template $template, driver_interface $db, request $request, helper $helper, language $language, $guild_wow_table, $bb_players_table, asset_url_resolver $asset_url_resolver, $bb_specializations_table, $bb_language_table)
	{
		$this->config = $config;
		$this->template = $template;
		$this->db = $db;
		$this->request = $request;
		$this->helper = $helper;
		$this->language = $language;
		$this->guild_wow_table = $guild_wow_table;
		$this->bb_players_table = $bb_players_table;
		$this->asset_url_resolver = $asset_url_resolver;
		$this->bb_specializations_table = $bb_specializations_table;
		$this->bb_language_table = $bb_language_table;
	}

	/**
	 * @return array
	 */
	public static function getSubscribedEvents()
	{
		return array(
			'core.user_setup'                           => 'load_language_on_setup',
			'core.page_header_after'                    => 'add_wow_guild_vars',
			'avathar.bbguild.acp_editgames_display'     => 'on_editgames_display',
			'avathar.bbguild.acp_editgames_submit'      => 'on_editgames_submit',
			'avathar.bbguild.acp_addguild_display'      => 'on_editguild_display',
			'avathar.bbguild.acp_addguild_submit'       => 'on_editguild_submit',
			'avathar.bbguild.acp_editguild_display'     => 'on_editguild_display',
			'avathar.bbguild.acp_editguild_submit'      => 'on_editguild_submit',
			'avathar.bbguild.acp_listplayers_display'   => 'on_listplayers_display',
			'avathar.bbguild.acp_config_display'        => 'on_config_display',
			'avathar.bbguild.acp_config_submit'         => 'on_config_submit',
			'avathar.bbguild.player_detail_display'     => 'on_player_detail_display',
		);
	}

	/**
	 * Load WoW plugin language file during user setup.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function load_language_on_setup($event)
	{
		$lang_set_ext = $event['lang_set_ext'];
		$lang_set_ext[] = array(
			'ext_name' => 'avathar/bbguildwow',
			'lang_set' => 'wow',
		);
		$event['lang_set_ext'] = $lang_set_ext;
	}

	/**
	 * When the current page is a bbGuild page with a WoW guild,
	 * load WoW-specific guild data and assign template variables.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function add_wow_guild_vars($event)
	{
		// Only act when bbGuild has set GAME_ID and GUILD_ID template vars
		$tpldata = $this->template->retrieve_vars(array('GAME_ID', 'GUILD_ID'));

		$game_id = isset($tpldata['GAME_ID']) ? $tpldata['GAME_ID'] : '';
		$guild_id = isset($tpldata['GUILD_ID']) ? (int) $tpldata['GUILD_ID'] : 0;

		if ($game_id !== 'wow' || $guild_id <= 0)
		{
			return;
		}

		$sql = 'SELECT achievementpoints, guildarmoryurl
				FROM ' . $this->guild_wow_table . '
				WHERE guild_id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if ($row)
		{
			$this->template->assign_vars(array(
				'ACHIEV'              => $row['achievementpoints'],
				'ARMORY'              => $row['guildarmoryurl'],
				'ARMORY_URL'          => $row['guildarmoryurl'],
			));
		}
	}

	/**
	 * Populate WoW API credential fields on the edit game page.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_editgames_display($event)
	{
		$game_id = $event['game_id'];
		if ($game_id !== 'wow')
		{
			return;
		}

		$editgame = $event['editgame'];

		// Populate apilocale dropdown
		$region = (string) $editgame->getRegion();
		if ($region === '')
		{
			$region = 'us';
		}

		$apilocales = $editgame->getApilocales($region);
		$current_locale = (string) $editgame->get_apilocale();

		if (is_array($apilocales))
		{
			foreach ($apilocales as $locale)
			{
				$this->template->assign_block_vars('apilocale_row', array(
					'VALUE'    => $locale,
					'SELECTED' => ($current_locale == $locale) ? ' selected="selected"' : '',
					'OPTION'   => $locale,
				));
			}
		}

		$this->template->assign_vars(array(
			'APIKEY'  => (string) $editgame->getApikey(),
			'PRIVKEY' => (string) $editgame->get_privkey(),
		));
	}

	/**
	 * Read WoW API credentials from the form and set them on the game object.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_editgames_submit($event)
	{
		$game_id = $event['game_id'];
		if ($game_id !== 'wow')
		{
			return;
		}

		$editgame = $event['editgame'];
		$editgame->setApikey($this->request->variable('apikey', '', true));
		$editgame->set_privkey($this->request->variable('privkey', '', true));
		$editgame->set_apilocale($this->request->variable('apilocale', '', true));
	}

	/**
	 * Populate ARMORY_URL on the edit guild page for WoW guilds.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_editguild_display($event)
	{
		$game_id = $event['game_id'];
		if ($game_id !== 'wow')
		{
			return;
		}

		$updateguild = $event['updateguild'];

		// Assign edition dropdown template vars (needed for both add and edit)
		$current_edition = $updateguild->getGameEdition();
		$editions = array(
			'retail'       => 'WOW_EDITION_RETAIL',
			'classic_era'  => 'WOW_EDITION_CLASSIC_ERA',
			'classic_prog' => 'WOW_EDITION_CLASSIC_PROG',
			'classic_ann'  => 'WOW_EDITION_CLASSIC_ANN',
			'forever'      => 'WOW_EDITION_FOREVER',
		);
		foreach ($editions as $value => $lang_key)
		{
			$this->template->assign_block_vars('wow_edition_row', array(
				'VALUE'    => $value,
				'SELECTED' => ($current_edition === $value) ? ' selected="selected"' : '',
				'OPTION'   => $lang_key,
			));
		}
		$this->template->assign_vars(array(
			'GAME_EDITION' => $current_edition,
		));

		$guild_id = (int) $updateguild->getGuildid();

		if ($guild_id <= 0)
		{
			return;
		}

		$sql = 'SELECT guildarmoryurl
				FROM ' . $this->guild_wow_table . '
				WHERE guild_id = ' . $guild_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if ($row)
		{
			$sync_hash = generate_link_hash('bbguildwow_sync_' . $guild_id);
			$this->template->assign_vars(array(
				'ARMORY_URL'        => $row['guildarmoryurl'],
				'U_ROSTER_SYNC'     => $this->helper->route('avathar_bbguildwow_sync_roster', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_SPEC_SYNC'       => $this->helper->route('avathar_bbguildwow_sync_specs', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_PORTRAIT_SYNC'   => $this->helper->route('avathar_bbguildwow_sync_portraits', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_CATEGORY_SYNC'   => $this->helper->route('avathar_bbguildwow_sync_categories', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_ACHIEV_SYNC'     => $this->helper->route('avathar_bbguildwow_sync_achievements', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_PLAYER_ACHIEV_SYNC' => $this->helper->route('avathar_bbguildwow_sync_player_achievements', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
				'U_EQUIPMENT_SYNC'  => $this->helper->route('avathar_bbguildwow_sync_equipment', array('guild_id' => $guild_id, 'hash' => $sync_hash)),
			));
		}
	}

	/**
	 * Handle game edition on guild update submit for WoW guilds.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_editguild_submit($event)
	{
		$game_id = $event['game_id'];
		if ($game_id !== 'wow')
		{
			return;
		}

		$updateguild = $event['updateguild'];
		$updateguild->setGameEdition($this->request->variable('game_edition', 'retail'));
	}

	/**
	 * Set HAS_API flag on the list players page for WoW guilds.
	 * (This is handled via the core event dispatch — the core already
	 * checks has_api() via game_registry, so no WoW-specific action needed.)
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_listplayers_display($event)
	{
		// The core already sets HAS_API from game_registry->has_api().
		// This handler is available for future WoW-specific player list vars.
	}

	/**
	 * Inject the "Show Achievement Points" checkbox into the bbGuild config page.
	 */
	public function on_config_display()
	{
		$this->template->assign_vars(array(
			'F_SHOWACHIEV'        => (int) $this->config['bbguild_show_achiev'],
			'F_ACHIEV_HIDE_EMPTY' => (int) $this->config['bbguild_achiev_hide_empty'],
		));
	}

	/**
	 * Display WoW-specific data on the player detail page.
	 * Currently shows the active specialization.
	 *
	 * @param \phpbb\event\data $event
	 */
	public function on_player_detail_display($event)
	{
		global $phpbb_container;

		$player_id = (int) $event['player_id'];

		$sql = 'SELECT p.game_id, p.player_spec, p.player_class_id, p.player_render_url, g.game_edition
			FROM ' . $this->bb_players_table . ' p
			LEFT JOIN ' . $phpbb_container->getParameter('avathar.bbguild.tables.bb_guild') . ' g
				ON g.id = p.player_guild_id
			WHERE p.player_id = ' . $player_id;
		$result = $this->db->sql_query($sql);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row || $row['game_id'] !== 'wow')
		{
			return;
		}

		$spec = $row['player_spec'];
		if (empty($spec) || $spec === 'N/A')
		{
			$spec = '';
		}

		// Role: derived from the character's active spec (as defined in
		// the ACP's Specializations panel), not the legacy free-text
		// player_role column -- WoW's roster sync only ever sets that to
		// the literal 'NA' placeholder at character creation and never
		// revisits it, so it can never reflect anything real for WoW.
		$role = '';
		if ($spec !== '')
		{
			$sql = 'SELECT l.name
				FROM ' . $this->bb_specializations_table . ' s
				LEFT JOIN ' . $this->bb_language_table . ' l
					ON l.game_id = s.game_id AND l.attribute = \'role\' AND l.attribute_id = s.role_id
						AND l.language = \'' . $this->db->sql_escape((string) $this->config['bbguild_lang']) . '\'
				WHERE s.game_id = \'wow\'
					AND s.class_id = ' . (int) $row['player_class_id'] . '
					AND s.spec_name = \'' . $this->db->sql_escape($spec) . '\'';
			$role_result = $this->db->sql_query($sql);
			$role_row = $this->db->sql_fetchrow($role_result);
			$this->db->sql_freeresult($role_result);

			$role = $role_row ? (string) $role_row['name'] : '';
		}

		// Load equipment
		$equipment_table = $phpbb_container->getParameter('avathar.bbguildwow.tables.bb_player_equipment');
		$sql = 'SELECT slot_type, item_id, item_name, item_level, quality, icon_url,
				enchant_id, gem_ids, bonus_ids, set_item_ids
			FROM ' . $equipment_table . '
			WHERE player_id = ' . $player_id . '
			ORDER BY slot_type';
		$result = $this->db->sql_query($sql);

		$equipment = array();
		$total_ilvl = 0;
		$item_count = 0;
		while ($eq_row = $this->db->sql_fetchrow($result))
		{
			$equipment[$eq_row['slot_type']] = $eq_row;
			if ((int) $eq_row['item_level'] > 0)
			{
				$total_ilvl += (int) $eq_row['item_level'];
				$item_count++;
			}
		}
		$this->db->sql_freeresult($result);

		$avg_ilvl = ($item_count > 0) ? round($total_ilvl / $item_count) : 0;

		// Assign equipment block vars in slot order
		$slot_order = array(
			'HEAD', 'NECK', 'SHOULDER', 'BACK', 'CHEST', 'WRIST',
			'HANDS', 'WAIST', 'LEGS', 'FEET',
			'FINGER_1', 'FINGER_2', 'TRINKET_1', 'TRINKET_2',
			'MAIN_HAND', 'OFF_HAND',
		);

		$bbtips_wow = null;
		if ($phpbb_container->has('avathar.bbtips.linker'))
		{
			$bbtips_wow = $phpbb_container->get('avathar.bbtips.linker')->wow();
		}

		foreach ($slot_order as $slot)
		{
			if (isset($equipment[$slot]))
			{
				$eq = $equipment[$slot];

				$item_link = '';
				if ($bbtips_wow !== null && (int) $eq['item_id'] > 0)
				{
					$item_link = $bbtips_wow->build_link('item', (int) $eq['item_id'], array(
						'ench'  => (int) $eq['enchant_id'] ?: '',
						'gems'  => $eq['gem_ids'],
						'pcs'   => $eq['set_item_ids'],
						'bonus' => $eq['bonus_ids'],
					));
				}

				$this->template->assign_block_vars('wow_equipment', array(
					'SLOT'       => $slot,
					'SLOT_LABEL' => str_replace('_', ' ', ucwords(strtolower($slot), '_')),
					'ITEM_ID'    => (int) $eq['item_id'],
					'ITEM_NAME'  => $eq['item_name'],
					'ITEM_LEVEL' => (int) $eq['item_level'],
					'QUALITY'    => $eq['quality'],
					'ICON_URL'   => $eq['icon_url'],
					'ITEM_LINK'  => $item_link,
					'S_HAS_ITEM' => true,
				));
			}
			else
			{
				$this->template->assign_block_vars('wow_equipment', array(
					'SLOT'       => $slot,
					'SLOT_LABEL' => str_replace('_', ' ', ucwords(strtolower($slot), '_')),
					'ITEM_ID'    => 0,
					'ITEM_NAME'  => '',
					'ITEM_LEVEL' => 0,
					'QUALITY'    => '',
					'ICON_URL'   => '',
					'ITEM_LINK'  => '',
					'S_HAS_ITEM' => false,
				));
			}
		}

		if ($avg_ilvl > 0)
		{
			$this->template->assign_block_vars('header_pills', array(
				'PILL_LABEL' => $this->language->lang('WOW_AVG_ILVL') . ': ' . $avg_ilvl,
			));
		}

		$render_url = $this->asset_url_resolver->resolve_render_url((string) $row['player_render_url'], $player_id);

		$edition = !empty($row['game_edition']) ? $row['game_edition'] : 'retail';

		$this->template->assign_vars(array(
			'WOW_PLAYER_SPEC'     => $spec,
			'WOW_ROLE'            => $role,
			'WOW_AVG_ILVL'        => $avg_ilvl,
			'WOW_STATS_URL'       => $this->helper->route('avathar_bbguildwow_character_stats', array('player_id' => $player_id)),
			'WOW_RENDER_URL'      => $render_url,
			'S_WOW_PLAYER'        => true,
			'S_WOW_HAS_EQUIPMENT' => !empty($equipment),
			'S_WOW_HAS_RENDER'    => !empty($render_url),
			'WOW_REALM_LABEL'     => $this->language->lang($edition === 'forever' ? 'WOW_RULESET' : 'REALM'),
		));
	}

	/**
	 * Save the achievement settings from the bbGuild config page.
	 */
	public function on_config_submit()
	{
		$this->config->set('bbguild_show_achiev', $this->request->variable('bbguild_show_achiev', 0), true);
		$this->config->set('bbguild_achiev_hide_empty', $this->request->variable('bbguild_achiev_hide_empty', 0), true);
	}

}
