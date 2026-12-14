<?php
/**
 * bbGuild WoW Extension — character-render avatar driver
 *
 * @package   avathar\bbguildwow
 * @copyright 2026 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\avatar;

/**
 * Displays a claimed WoW character's Battle.net render as the linked
 * forum user's avatar. System-managed only (set automatically by
 * character_sync_handler when the user has no avatar of their own) —
 * not offered as a manual choice in UCP, hence prepare_form() always
 * declines rather than rendering a form.
 */
class character_avatar_driver extends \phpbb\avatar\driver\driver
{
	/**
	 * {@inheritdoc}
	 */
	public function get_config_name()
	{
		return 'bbguildwow_character';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_data($row)
	{
		$root = $this->path_helper->get_web_root_path();
		$avatar = (string) $row['avatar'];

		// Route through the asset controller so the files/ .htaccess
		// deny-all rule doesn't block the image on production installs.
		if (preg_match('#bbguildwow/(portraits|renders)/(\d+)\.\w+$#', $avatar, $m))
		{
			$route = ($m[1] === 'renders') ? 'render' : 'portrait';
			$src = $root . 'app.' . $this->php_ext . '/bbguildwow/' . $route . '/' . $m[2];
		}
		else
		{
			$src = $root . $avatar;
		}

		return array(
			'src'    => $src,
			'width'  => $row['avatar_width'],
			'height' => $row['avatar_height'],
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function prepare_form($request, $template, $user, $row, &$error)
	{
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function process_form($request, $template, $user, $row, &$error)
	{
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_template_name()
	{
		return '';
	}
}
