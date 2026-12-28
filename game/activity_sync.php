<?php
/**
 * Guild activity feed sync.
 *
 * Fetches guild activity from the Battle.net API and stores new entries
 * in bb_news, deduplicating by a structural hash. Extracted from
 * wow_api (#67).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\game;

class activity_sync
{
	/** @var \phpbb\db\driver\driver_interface */
	private $db;

	public function __construct(\phpbb\db\driver\driver_interface $db)
	{
		$this->db = $db;
	}

	/**
	 * Sync a guild's fetched activity feed into bb_news, skipping entries
	 * already recorded (by news_source_key).
	 *
	 * @param int    $guild_id
	 * @param array  $activities  Raw entries from the response['activities'] array.
	 * @param string $news_table  Fully-qualified bb_news table name.
	 * @return array ['inserted' => int, 'skipped' => int, 'total' => int]
	 */
	public function sync_guild_activity(int $guild_id, array $activities, string $news_table): array
	{
		$existing_keys = $this->get_existing_activity_keys($guild_id, $news_table);

		$inserted = 0;
		$skipped = 0;

		foreach ($activities as $activity)
		{
			$key = $this->build_activity_source_key($guild_id, $activity);

			if (isset($existing_keys[$key]))
			{
				$skipped++;
				continue;
			}

			$this->insert_activity_news($guild_id, $news_table, $activity, $key);
			$existing_keys[$key] = true;
			$inserted++;
		}

		return array('inserted' => $inserted, 'skipped' => $skipped, 'total' => count($activities));
	}

	/**
	 * @param int    $guild_id
	 * @param string $news_table
	 * @return array Set (news_source_key => true) of already-recorded keys.
	 */
	private function get_existing_activity_keys(int $guild_id, string $news_table): array
	{
		$sql = 'SELECT news_source_key FROM ' . $news_table .
			' WHERE guild_id = ' . $guild_id . " AND news_source = 'api'";
		$result = $this->db->sql_query($sql);

		$keys = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$keys[$row['news_source_key']] = true;
		}
		$this->db->sql_freeresult($result);

		return $keys;
	}

	/**
	 * @param int   $guild_id
	 * @param array $activity
	 * @return string
	 */
	private function build_activity_source_key(int $guild_id, array $activity): string
	{
		$timestamp = isset($activity['timestamp']) ? (string) $activity['timestamp'] : '';
		$type = isset($activity['activity']['type']) ? (string) $activity['activity']['type'] : 'unknown';

		return 'wow_activity_' . $guild_id . '_' . $timestamp . '_' . $type . '_' . md5(json_encode($activity));
	}

	/**
	 * @param int    $guild_id
	 * @param string $news_table
	 * @param array  $activity
	 * @param string $source_key
	 */
	private function insert_activity_news(int $guild_id, string $news_table, array $activity, string $source_key): void
	{
		$headline = $this->describe_activity_headline($activity);
		$timestamp = isset($activity['timestamp']) ? (int) ((int) $activity['timestamp'] / 1000) : time();

		$data = array(
			'guild_id'        => $guild_id,
			'news_headline'   => $headline,
			'news_message'    => $headline,
			'news_date'       => $timestamp,
			'user_id'         => 0,
			'bbcode_bitfield' => '',
			'bbcode_uid'      => '',
			'bbcode_options'  => 0,
			'news_source'     => 'api',
			'news_source_key' => $source_key,
		);

		$sql = 'INSERT INTO ' . $news_table . ' ' . $this->db->sql_build_array('INSERT', $data);
		$this->db->sql_query($sql);
	}

	/**
	 * @param array $activity
	 * @return string
	 */
	private function describe_activity_headline(array $activity): string
	{
		$type = isset($activity['activity']['type']) ? (string) $activity['activity']['type'] : 'activity';
		$label = ucwords(strtolower(str_replace('_', ' ', $type)));

		$character = isset($activity['character']['name']) ? (string) $activity['character']['name'] : '';

		return $character !== '' ? $character . ' — ' . $label : $label;
	}
}
