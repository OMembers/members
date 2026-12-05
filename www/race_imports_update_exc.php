<?php
define("__HIDE_TEST__", "_KeAr_PHP_WEB_");

@extract($_REQUEST, EXTR_SKIP);

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ("./common_race.inc.php");
require_once ("./url.inc.php");
require_once ("./ctable.inc.php");
require_once ("./connectors.php");
require_once ("./lib/oris_sync.inc.php");
require_once ("./lib/race_store.inc.php");

if (!IsLoggedRegistrator())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

$connector = ConnectorFactory::create();

if ($connector === null )
{
	echo('Chyba v nastavení, nenalezen žádny connector, kontaktuje administrátora.<br>');
	exit;
}

db_Connect();

$race_ids = [];
if (isset($_POST['race_ids']) && is_array($_POST['race_ids'])) {
	foreach ($_POST['race_ids'] as $race_id) {
		$race_id = (int)$race_id;
		if ($race_id > 0) {
			$race_ids[$race_id] = $race_id;
		}
	}
}

require_once ("./header.inc.php");

DrawPageTitle('Aktualizace závodů ze systému '.$connector->getSystemName());

?>
<TABLE width="100%" cellpadding="0" cellspacing="0" border="0">
<TR>
<TD width="2%"></TD>
<TD width="90%" ALIGN=left>
<CENTER>
<?php

$data_tbl = new html_table_mc();
$col = 0;
$data_tbl->set_header_col($col++,'ORIS ID',ALIGN_CENTER,0);
$data_tbl->set_header_col($col++,'Datum',ALIGN_CENTER,0);
$data_tbl->set_header_col($col++,'Název',ALIGN_LEFT);
$data_tbl->set_header_col_with_help($col++,'Poř.',ALIGN_CENTER,"Pořadatel");
$data_tbl->set_header_col($col++,'Stav',ALIGN_LEFT);
$data_tbl->set_header_col($col++,'Poznámka',ALIGN_LEFT);
$data_tbl->set_header_col($col++,'Možnosti',ALIGN_CENTER);

echo $data_tbl->get_css()."\n";
echo $data_tbl->get_header()."\n";
echo $data_tbl->get_header_row()."\n";

$updated_count = 0;
$unchanged_count = 0;
$error_count = 0;

if (empty($race_ids)) {
	$error_count++;
	echo $data_tbl->get_new_row_arr([ '-', '-', '-', '-', 'Chyba', 'Nebyl vybrán žádný závod.', ''])."\n";
}
else {
	foreach ($race_ids as $race_id) {
		$raceRow = fetchRaceRow($race_id);

		if ($raceRow === false) {
			$error_count++;
			echo $data_tbl->get_new_row_arr([ '-', '-', '-', '-', 'Chyba', 'Závod nebyl v databázi nalezen.', ''])."\n";
			continue;
		}

		if (empty($raceRow['ext_id'])) {
			$error_count++;
			echo $data_tbl->get_new_row_arr([ '-', Date2String($raceRow['datum']), $raceRow['nazev'], $raceRow['oddil'], 'Chyba', 'Závod nemá uložené ORIS ID.'])."\n";
			continue;
		}

		$raceInfo = $connector->getRaceInfo($raceRow['ext_id']);
		if ($raceInfo === null) {
			$error_count++;
			echo $data_tbl->get_new_row_arr ([$raceRow['ext_id'], Date2String($raceRow['datum']), $raceRow['nazev'], $raceRow['oddil'], 'Chyba', 'Nepodařilo se načíst data z ORISu.'])."\n";
			continue;
		}

		$update = createRaceUpdateMap($raceInfo, $raceRow, $g_racetype);
		$changedUpdates = getChangedUpdates($raceRow, $update);

		if (empty($changedUpdates)) {
			$unchanged_count++;
			echo $data_tbl->get_new_row_arr([ $raceRow['ext_id'], Date2String($raceRow['datum']), $raceRow['nazev'], $raceRow['oddil'], 'Beze změny', 'Data už odpovídají ORISu.',
			  '<A HREF="javascript:open_win(\'./race_edit.php?id='.$raceRow['id'].'&refresh_parent=0\',\'\')">Edit</A>'])."\n";
			continue;
		}

		if (!executeRaceUpdate((int)$raceRow['id'], $changedUpdates)) {
			$error_count++;
			echo $data_tbl->get_new_row_arr([$raceRow['ext_id'], Date2String($raceRow['datum']), $raceRow['nazev'], $raceRow['oddil'], 'Chyba', 'Nepodařilo se uložit změny do databáze.',
			  '<A HREF="javascript:open_win(\'./race_edit.php?id='.$raceRow['id'].'&refresh_parent=0\',\'\')">Edit</A>'])."\n";

			continue;
		}

		$syncNote = '';
		if (array_key_exists('entry_start', $changedUpdates)) {
			$newEntryStart = $changedUpdates['entry_start'];
			$entryStartOpen = empty($newEntryStart) || OrisLocalTimestamp($newEntryStart) <= time();
			if ($entryStartOpen) {
				$flush = FlushPendingOrisEntries((int)$race_id);
				if ($flush['ok'] > 0 || $flush['failed'] > 0) {
					$syncNote = '; sync přihlášek: ' . $flush['ok'] . ' OK' . ($flush['failed'] > 0 ? ', ' . $flush['failed'] . ' chyb' : '');
				}
			}
		}

		$updated_count++;
		echo $data_tbl->get_new_row_arr([ $raceRow['ext_id'], Date2String($raceRow['datum']), $raceRow['nazev'], $raceRow['oddil'], 'Aktualizováno', implode(', ', getChangedLabels($changedUpdates)) . $syncNote,
			  '<A HREF="javascript:open_win(\'./race_edit.php?id='.$raceRow['id'].'&refresh_parent=0\',\'\')">Edit</A>'])."\n";
	}
}

echo $data_tbl->get_footer()."\n";

?>
<BR>
Aktualizováno: <?php echo $updated_count; ?><BR>
Beze změny: <?php echo $unchanged_count; ?><BR>
Chyba: <?php echo $error_count; ?><BR>
<BR><hr><BR>
<A HREF="./race_imports_update.php">Zpět na výběr závodů</A><BR>
<BR><hr><BR>
</CENTER>
</TD>
<TD width="2%"></TD>
</TR>
<TR><TD COLSPAN=4 ALIGN=CENTER>
<!-- Footer Begin -->
<?require_once ("footer.inc.php");?>
<!-- Footer End -->
</TD></TR>
</TABLE>

<?
HTML_Footer();
?>
