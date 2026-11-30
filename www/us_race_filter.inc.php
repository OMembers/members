<?php /* clenova stranka - osobni filtr zavodu "Moje zavody" */
if (!defined("__HIDE_TEST__")) exit; /* zamezeni samostatneho vykonani */

require_once ('./race_view.inc.php');

DrawPageTitle('Moje závody');
?>
<CENTER>
<?
if (IsLogged() && !empty($g_oris_auto_sync) && !defined('TBL_RACE_FILTER'))
{
	echo '<p>Osobní filtr závodů není dostupný: v cfg/_tables.php chybí tabulka TBL_RACE_FILTER.</p>';
}
else if (IsLogged() && !empty($g_oris_auto_sync))
{
	$profile = LoadUserVisibilityProfile((int)$usr->user_id);
	$hasOwn = ($profile !== null);
	if (!$hasOwn)
		$profile = ClubVisibilityProfile($g_oris_home_region ?? '');

	if (isset($_GET['saved']))
		echo '<p><b>'.($_GET['saved'] === 'reset' ? 'Nastavení obnoveno na výchozí (klubové).' : 'Nastavení uloženo.').'</b></p>';

	echo '<p>'.($hasOwn ? 'Používáte vlastní filtr závodů.' : 'Používáte výchozí (klubový) filtr závodů.').'</p>';
?>
<FORM METHOD=POST ACTION="./us_race_filter_exc.php">
<TABLE width="90%">
<TR>
	<TD width="30%" align="right" valign="top">Kraje</TD>
	<TD width="5">&nbsp;</TD>
	<TD>
<?
	foreach (ORIS_REGION_NAMES as $code => $name)
	{
		$checked = in_array($code, $profile['regions'], true) ? ' checked' : '';
		echo '<label><input type="checkbox" name="regions[]" value="'.htmlspecialchars($code).'"'.$checked.'> '.htmlspecialchars($name).' ('.htmlspecialchars($code).')</label><br>'."\n";
	}
?>
	</TD>
</TR>
<TR>
	<TD align="right" valign="top">Závody Žebříčku B</TD>
	<TD width="5">&nbsp;</TD>
	<TD>
<?
	$zbOptions = [1 => 'Morava', 2 => 'Čechy', 3 => 'obojí', 0 => 'žádný'];
	foreach ($zbOptions as $value => $label)
	{
		$checked = ((int)$profile['zb'] === $value) ? ' checked' : '';
		echo '<label><input type="radio" name="zb" value="'.$value.'"'.$checked.'> '.$label.'</label> '."\n";
	}
?>
	</TD>
</TR>
<TR>
	<TD align="right" valign="top">Skrýt</TD>
	<TD width="5">&nbsp;</TD>
	<TD>
<?
	$hideOptions = [
		RV_HIDE_MULTIDAY => 'vícedenní závody',
		RV_HIDE_RELAYS => 'štafety',
		RV_HIDE_PUBLIC => 'veřejné závody',
	];
	foreach ($hideOptions as $bit => $label)
	{
		$checked = ((int)$profile['hide'] & $bit) ? ' checked' : '';
		echo '<label><input type="checkbox" name="hide[]" value="'.$bit.'"'.$checked.'> '.$label.'</label><br>'."\n";
	}
?>
	</TD>
</TR>
<TR>
	<TD colspan="3" align="center"><br><hr>
		<INPUT TYPE="submit" name="save" value="Uložit">
		<INPUT TYPE="submit" name="reset" value="Obnovit výchozí (klubové)">
	</TD>
</TR>
</TABLE>
</FORM>
<?
}
?>
</CENTER>
