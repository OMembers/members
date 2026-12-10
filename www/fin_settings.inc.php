<?php 
if (!defined("__HIDE_TEST__")) exit; /* zamezeni samostatneho vykonani */ ?>
<?php
require_once ("./common_race_cars.inc.php");

if (IsLoggedFinance() || IsLoggedAdmin())
{
	DrawPageTitle('Nastavení');

	$msg = $_GET['msg'] ?? '';
	if ($msg === 'saved')
		echo '<p id="fin-settings-msg" class="ok"><b>Nastavení bylo uloženo.</b></p>';
	else if ($msg === 'invalid')
		echo '<p id="fin-settings-msg" class="error"><b>Sazba za km musí být celé číslo od 0 do 100.</b></p>';

	$km_rate = settings_get('fin_km_rate', '4');
?>
<FORM METHOD=POST ACTION="fin_settings_exc.php">
<?php
	$data_tbl = new html_table_form('fin_settings');
	echo $data_tbl->get_css()."\n";
	echo $data_tbl->get_header()."\n";
	echo $data_tbl->get_new_row('Sazba za km (Kč)', '<INPUT TYPE="number" NAME="fin_km_rate" id="fin_km_rate" min="0" max="100" step="1" VALUE="'.htmlspecialchars($km_rate, ENT_QUOTES, 'UTF-8').'">');
	echo $data_tbl->get_empty_row();
	echo $data_tbl->get_new_row('','<INPUT TYPE="submit" VALUE="Uložit">');
	echo $data_tbl->get_footer()."\n";
?>
</FORM>
<?php
}
?>
