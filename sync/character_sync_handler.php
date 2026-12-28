<?php
/**
 *
 * @package bbGuild WoW Extension
 * @copyright (c) 2026 avathar.be
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 * Implements bbguild core's character_sync_interface for WoW, delegating
 * all actual sync orchestration to wow_api::sync_character() (#362).
 *
 */

namespace avathar\bbguildwow\sync;

use avathar\bbguild\model\games\character_sync_interface;
use avathar\bbguild\model\player\main_character_resolver;
use avathar\bbguildwow\game\wow_api;
use avathar\bbguildwow\game\wow_provider;

/**
 * Class character_sync_handler
 *
 * @package avathar\bbguildwow\sync
 */
class character_sync_handler implements character_sync_interface
{
	/** Avatar driver name a linked user's avatar is set to (#369). */
	const AVATAR_DRIVER_NAME = 'avatar.driver.bbguildwow_character';

	/** @var wow_api */
	private $wow_api;

	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	/** @var \FastImageSize\FastImageSize */
	private $imagesize;

	/** @var string */
	private $bb_players_table;

	/** @var main_character_resolver|null Null on bbGuild < 2.2.0 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param wow_api                           $wow_api
	 * @param \phpbb\db\driver\driver_interface $db
	 * @param \FastImageSize\FastImageSize      $imagesize
	 * @param string                            $bb_players_table
	 * @param main_character_resolver|null      $resolver Absent on bbGuild < 2.2.0
	 */
	public function __construct(wow_api $wow_api, \phpbb\db\driver\driver_interface $db, \FastImageSize\FastImageSize $imagesize, string $bb_players_table, ?main_character_resolver $resolver = null)
	{
		$this->wow_api = $wow_api;
		$this->db = $db;
		$this->imagesize = $imagesize;
		$this->bb_players_table = $bb_players_table;
		$this->resolver = $resolver;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_game_id(): string
	{
		return 'wow';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_supported_game_ids(): array
	{
		return array_map(
			[wow_provider::class, 'game_id_for_edition'],
			array_keys(wow_provider::EDITION_LEVEL_CAP)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function sync_character(array $player_row): bool
	{
		$success = $this->wow_api->sync_character($player_row);

		$phpbb_user_id = (int) ($player_row['phpbb_user_id'] ?? 0);
		if ($success && $phpbb_user_id > 0)
		{
			if ($this->resolver === null)
			{
				// bbGuild < 2.2.0 has no main character: as in #369, any
				// synced character fills an empty avatar, nothing else.
				$this->apply_avatar((int) $player_row['player_id'], $phpbb_user_id, false);
			}
			else
			{
				// Only the member's main character sets the avatar (#368).
				$main = $this->resolver->resolve(array($phpbb_user_id));
				if (isset($main[$phpbb_user_id]) && (int) $main[$phpbb_user_id]['player_id'] === (int) $player_row['player_id'])
				{
					$this->apply_avatar((int) $player_row['player_id'], $phpbb_user_id);
				}
			}
		}

		return $success;
	}

	/**
	 * Sets the linked forum user's avatar to the character's stored
	 * render (or portrait), unless they have an avatar of their own: only
	 * an empty avatar or the bbguildwow character avatar is replaced
	 * (#369, #368). Uses the URL stored by the sync, no Battle.net call.
	 *
	 * Only WoW characters are used (the main character may be of another game).
	 *
	 * @param int  $player_id
	 * @param int  $phpbb_user_id
	 * @param bool $replace_own   Also replace a previous character avatar (false: only fill an empty avatar)
	 */
	public function apply_avatar(int $player_id, int $phpbb_user_id, bool $replace_own = true): void
	{
		$sql = 'SELECT game_id, player_render_url, player_portrait_url FROM ' . $this->bb_players_table .
			' WHERE player_id = ' . $player_id;
		$result = $this->db->sql_query($sql);
		$player_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$player_row || !wow_provider::is_wow_game($player_row['game_id'] ?? ''))
		{
			return;
		}

		$image_url = $this->usable_image_url($player_row['player_portrait_url']);
		if ($image_url === '')
		{
			$image_url = $this->usable_image_url($player_row['player_render_url']);
		}

		if ($image_url === '')
		{
			return;
		}

		$sql = 'SELECT user_avatar, user_avatar_type FROM ' . USERS_TABLE .
			' WHERE user_id = ' . $phpbb_user_id;
		$result = $this->db->sql_query($sql);
		$user_row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$user_row)
		{
			return;
		}

		$has_avatar = $user_row['user_avatar_type'] !== '';
		$is_ours = $user_row['user_avatar_type'] === self::AVATAR_DRIVER_NAME;

		// replace_own=false (claim): only set when user has no avatar at all.
		// replace_own=true  (main changed): replace any existing avatar.
		if ($has_avatar && !$replace_own && !$is_ours)
		{
			return;
		}

		if ($is_ours && (string) $user_row['user_avatar'] === $image_url)
		{
			return;
		}

		$dimensions = $this->imagesize->getImageSize($image_url);
		if (!is_array($dimensions) || empty($dimensions['width']) || empty($dimensions['height']))
		{
			$dimensions = $this->fallback_dimensions($image_url);
			if ($dimensions === null)
			{
				return;
			}
		}

		$data = array(
			'user_avatar_type'   => self::AVATAR_DRIVER_NAME,
			'user_avatar'        => $image_url,
			'user_avatar_width'  => (int) $dimensions['width'],
			'user_avatar_height' => (int) $dimensions['height'],
		);

		$sql = 'UPDATE ' . USERS_TABLE . ' SET ' . $this->db->sql_build_array('UPDATE', $data) .
			' WHERE user_id = ' . $phpbb_user_id;
		$this->db->sql_query($sql);
	}

	/**
	 * Fallback dimensions when FastImageSize cannot read the image (#60).
	 * Covers local files (from sync download) and Battle.net CDN URLs
	 * whose tokens may have expired.
	 *
	 * @param string $url
	 * @return array|null ['width' => int, 'height' => int] or null
	 */
	private function fallback_dimensions(string $url): ?array
	{
		// Local render: files/bbguildwow/renders/<id>.jpg — standard Battle.net inset render
		if (strpos($url, 'bbguildwow/renders/') !== false)
		{
			return ['width' => 563, 'height' => 840];
		}

		// Local portrait: files/bbguildwow/portraits/<id>.jpg
		if (strpos($url, 'bbguildwow/portraits/') !== false)
		{
			return ['width' => 168, 'height' => 168];
		}

		// Battle.net CDN render URL (expired token, still a known size)
		if (strpos($url, 'render.worldofwarcraft.com') !== false || strpos($url, 'render-') !== false)
		{
			if (strpos($url, 'inset') !== false || strpos($url, 'main') !== false)
			{
				return ['width' => 563, 'height' => 840];
			}
			return ['width' => 168, 'height' => 168];
		}

		return null;
	}

	/**
	 * @param mixed $url
	 * @return string The URL if it looks like a real image URL, else ''.
	 */
	private function usable_image_url($url): string
	{
		$url = (string) $url;

		return ($url !== '' && $url !== 'N/A') ? $url : '';
	}
}
