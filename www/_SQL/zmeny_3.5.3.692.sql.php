<?
// zmeny pro verzi 3.5.3.692 - filtr typu akce a vychozi push pro notifikace

$version_upd = '3.5.3.692';

//#############################################################################

require_once ('prepare.inc.php');

//#############################################################################
// SQL dotazy pro zmenu db. na novejsi verzi
//#############################################################################

$sql[0] = "ALTER TABLE `".TBL_MAILINFO."`
    ADD `typ0` INT UNSIGNED NOT NULL DEFAULT 63,
    ADD `push_defaults` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0";
$sql[1] = "UPDATE `".TBL_MAILINFO."` SET `type` = 31 WHERE `active_tf` = 0";

//#############################################################################

require_once ('action.inc.php');
?>
