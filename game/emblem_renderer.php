<?php
/**
 * Guild emblem/crest renderer.
 *
 * Composites Battle.net crest assets (emblem, border, ring, background)
 * into a guild emblem PNG via GD. Extracted from wow_api (#67).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

class emblem_renderer
{
	/** @var \phpbb\filesystem\filesystem */
	private $filesystem;

	public function __construct(\phpbb\filesystem\filesystem $filesystem)
	{
		$this->filesystem = $filesystem;
	}

	/**
	 * Create a WoW Guild emblem image from Battle.net crest data.
	 *
	 * @param array  $crest      Crest data from guild profile
	 * @param int    $faction    Guild faction (1=Alliance, 2=Horde)
	 * @param string $guild_name Guild name
	 * @param string $realm      Realm name
	 * @param string $region     Region code
	 * @param int    $width      Output image width
	 * @return string Path to generated emblem image, or empty string
	 */
	public function create_emblem(array $crest, int $faction, string $guild_name, string $realm, string $region, int $width = 175): string
	{
		if (!isset($crest['emblem']['id']) || !isset($crest['border']['id']))
		{
			return '';
		}

		global $phpbb_root_path, $phpbb_container;
		$wow_ext_path = $phpbb_container->get('ext.manager')->get_extension_path('avathar/bbguildwow', true);

		$upload_path = $phpbb_container->get('config')['upload_path'];
		$emblem_rel = $upload_path . '/bbguildwow/emblems/';
		$emblem_dir = $phpbb_root_path . $emblem_rel;
		$this->ensure_dir($emblem_dir);

		$safe_name = str_replace(' ', '_', $guild_name);
		$filename = $region . '_' . $realm . '_' . $safe_name . '.png';
		$imgfile = $emblem_dir . $filename;

		// Return cached image if fresh (< 24h)
		if ($this->filesystem->exists($imgfile) && (filemtime($imgfile) + 86400) > time())
		{
			$existing = @imagecreatefrompng($imgfile);
			if ($existing !== false && imagesx($existing) == $width)
			{
				imagedestroy($existing);
				return $emblem_rel . $filename;
			}
			if ($existing !== false)
			{
				imagedestroy($existing);
			}
		}

		$emblem_id = (int) $crest['emblem']['id'];
		$border_id = (int) $crest['border']['id'];

		// Load emblem PNG: try local file first, then fetch from API
		$emblem = $this->load_crest_asset($wow_ext_path, 'emblems', 'emblem', $emblem_id, $region);
		if ($emblem === false)
		{
			return '';
		}

		// Load border PNG
		$border = $this->load_crest_asset($wow_ext_path, 'borders', 'border', $border_id, $region);
		if ($border === false)
		{
			imagedestroy($emblem);
			return '';
		}

		// Extract RGBA colors
		$emblem_rgba = $crest['emblem']['color']['rgba'] ?? array('r' => 255, 'g' => 255, 'b' => 255, 'a' => 1);
		$border_rgba = $crest['border']['color']['rgba'] ?? array('r' => 255, 'g' => 255, 'b' => 255, 'a' => 1);
		$bg_rgba = $crest['background']['color']['rgba'] ?? array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1);

		// Apply color overlay to emblem
		$emblem_size = array(imagesx($emblem), imagesy($emblem));
		imagelayereffect($emblem, IMG_EFFECT_OVERLAY);
		imagefilledrectangle($emblem, 0, 0, $emblem_size[0], $emblem_size[1],
			imagecolorallocatealpha($emblem, $emblem_rgba['r'], $emblem_rgba['g'], $emblem_rgba['b'], 0));

		// Apply color overlay to border
		$border_size = array(imagesx($border), imagesy($border));
		imagelayereffect($border, IMG_EFFECT_OVERLAY);
		imagefilledrectangle($border, 0, 0, $border_size[0], $border_size[1],
			imagecolorallocatealpha($border, $border_rgba['r'], $border_rgba['g'], $border_rgba['b'], 0));

		// Load static assets (ring, shadow, bg, overlay, hooks)
		$ring_name = ($faction == 1) ? 'alliance' : 'horde';
		$ringURL = $wow_ext_path . 'images/wowapi/static/ring-' . $ring_name . '.png';
		$shadowURL = $wow_ext_path . 'images/wowapi/static/shadow_00.png';
		$bgURL = $wow_ext_path . 'images/wowapi/static/bg_00.png';
		$overlayURL = $wow_ext_path . 'images/wowapi/static/overlay_00.png';
		$hooksURL = $wow_ext_path . 'images/wowapi/static/hooks.png';

		if (!$this->filesystem->exists($ringURL) || !$this->filesystem->exists($shadowURL) || !$this->filesystem->exists($bgURL))
		{
			imagedestroy($emblem);
			imagedestroy($border);
			return '';
		}

		$ring = imagecreatefrompng($ringURL);
		$ring_size = getimagesize($ringURL);
		$shadow = imagecreatefrompng($shadowURL);
		$bg = imagecreatefrompng($bgURL);
		$bg_size = getimagesize($bgURL);

		// Apply background color
		imagelayereffect($bg, IMG_EFFECT_OVERLAY);
		imagefilledrectangle($bg, 0, 0, $bg_size[0], $bg_size[1],
			imagecolorallocatealpha($bg, $bg_rgba['r'], $bg_rgba['g'], $bg_rgba['b'], 0));

		// Composite onto 215x230 canvas
		$imgOut = imagecreatetruecolor(215, 230);
		imagesavealpha($imgOut, true);
		imagealphablending($imgOut, true);
		$trans = imagecolorallocatealpha($imgOut, 0, 0, 0, 127);
		imagefill($imgOut, 0, 0, $trans);

		$x = 20;
		$y = 23;

		imagecopy($imgOut, $ring, 0, 0, 0, 0, $ring_size[0], $ring_size[1]);
		$shadow_size = getimagesize($shadowURL);
		imagecopy($imgOut, $shadow, $x, $y, 0, 0, $shadow_size[0], $shadow_size[1]);
		imagecopy($imgOut, $bg, $x, $y, 0, 0, $bg_size[0], $bg_size[1]);
		imagecopy($imgOut, $emblem, $x + 17, $y + 30, 0, 0, $emblem_size[0], $emblem_size[1]);
		imagecopy($imgOut, $border, $x + 13, $y + 15, 0, 0, $border_size[0], $border_size[1]);

		if ($this->filesystem->exists($overlayURL))
		{
			$overlay = imagecreatefrompng($overlayURL);
			$overlay_size = getimagesize($overlayURL);
			imagecopy($imgOut, $overlay, $x, $y + 2, 0, 0, $overlay_size[0], $overlay_size[1]);
			imagedestroy($overlay);
		}

		if ($this->filesystem->exists($hooksURL))
		{
			$hooks = imagecreatefrompng($hooksURL);
			$hooks_size = getimagesize($hooksURL);
			imagecopy($imgOut, $hooks, $x - 2, $y, 0, 0, $hooks_size[0], $hooks_size[1]);
			imagedestroy($hooks);
		}

		// Scale to target width
		if ($width > 1 && $width < 215)
		{
			$height = (int) (($width / 215) * 230);
			$finalimg = imagecreatetruecolor($width, $height);
			$trans = imagecolorallocatealpha($finalimg, 0, 0, 0, 127);
			imagefill($finalimg, 0, 0, $trans);
			imagesavealpha($finalimg, true);
			imagealphablending($finalimg, true);
			imagecopyresampled($finalimg, $imgOut, 0, 0, 0, 0, $width, $height, 215, 230);
			imagedestroy($imgOut);
		}
		else
		{
			$finalimg = $imgOut;
		}

		imagepng($finalimg, $imgfile);

		imagedestroy($finalimg);
		imagedestroy($emblem);
		imagedestroy($border);
		imagedestroy($ring);
		imagedestroy($shadow);
		imagedestroy($bg);

		return $emblem_rel . $filename;
	}

	/**
	 * Load a crest asset PNG (emblem or border).
	 *
	 * Tries the local file first (images/wowapi/{dir}/{type}_{id}.png),
	 * falls back to fetching the render URL from the API media endpoint
	 * and downloading the image.
	 *
	 * @param string $wow_ext_path Path to bbguildwow extension
	 * @param string $dir          Local subdirectory ('emblems' or 'borders')
	 * @param string $type         Asset type ('emblem' or 'border')
	 * @param int    $id           Asset ID
	 * @param string $region       API region
	 * @return resource|false GD image resource, or false on failure
	 */
	private function load_crest_asset(string $wow_ext_path, string $dir, string $type, int $id, string $region)
	{
		// Try local file first
		$local_path = $wow_ext_path . 'images/wowapi/' . $dir . '/' . $type . '_' . sprintf('%02d', $id) . '.png';
		if ($this->filesystem->exists($local_path))
		{
			return imagecreatefrompng($local_path);
		}

		// Fetch render URL from API media endpoint
		global $phpbb_container;
		$game = $this->get_game_from_db($phpbb_container);
		if (!$game || trim($game->getApikey()) == '')
		{
			return false;
		}

		$ext_manager = $phpbb_container->get('ext.manager');
		$ext_path = $ext_manager->get_extension_path('avathar/bbguild', true);

		$api = new \avathar\bbguildwow\api\battlenet(
			'playable-data', $region, $game->getApikey(), $game->get_apilocale(), $game->get_privkey(), $ext_path,
			$phpbb_container->get('cache'), 3600, 'retail'
		);

		$data = ($type === 'emblem')
			? $api->static_data->getEmblemMedia($id)
			: $api->static_data->getBorderMedia($id);
		unset($api);

		if (!isset($data['response']['assets'][0]['value']))
		{
			return false;
		}

		$image_url = $data['response']['assets'][0]['value'];

		// Download the image
		$curl = curl_init($image_url);
		if ($curl === false)
		{
			return false;
		}

		curl_setopt_array($curl, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_USERAGENT      => 'bbGuild/2.0 (phpBB)',
		));

		$image_data = curl_exec($curl);
		$http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		curl_close($curl);

		if ($image_data === false || $http_code !== 200)
		{
			return false;
		}

		// Save locally for future use (best-effort)
		$this->write_file($local_path, $image_data);

		$img = @imagecreatefromstring($image_data);
		return ($img !== false) ? $img : false;
	}

	/**
	 * Load WoW game record from the database to get API credentials.
	 *
	 * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
	 * @return \avathar\bbguild\model\games\game|null
	 */
	private function get_game_from_db($container)
	{
		try
		{
			$user = $container->get('user');
			$container->get('language')->add_lang('admin', 'avathar/bbguild');

			$game = new \avathar\bbguild\model\games\game(
				$container->get('dbal.conn'),
				$container->get('cache.driver'),
				$container->get('config'),
				$user,
				$container->get('ext.manager'),
				$container->getParameter('avathar.bbguild.tables.bb_classes'),
				$container->getParameter('avathar.bbguild.tables.bb_races'),
				$container->getParameter('avathar.bbguild.tables.bb_language'),
				$container->getParameter('avathar.bbguild.tables.bb_factions'),
				$container->getParameter('avathar.bbguild.tables.bb_games')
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

	private function ensure_dir(string $dir): void
	{
		if ($this->filesystem->exists($dir))
		{
			return;
		}

		try
		{
			$this->filesystem->mkdir($dir, 0755);
		}
		catch (\phpbb\filesystem\exception\filesystem_exception $e)
		{
			// best-effort
		}
	}

	private function write_file(string $path, string $content): bool
	{
		try
		{
			$this->filesystem->dump_file($path, $content);
			return true;
		}
		catch (\phpbb\filesystem\exception\filesystem_exception $e)
		{
			return false;
		}
	}
}
