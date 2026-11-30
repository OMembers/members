<?
// zmeny pro verzi 3.5.3.680 - auta na akci (doprava typ 4), nastaveni aplikace

$version_upd = '3.5.3.680';

//#############################################################################

require_once ('prepare.inc.php');

//#############################################################################
//	SQL dotazy pro zmenu db. na novejsi verzi
//#############################################################################

# *** auta nabizena na akci
$sql[0] = "CREATE TABLE `".TBL_RACE_CARS."` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_zavod` int(10) UNSIGNED NOT NULL,
  `id_driver` smallint(5) UNSIGNED DEFAULT NULL,
  `driver_name` varchar(100) DEFAULT NULL,
  `seats` tinyint(3) UNSIGNED NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `km` int(11) DEFAULT NULL,
  `depart_place` varchar(100) DEFAULT NULL,
  `depart_time` int(11) DEFAULT NULL,
  `id_created_by` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `id_zavod` (`id_zavod`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='auta na akci';";

# *** lide jedouci v autech
$sql[1] = "CREATE TABLE `".TBL_RACE_CAR_PEOPLE."` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `id_car` int(10) UNSIGNED NOT NULL,
  `id_user` smallint(5) UNSIGNED DEFAULT NULL,
  `name` varchar(100) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `id_added_by` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `id_car` (`id_car`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='lide v autech na akci';";

# *** obecne nastaveni aplikace (klic/hodnota) + vychozi sazba za km
$sql[2] = "CREATE TABLE `".TBL_SETTINGS."` (
  `name` varchar(64) NOT NULL,
  `value` varchar(255) NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_czech_ci COMMENT='nastaveni aplikace';";
$sql[3] = "INSERT INTO `".TBL_SETTINGS."` (`name`, `value`) VALUES ('fin_km_rate', '4')";

# *** zavod: sazba Kc/km pro dopravu vlastnimi auty (km jsou u jednotlivych aut)
$sql[4] = "ALTER TABLE `".TBL_RACE."` ADD COLUMN `doprava_sazba` INT NULL DEFAULT NULL";

//#############################################################################

require_once ('action.inc.php');
?>
