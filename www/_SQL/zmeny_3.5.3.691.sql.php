<?
// zmeny pro verzi 3.5.3.691 - osobni filtr "Moje zavody" (kraje, zebricek B, skryte typy)

$version_upd = '3.5.3.691';

//#############################################################################

require_once ('prepare.inc.php');

//#############################################################################
//	SQL dotazy pro zmenu db. na novejsi verzi
//#############################################################################

# *** osobni filtr zavodu clena
$sql[0] = "CREATE TABLE IF NOT EXISTS `".TBL_RACE_FILTER."` (
  `id_user` int(10) UNSIGNED NOT NULL,
  `regions` varchar(255) NOT NULL DEFAULT '',
  `zb` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `hide_mask` int(10) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_user`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='osobni filtr zavodu'";

//#############################################################################

require_once ('action.inc.php');
?>
