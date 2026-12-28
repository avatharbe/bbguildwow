<?php
/**
 * Battle.net WoW Realm API
 *
 * @package   bbguildwow v2.0
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 * @author    Andreas Vandenberghe <sajaki@avathar.be>
 * @author    Chris Saylor
 * @author    Daniel Cannon <daniel@danielcannon.co.uk>
 * @copyright Copyright (c) 2011, 2015 Chris Saylor, Daniel Cannon, Andreas Vandenberghe
 * @link      https://develop.battle.net/
 */

namespace avathar\bbguildwow\api;

/**
 * Realm resource.
 *
 * @package avathar\bbguildwow\api
 */
class battlenet_realm extends battlenet_resource
{
	/** @var array */
	protected $methods_allowed = array('status');

	/** @var string */
	protected $endpoint = 'realm';

	/**
	 * Get status results for all realms.
	 *
	 * @return array
	 */
	public function getAllRealmStatus()
	{
		return $this->consume('status', array());
	}

	/**
	 * Get the current PvP season ID and name.
	 *
	 * @return array{id: int, name: string} Season data, or id=0 on failure
	 */
	public function getCurrentPvPSeason(): array
	{
		$index = $this->fetchGameData('data/wow/pvp-season/index');
		$season_id = (int) ($index['current_season']['id'] ?? 0);
		if (!$season_id)
		{
			return array('id' => 0, 'name' => '');
		}

		$detail = $this->fetchGameData('data/wow/pvp-season/' . $season_id);
		$raw_name = $detail['season_name'] ?? '';
		if (preg_match('/\((.+)\)/', $raw_name, $m))
		{
			$raw_name = $m[1];
		}

		return array('id' => $season_id, 'name' => $raw_name);
	}

	/**
	 * Fetch any Game Data API endpoint using the realm resource's auth.
	 *
	 * @param string $path           API path (e.g. "data/wow/reputation-faction/index")
	 * @param string $namespace_type Namespace type: "dynamic" (default) or "static"
	 * @return array|false           Response data, or false on failure
	 */
	public function fetchGameData(string $path, string $namespace_type = 'dynamic')
	{
		$url = $this->api_url[$this->region] ?? '';
		if (!$url)
		{
			return false;
		}
		$ns = $namespace_type . '-' . $this->region;
		$url .= $path . '?namespace=' . $ns . '&locale=' . $this->locale;

		$cachesignature = 'bbguildwow_api_' . base64_encode($url);
		if ($cached = $this->_getCachedResult($cachesignature))
		{
			if (isset($cached['response']) && !isset($cached['response']['code']))
			{
				return $cached['response'];
			}
		}

		$data = $this->_authenticatedRequest($url);
		if ($data !== false && isset($data['response']) && !isset($data['response']['code']))
		{
			$this->cache->put($cachesignature, $data, $this->cacheTtl);
			return $data['response'];
		}

		return false;
	}

	/**
	 * Get status results for specified realm(s).
	 *
	 * @param  array $realms
	 * @return mixed
	 */
	public function getRealmStatus(array $realms)
	{
		global $user;
		$data = array();

		if (count($realms) == 0)
		{
			throw new battlenet_api_exception($user->lang['WOWAPI_NO_REALMS']);
		}
		else
		{
			$realm_str = 'realms=';
			foreach ($realms as $key => $realm)
			{
				$realm_str .= ($key == 0 ? '' : ',') . rawurlencode($realm);
			}
			$data = $this->consume(
				'status', array(
					'data' => $realm_str,
				)
			);
		}
		return $data;
	}
}
