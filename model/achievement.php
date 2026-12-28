<?php
/**
 * Achievement entity — pure data object (properties + getters/setters).
 *
 * Repository queries and Battle.net sync logic live in
 * game/achievement_repository.php and game/achievement_sync.php (#66).
 *
 * @package   bbguildwow
 * @copyright 2018 avathar.be
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

namespace avathar\bbguildwow\model;

class achievement
{
	/** @var int */
	public $id;

	/** @var string */
	public $game_id;

	/** @var string */
	protected $title;

	/** @var int */
	protected $points;

	/** @var string */
	protected $description;

	/** @var string */
	protected $icon;

	/** @var int */
	protected $factionId;

	/** @var string */
	protected $guild_id;

	/** @var string */
	protected $player_id;

	/** @var string */
	protected $reward;

	/** @var array */
	protected $criteria;

	/** @var array */
	protected $rewardItems;

	/** @var double */
	protected $achievements_completed;

	/**
	 * @return int
	 */
	public function getId()
	{
		return $this->id;
	}

	/**
	 * @param int $id
	 * @return achievement
	 */
	public function setId($id)
	{
		$this->id = $id;
		return $this;
	}

	/**
	 * @return string
	 */
	public function getGameId()
	{
		return $this->game_id;
	}

	/**
	 * @param string $game_id
	 * @return achievement
	 */
	public function setGameId($game_id)
	{
		$this->game_id = $game_id;
		return $this;
	}

	/**
	 * @return string
	 */
	public function getTitle()
	{
		return $this->title;
	}

	/**
	 * @param string $title
	 * @return achievement
	 */
	public function setTitle($title)
	{
		$this->title = $title;
		return $this;
	}

	/**
	 * @return int
	 */
	public function getPoints()
	{
		return $this->points;
	}

	/**
	 * @param int $points
	 * @return achievement
	 */
	public function setPoints($points)
	{
		$this->points = $points;
		return $this;
	}

	/**
	 * @return string
	 */
	public function getDescription()
	{
		return $this->description;
	}

	/**
	 * @param string $description
	 * @return achievement
	 */
	public function setDescription($description)
	{
		$this->description = $description;
		return $this;
	}

	/**
	 * @return string
	 */
	public function getIcon()
	{
		return $this->icon;
	}

	/**
	 * @param string $icon
	 * @return achievement
	 */
	public function setIcon($icon)
	{
		$this->icon = $icon;
		return $this;
	}

	/**
	 * @return int
	 */
	public function getFactionId()
	{
		return $this->factionId;
	}

	/**
	 * @param int $factionId
	 * @return achievement
	 */
	public function setFactionId($factionId)
	{
		$this->factionId = $factionId;
		return $this;
	}

	/**
	 * @return string
	 */
	public function getGuildId()
	{
		return $this->guild_id;
	}

	/**
	 * @param string $guild_id
	 */
	public function setGuildId($guild_id)
	{
		$this->guild_id = $guild_id;
	}

	/**
	 * @return string
	 */
	public function getPlayerId()
	{
		return $this->player_id;
	}

	/**
	 * @param string $player_id
	 */
	public function setPlayerId($player_id)
	{
		$this->player_id = $player_id;
	}

	/**
	 * @return string
	 */
	public function getReward()
	{
		return $this->reward;
	}

	/**
	 * @param string $reward
	 */
	public function setReward($reward)
	{
		$this->reward = $reward;
	}

	/**
	 * @return array
	 */
	public function getRewardItems()
	{
		return $this->rewardItems;
	}

	/**
	 * @param array $rewardItems
	 * @return achievement
	 */
	public function setRewardItems($rewardItems)
	{
		$this->rewardItems = $rewardItems;
		return $this;
	}

	/**
	 * @return array
	 */
	public function getCriteria()
	{
		return $this->criteria;
	}

	/**
	 * @param array $criteria
	 * @return achievement
	 */
	public function setCriteria($criteria)
	{
		$this->criteria = $criteria;
		return $this;
	}

	/**
	 * @return double
	 */
	public function getAchievementsCompleted()
	{
		return $this->achievements_completed;
	}

	/**
	 * @param double $achievements_completed
	 */
	public function setAchievementsCompleted($achievements_completed)
	{
		$this->achievements_completed = $achievements_completed;
	}

	/**
	 * Populate entity fields from a database row.
	 *
	 * @param array $row
	 * @return achievement
	 */
	public function from_row(array $row): achievement
	{
		$this->id          = isset($row['achievement_id']) ? (int) $row['achievement_id'] : (isset($row['id']) ? (int) $row['id'] : 0);
		$this->game_id     = $row['game_id'] ?? '';
		$this->title       = $row['title'] ?? '';
		$this->points      = isset($row['points']) ? (int) $row['points'] : 0;
		$this->description = $row['description'] ?? '';
		$this->icon        = $row['icon'] ?? '';
		$this->factionId   = isset($row['factionid']) ? (int) $row['factionid'] : 2;
		$this->reward      = $row['reward'] ?? '';
		$this->guild_id    = $row['guild_id'] ?? '';
		$this->player_id   = $row['player_id'] ?? '';
		if (isset($row['achievements_completed']))
		{
			$this->achievements_completed = $row['achievements_completed'];
		}
		if (isset($row['criteria_id']))
		{
			$this->criteria = array(
				'criteria_id'          => $row['criteria_id'],
				'criteriadescription'  => $row['criteriadescription'] ?? '',
				'criteriaorder'        => $row['criteriaorder'] ?? '',
				'criteriamax'          => $row['criteriamax'] ?? '',
			);
		}
		if (isset($row['rewards_item_id']))
		{
			$this->rewardItems = array(
				'rewards_item_id'      => $row['rewards_item_id'],
				'rewardsdescription'   => $row['rewardsdescription'] ?? '',
				'itemlevel'            => $row['itemlevel'] ?? '',
				'quality'              => $row['quality'] ?? '',
			);
		}
		return $this;
	}
}
