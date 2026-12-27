<?php
/**
 * bbguildwow language file [German]
 *
 * @package   phpBB Extension - bbguildwow
 * @copyright 2009 bbguild
 * @license   http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
 */

if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = array();
}

$lang = array_merge(
	$lang, array(
	'WOWAPIKEY' => 'Client-ID',
	'WOWAPIKEY_EXPLAIN' => 'Erstelle einen API-Client auf <a href="https://develop.battle.net/access/clients">develop.battle.net/access/clients</a> um deine Client-ID zu erhalten.',
	'WOWPRIVKEY' => 'Client-Secret',
	'WOWPRIVKEY_EXPLAIN' => 'Das Client-Secret deines Battle.net API-Clients. Erforderlich für den API-Zugriff.',
	'WOWAPILOCALE' => 'Locale',
	'WOWAPILOCALE_EXPLAIN' => 'Wähle: en_GB, en_US, de_DE, es_ES, fr_FR, it_IT, pt_PT, pt_BR oder ru_RU',
	'WOWAPI_KEY_MISSING' => 'Bitte erstelle einen API-Client auf <a href="https://develop.battle.net/access/clients">develop.battle.net</a> und gib deine Client-ID und dein Client-Secret ein.',
	'WOWAPI_TOKEN_FAILED' => 'OAuth-Zugriffstoken von Battle.net konnte nicht abgerufen werden. Bitte überprüfe Client-ID und Client-Secret.',
	'WOWAPI_METH_NOTALLOWED' => 'Methode nicht erlaubt.',
	'WOWAPI_REGION_NOTALLOWED' => 'Region nicht erlaubt.',
	'WOWAPI_API_NOTIMPLEMENTED' => 'API nicht erlaubt.',
	'WOWAPI_NO_REALMS' => 'Es wurde kein Realm eingetragen.',
	'WOWAPI_NO_GUILD' => 'Es wurde kein Gildenname eingetragen.',
	'WOWAPI_INVALID_FIELD' => 'Ungültige Feldanfrage: %s',
	'WOWAPI_NO_CHARACTER' => 'Es wurde kein Charaktername eingetragen.',
	'CHARACTERAPICALL' => 'Charaktere vom Armory aktualisieren',
	'CALL_BATTLENET_CHAR_API' => 'Anruf Battle.net Character API für 50 am ältesten bearbeitete WoW Characters. Deaktivierung folgt, wenn der Charakter über 180 Tage nicht aktualisiert wurde im Armory.',
	'ARM_SHOWACH' => 'Erfolgspunkte anzeigen',
	'ARM_SHOWACH_EXPLAIN' => 'Erfolgspunkttotale in der Gildenliste anzeigen.',
	'ARM_ACHIEV_HIDE_EMPTY' => 'Leere Erfolgskategorien ausblenden',
	'ARM_ACHIEV_HIDE_EMPTY_EXPLAIN' => 'Erfolgskategorien ohne Fortschritt im Portal ausblenden. Benutzer können dies im Frontend umschalten.',

	// Portal module names
	'BBGUILD_PORTAL_ACHIEVEMENTS' => 'Erfolge',
	'BBGUILD_PORTAL_GUILD_NEWS'   => 'Gildenneuigkeiten',

	// Achievements module
	'ACHIEV_PROGRESS_OVERVIEW' => 'Fortschrittsübersicht',
	'ACHIEV_TOTAL_COMPLETED'   => 'Gesamt abgeschlossen',
	'ACHIEV_RECENTLY_EARNED'   => 'Kürzlich verdient',
	'ACHIEV_POINTS_TOTAL'      => 'Erfolgspunkte',
	'ACHIEV_COMPLETED_LABEL'   => 'Erfolge abgeschlossen',

	// Achievement browser
	'ACHIEV_BACK'              => 'Erfolge',
	'ACHIEV_NO_CATEGORIES'     => 'Noch keine Erfolgskategorien synchronisiert. Kategorien im ACP synchronisieren.',
	'ACHIEV_NOT_COMPLETED'     => 'Nicht abgeschlossen',
	'ACHIEV_CRITERIA'          => 'Kriterien',
	'ACHIEV_FEATS_OF_STRENGTH' => 'Heldentaten',
	'ACHIEV_SYNC_CATEGORIES'   => 'Kategorien synchronisieren',
	'ACHIEV_SHOW_EMPTY'        => 'Alle Kategorien anzeigen',
	'ACHIEV_HIDE_EMPTY'        => 'Leere Kategorien ausblenden',
	'WOW_SYNC_PORTRAITS'       => 'Sync Portraits',
	'WOW_SYNC_PORTRAITS_EXPLAIN' => 'Fetch character portraits from the Battle.net Character Media API. Processes ~20 characters per click.',
	'WOW_SYNC_PROGRESS'        => 'Sync Progress',
	'WOW_PHASE_ROSTER'         => 'Roster',
	'WOW_PHASE_SPECS'          => 'Specializations',
	'WOW_PHASE_PORTRAITS'      => 'Portraits',
	'WOW_PHASE_CATEGORIES'     => 'Achievement Categories',
	'WOW_PHASE_ACHIEVEMENTS'   => 'Achievements',
	'WOW_GUILD_SYNC_EXPLAIN'   => 'Syncs guild data from the Battle.net API in 3 phases:<br />'
		. '1. <strong>Roster</strong> — Guild roster (<code>/data/wow/guild/{realm}/{name}/roster</code>)<br />'
		. '2. <strong>Specializations</strong> — per character (<code>/profile/wow/character/{realm}/{name}/specializations</code>)<br />'
		. '3. <strong>Portraits</strong> — per character (<code>/profile/wow/character/{realm}/{name}/character-media</code>)<br />'
		. 'Large guilds may take a few minutes.',
	'WOW_SYNC_ACHIEVEMENTS_LABEL'   => 'Sync Achievements',
	'WOW_SYNC_ACHIEVEMENTS_EXPLAIN' => 'Syncs achievement data from the Battle.net API in 2 phases:<br />'
		. '1. <strong>Achievement Categories</strong> — Category index + per-category detail (<code>/data/wow/achievement-category/index</code>)<br />'
		. '2. <strong>Achievements</strong> — Guild achievements + per-achievement detail (<code>/data/wow/guild/{realm}/{name}/achievements</code>)<br />'
		. 'Detail fetching is time-limited per batch.',

	// Game edition (Classic support)
	'WOW_EDITION'              => 'Spielversion',
	'WOW_EDITION_EXPLAIN'      => 'Wähle die WoW-Version für diese Gilde. Dies bestimmt den API-Namespace für den Datenabruf.',
	'WOW_EDITION_RETAIL'       => 'Retail',
	'WOW_EDITION_CLASSIC_ERA'  => 'Classic Era',
	'WOW_EDITION_CLASSIC_PROG' => 'Classic (Progression)',
	'WOW_EDITION_CLASSIC_ANN'  => 'Classic (Jubiläum)',
	'WOW_EDITION_FOREVER'      => 'Forever',
	'WOW_RULESET'              => 'Regelwerk',

	// is_enableable() error messages
	'BBGUILDWOW_PHP_VERSION_FAIL'		=> 'Diese Erweiterung benötigt PHP %1$s oder höher. Du verwendest PHP %2$s.',
	'BBGUILDWOW_PHPBB_VERSION_FAIL'		=> 'Diese Erweiterung benötigt phpBB %1$s oder höher. Du verwendest phpBB %2$s.',
	'BBGUILDWOW_REQUIRES_BBGUILD'		=> 'Diese Erweiterung benötigt die bbGuild-Kernerweiterung (avathar/bbguild), die zuerst aktiviert sein muss.',
	'BBGUILDWOW_REQUIRES_BBGUILD_VERSION'	=> 'Diese Erweiterung benötigt die bbGuild-Kernerweiterung (avathar/bbguild) Version %1$s oder neuer. Installierte Version: %2$s.',

	// controller/character_card_controller.php (#368)
	'WOW_CARD_ITEM_LEVEL'   => 'Gegenstandsstufe',
	'WOW_CARD_ACHIEVEMENTS' => 'Erfolge',
	'WOW_CARD_LEVEL'        => 'Stufe',
	'WOW_CARD_PROFILE'      => 'Charakterseite',
	'WOW_CARD_ARMORY'       => 'Arsenal',
));
