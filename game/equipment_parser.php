<?php
/**
 * Equipment item parser.
 *
 * Maps Battle.net equipped_items[] entries to storable rows and resolves
 * item icon URLs via the item-media endpoint. Extracted from wow_api (#67).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguildwow\api\battlenet;

class equipment_parser
{
	/** Cache key prefix for resolved item icon URLs, keyed by item_id */
	const CACHE_KEY_ITEM_ICON = 'bbguild_wow_item_icon';

	/** Cache TTL for static data: 7 days */
	const CACHE_KEY_TTL = 604800;

	/** @var \phpbb\cache\service */
	private $cache;

	public function __construct(\phpbb\cache\service $cache)
	{
		$this->cache = $cache;
	}

	/**
	 * Map one Battle.net equipped_items[] entry to storable rows.
	 *
	 * @param array $item One element of getCharacterEquipment()['equipped_items']
	 * @return array ['slot_type'=>string, 'equipment'=>array, 'stats'=>array]
	 */
	public function parse_equipped_item(array $item): array
	{
		$slot_type = isset($item['slot']['type']) ? (string) $item['slot']['type'] : '';

		$enchant_id = 0;
		if (!empty($item['enchantments']) && is_array($item['enchantments']))
		{
			foreach ($item['enchantments'] as $ench)
			{
				if (isset($ench['enchantment_slot']['type']) && $ench['enchantment_slot']['type'] === 'PERMANENT')
				{
					$enchant_id = isset($ench['enchantment_id']) ? (int) $ench['enchantment_id'] : 0;
					break;
				}
			}
		}

		$gem_ids = $this->join_item_ids($item['sockets'] ?? array(), 'item');
		$bonus_ids = (!empty($item['bonus_list']) && is_array($item['bonus_list']))
			? implode(':', array_map('intval', $item['bonus_list'])) : '';
		$set_item_ids = isset($item['set']['items']) && is_array($item['set']['items'])
			? $this->join_item_ids($item['set']['items'], 'item') : '';

		$icon_url = '';

		$stats_by_type = array();
		if (!empty($item['stats']) && is_array($item['stats']))
		{
			foreach ($item['stats'] as $stat)
			{
				if (!empty($stat['is_negated']))
				{
					continue;
				}
				$stat_type = isset($stat['type']['type']) ? (string) $stat['type']['type'] : '';
				if ($stat_type === '')
				{
					continue;
				}
				$stats_by_type[$stat_type] = array('stat_type' => $stat_type, 'stat_value' => isset($stat['value']) ? (int) $stat['value'] : 0);
			}
		}
		$stats = array_values($stats_by_type);

		return array(
			'slot_type' => $slot_type,
			'equipment' => array(
				'item_id'      => isset($item['item']['id']) ? (int) $item['item']['id'] : 0,
				'item_name'    => isset($item['name']) ? (string) $item['name'] : '',
				'item_level'   => isset($item['level']['value']) ? (int) $item['level']['value'] : 0,
				'quality'      => isset($item['quality']['type']) ? (string) $item['quality']['type'] : '',
				'icon_url'     => $icon_url,
				'enchant_id'   => $enchant_id,
				'gem_ids'      => $gem_ids,
				'bonus_ids'    => $bonus_ids,
				'set_item_ids' => $set_item_ids,
			),
			'stats' => $stats,
		);
	}

	/**
	 * Resolve an item's icon render URL via Battle.net's item-media endpoint,
	 * cached by item_id.
	 *
	 * @param int    $item_id
	 * @param string $region
	 * @return string Icon render URL, or '' if unresolvable
	 */
	public function resolve_item_icon_url(int $item_id, string $region): string
	{
		if ($item_id <= 0)
		{
			return '';
		}

		$cache_key = self::CACHE_KEY_ITEM_ICON . '_' . $item_id;
		$cached = $this->cache->get($cache_key);
		if ($cached !== false)
		{
			return $cached;
		}

		$game = $this->get_game_from_db();
		if (!$game || trim($game->getApikey()) == '')
		{
			return '';
		}

		$ext_path = $this->get_ext_path();
		$api = $this->create_battlenet($region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path);
		if (!isset($api->static_data))
		{
			return '';
		}
		$data = $api->static_data->getItemMedia($item_id);
		unset($api);

		$icon_url = '';
		if (isset($data['response']['assets']) && is_array($data['response']['assets']))
		{
			foreach ($data['response']['assets'] as $asset)
			{
				if (isset($asset['key'], $asset['value']) && $asset['key'] === 'icon')
				{
					$icon_url = (string) $asset['value'];
					break;
				}
			}
		}

		if ($icon_url !== '')
		{
			$this->cache->put($cache_key, $icon_url, self::CACHE_KEY_TTL);
		}

		return $icon_url;
	}

	protected function create_battlenet(string $region, string $apikey, string $locale, string $privkey, string $ext_path): battlenet
	{
		return new battlenet('playable-data', $region, $apikey, $locale, $privkey, $ext_path, $this->cache, 3600, 'retail');
	}

	protected function get_ext_path(): string
	{
		global $phpbb_container;
		$ext_manager = $phpbb_container->get('ext.manager');
		return $ext_manager->get_extension_path('avathar/bbguild', true);
	}

	/**
	 * Colon-join the nested item ids of a list (sockets / set items).
	 *
	 * @param array  $list
	 * @param string $key  Nested key holding ['id'] (e.g. 'item')
	 * @return string
	 */
	public function join_item_ids(array $list, string $key): string
	{
		$ids = array();
		foreach ($list as $entry)
		{
			if (isset($entry[$key]['id']))
			{
				$ids[] = (int) $entry[$key]['id'];
			}
		}
		return implode(':', $ids);
	}

	protected function get_game_from_db()
	{
		try
		{
			global $phpbb_container;
			$user = $phpbb_container->get('user');
			$phpbb_container->get('language')->add_lang('admin', 'avathar/bbguild');

			$game = new \avathar\bbguild\model\games\game(
				$phpbb_container->get('dbal.conn'),
				$phpbb_container->get('cache.driver'),
				$phpbb_container->get('config'),
				$user,
				$phpbb_container->get('ext.manager'),
				$phpbb_container->getParameter('avathar.bbguild.tables.bb_classes'),
				$phpbb_container->getParameter('avathar.bbguild.tables.bb_races'),
				$phpbb_container->getParameter('avathar.bbguild.tables.bb_language'),
				$phpbb_container->getParameter('avathar.bbguild.tables.bb_factions'),
				$phpbb_container->getParameter('avathar.bbguild.tables.bb_games')
			);
			$game->game_id = 'wow';
			$game->get_game();
			return $game;
		}
		catch (\Exception $e)
		{
			return null;
		}
	}
}
