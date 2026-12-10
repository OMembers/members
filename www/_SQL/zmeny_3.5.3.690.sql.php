<?
// zmeny pro verzi 3.5.3.690 - automaticka synchronizace zavodu z ORIS (uroven, region, verze, viditelnost)

$version_upd = '3.5.3.690';

//#############################################################################

require_once ('prepare.inc.php');

//#############################################################################
//	SQL dotazy pro zmenu db. na novejsi verzi
//#############################################################################

# *** do tabulky zavodu pridej ORIS uroven, region, verzi a priznak viditelnosti
$sql[0] = "ALTER TABLE `".TBL_RACE."` ADD COLUMN `oris_level` SMALLINT NULL DEFAULT NULL AFTER `entry_start`";
$sql[1] = "ALTER TABLE `".TBL_RACE."` ADD COLUMN `oris_region` VARCHAR(64) NULL DEFAULT NULL AFTER `oris_level`";
$sql[2] = "ALTER TABLE `".TBL_RACE."` ADD COLUMN `oris_version` VARCHAR(32) NULL DEFAULT NULL AFTER `oris_region`";
$sql[3] = "ALTER TABLE `".TBL_RACE."` ADD COLUMN `visibility` TINYINT NOT NULL DEFAULT 0 AFTER `oris_version`";
# *** existujici budouci ORIS zavody zustanou viditelne (dnesek v casovem pasmu aplikace, ne MySQL)
$today = mktime(0, 0, 0, (int)date('n'), (int)date('j'), (int)date('Y'));
$sql[4] = "UPDATE `".TBL_RACE."` SET `visibility` = 1 WHERE `ext_id` IS NOT NULL AND `ext_id` <> '' AND (`datum` >= ".(int)$today." OR `datum2` >= ".(int)$today.")";

//#############################################################################

require_once ('action.inc.php');
?>
