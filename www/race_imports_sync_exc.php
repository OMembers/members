<?php
define("__HIDE_TEST__", "_KeAr_PHP_WEB_");

require_once ("./connect.inc.php");
require_once ("./sess.inc.php");
require_once ("./common.inc.php");
require_once ("./common_race.inc.php");

if (!IsLoggedRegistrator())
{
	header("location: ".$g_baseadr."error.php?code=21");
	exit;
}

db_Connect();

require_once ("./cron_oris_sync.php");

$run_sync = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($g_oris_auto_sync);
$sync = $run_sync ? cron_oris_sync() : null;

require_once ("./header.inc.php");

DrawPageTitle('Synchronizace závodů ze systému ORIS');
?>
<TABLE width="100%" cellpadding="0" cellspacing="0" border="0">
<TR>
<TD width="2%"></TD>
<TD width="90%" ALIGN=left>
<CENTER>
<?php
if (empty($g_oris_auto_sync)) {
	echo('Automatická synchronizace závodů z ORISu je vypnutá.<BR>');
} elseif ($sync === null) {
?>
<FORM METHOD="POST" ACTION="./race_imports_sync_exc.php">
<INPUT TYPE="submit" VALUE="Synchronizovat teď">
</FORM>
<?php
} else {
	echo('Přidáno: '.(int)$sync['added'].'<BR>');
	echo('Aktualizováno: '.(int)$sync['updated'].'<BR>');
	echo('Beze změny: '.(int)$sync['unchanged'].'<BR>');
	echo('Chyby: '.count($sync['errors']).'<BR>');
	if ($sync['pending']['ok'] > 0 || $sync['pending']['failed'] > 0)
		echo('Odeslané čekající přihlášky do ORISu: '.(int)$sync['pending']['ok'].' OK, '.(int)$sync['pending']['failed'].' chyb<BR>');
	if ($sync['aborted'])
		echo('<B>Synchronizace nebyla dokončena</B> (ORIS nedostupný nebo vypršel časový limit), zbytek doběhne při dalším spuštění.<BR>');
	if (!empty($sync['errors'])) {
		echo('<BR>');
		foreach ($sync['errors'] as $error)
			echo(htmlspecialchars($error, ENT_QUOTES, 'UTF-8').'<BR>');
	}
}
?>
<BR><hr><BR>
<A HREF="index.php?id=<?php echo _REGISTRATOR_GROUP_ID_;?>&subid=4">Zpět</A><BR>
<BR><hr><BR>
</CENTER>
</TD>
<TD width="2%"></TD>
</TR>
<TR><TD COLSPAN=4 ALIGN=CENTER>
<!-- Footer Begin -->
<?php require_once ("footer.inc.php");?>
<!-- Footer End -->
</TD></TR>
</TABLE>

<?php
HTML_Footer();
?>
