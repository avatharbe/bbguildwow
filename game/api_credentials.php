<?php
/**
 * Battle.net API credential service
 *
 * Provides application-level API credentials (client ID, client secret,
 * locale) from phpBB config, decoupled from any specific game record.
 * All WoW editions share one credential set.
 *
 * @package   bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

use avathar\bbguildwow\api\battlenet;

class api_credentials
{
	/** @var \phpbb\config\config */
	private $config;

	/** @var \phpbb\cache\service */
	private $cache;

	/** @var \phpbb\extension\manager */
	private $ext_manager;

	public function __construct(
		\phpbb\config\config $config,
		\phpbb\cache\service $cache,
		\phpbb\extension\manager $ext_manager
	)
	{
		$this->config = $config;
		$this->cache = $cache;
		$this->ext_manager = $ext_manager;
	}

	/** @return string Battle.net application client ID */
	public function get_client_id(): string
	{
		return (string) $this->config['bbguildwow_api_client_id'];
	}

	/** @return string Battle.net application client secret */
	public function get_client_secret(): string
	{
		return (string) $this->config['bbguildwow_api_client_secret'];
	}

	/** @return string API locale (e.g. en_US, de_DE) */
	public function get_locale(): string
	{
		return (string) $this->config['bbguildwow_api_locale'];
	}

	/** @return string Configured API region, defaults to 'us' if unset */
	public function get_default_region(): string
	{
		$region = (string) $this->config['bbguildwow_api_region'];
		return $region !== '' ? $region : 'us';
	}

	/** @return bool True if a client ID has been configured */
	public function is_configured(): bool
	{
		return trim($this->get_client_id()) !== '';
	}

	/** @return string Filesystem path to the bbguild core extension */
	public function get_ext_path(): string
	{
		return $this->ext_manager->get_extension_path('avathar/bbguild', true);
	}

	/**
	 * Create a configured battlenet API facade instance.
	 *
	 * @param string $api       API type (guild, character, realm, achievement, static_data)
	 * @param string $region    API region (us, eu, kr, tw)
	 * @param int    $cache_ttl Cache TTL in seconds
	 * @param string $edition   WoW edition
	 * @return battlenet        Ready-to-use API facade
	 */
	public function create_battlenet(string $api, string $region, int $cache_ttl = 3600, string $edition = 'retail'): battlenet
	{
		return new battlenet(
			$api,
			$region,
			$this->get_client_id(),
			$this->get_locale(),
			$this->get_client_secret(),
			$this->get_ext_path(),
			$this->cache,
			$cache_ttl,
			$edition
		);
	}
}
