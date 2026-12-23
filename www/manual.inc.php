<?php /* uzivatelsky navod pro cleny oddilu */
if (!defined("__HIDE_TEST__")) exit; /* zamezeni samostatneho vykonani */ ?>
<?
// End-user manual for regular club members.
// index.php?id=_MANUAL_ID_ shows the table of contents, &subid=N shows chapter N.
// Chapters and passages for optional features are shown only when the club has them enabled.

$man_finances = !empty($g_enable_finances);
$man_claims = $man_finances && !empty($g_enable_finances_claim);
$man_qr = $man_finances && !empty($g_finance_payement_IBAN);
$man_mailinfo = !empty($g_enable_mailinfo);
$man_transport = !empty($g_enable_race_transport);
$man_accommodation = !empty($g_enable_race_accommodation);
$man_services = $man_transport || $man_accommodation;
$man_capacity = !empty($g_enable_race_capacity);
$man_boss = !empty($g_enable_race_boss);
// imported races keep the exact deadline of the external system instead of the club cutoff
$man_exact = !empty($g_external_is_exact_registration_deadline);
$man_oris = (isset($g_external_is_connector) && $g_external_is_connector === 'OrisCZConnector' && !empty($g_oris_club_key));

// subid => [title, enabled]; subids are fixed so links stay stable whatever the club config
$man_chapters = array(
	1 => array('Přihlášení a menu', true),
	2 => array('Seznam závodů', true),
	3 => array('Přihláška, změna a odhlášení', true),
	4 => array('Termíny přihlášek', true),
	5 => array('Přihlášky do ORISu', $man_oris),
	6 => array('Přístup a osobní údaje', true),
	7 => array('Upozorňování e-mailem', $man_mailinfo),
	8 => array('Finance', $man_finances),
	9 => array('Když něco nejde', true),
);
$man_enabled = array();
foreach ($man_chapters as $ch_id => $ch)
	if ($ch[1])
		$man_enabled[] = $ch_id;

$man_ch = (in_array($subid, $man_enabled)) ? $subid : 0;

function ManualLink($ch_id, $text = '')
{
	global $man_chapters;
	if ($text == '')
		$text = $man_chapters[$ch_id][0];
	return '<a href="index.php?id='._MANUAL_ID_.'&amp;subid='.$ch_id.'">'.$text.'</a>';
}

function ManualPager($man_ch)
{
	global $man_enabled;
	$pos = array_search($man_ch, $man_enabled);
	echo '<div class="manual_pager">';
	if ($pos > 0)
		echo '&laquo; '.ManualLink($man_enabled[$pos - 1]).' &nbsp;|&nbsp; ';
	echo '<a href="index.php?id='._MANUAL_ID_.'">Obsah návodu</a>';
	if ($pos < count($man_enabled) - 1)
		echo ' &nbsp;|&nbsp; '.ManualLink($man_enabled[$pos + 1]).' &raquo;';
	echo "</div>\n";
}

if ($man_ch == 0)
	DrawPageTitle('Návod pro použití members');
else
	DrawPageTitle('Návod pro použití members – '.$man_chapters[$man_ch][0]);
?>
<div class="manual">
<?
//______________________________________________________________
if ($man_ch == 0)
{
?>
<p>Tento návod popisuje, jak v přihláškovém systému oddílu najít závody, přihlásit se na ně a spravovat svůj účet.
Popisuje jen funkce, které má váš oddíl zapnuté.</p>
<p><b>Obsah</b></p>
<ol>
<?
	foreach ($man_enabled as $ch_id)
		echo "\t<li>".ManualLink($ch_id)."</li>\n";
?>
</ol>
<p>Pokud máte v oddíle další roli (trenér, přihlašovatel, finančník), uvidíte v menu další skupiny. Ty tento návod nepopisuje.</p>
<?
}
//______________________________________________________________
else if ($man_ch == 1)
{
	DrawPageSubTitle('Přihlášení');
?>
<p>Přihlašovací formulář najdete na úvodní stránce nebo v levém sloupci dole. Vyplňte <b>Jméno</b> (přihlašovací jméno) a <b>Heslo</b> a klikněte na <b>Přihlásit</b>.
Po přihlášení se otevře stránka <b>Aktualitky</b> s posledními interními novinkami a se závody, na které se blíží termín přihlášek.</p>
<p>Přihlašovací údaje vám přidělí trenér nebo správce oddílu. Systém nemá samoobslužnou obnovu zapomenutého hesla.
Když heslo zapomenete, požádejte trenéra nebo správce o nastavení nového.</p>
<p>Odhlásíte se odkazem <b>Odhlásit</b> pod menu. Na sdíleném počítači se odhlaste vždy.</p>
<?
	DrawPageSubTitle('Co najdete v menu');
?>
<ul>
	<li><b>Novinky</b> – zprávy oddílu. Interní novinky vidí jen přihlášení členové.</li>
	<li><b>Adresář</b> – kontakty na členy oddílu. Kliknutím na příjmení otevřete detail člena.</li>
	<li><b>Aktualitky</b> – úvodní stránka po přihlášení: nejnovější interní novinky a nejbližší závody s přihláškami.</li>
	<li><b>Přihlášky členů</b> – seznam členů; odkazem <b>Zobrazit</b> uvidíte, kam je kdo přihlášený.</li>
	<li><b>Přehled přihlášek</b> – tabulka členů a závodů, křížek znamená přihlášku. Otevře se v novém okně.</li>
	<li><b>Návod</b> – tento návod.</li>
</ul>
<p>Ve skupině <b>Členské menu</b> jsou vaše vlastní stránky:</p>
<ul>
	<li><b>Přihlášky na závody</b> – přihlašování a odhlašování (<? echo ManualLink(2, 'seznam závodů'); ?>, <? echo ManualLink(3, 'přihláška'); ?>),</li>
<? if ($man_finances) { ?>
	<li><b>Finance</b> – stav a historie vašeho oddílového účtu (<? echo ManualLink(8, 'finance'); ?>),</li>
<? } ?>
	<li><b>Nastavení přístupu</b> – přihlašovací jméno, podpis a heslo (<? echo ManualLink(6, 'přístup a údaje'); ?>),</li>
	<li><b>Nastavení zákl.údajů</b> – kontakty, SI čip a další osobní údaje<? if ($man_mailinfo) echo ','; else echo '.'; ?></li>
<? if ($man_mailinfo) { ?>
	<li><b>Upozorňování</b> – e-maily o blížících se termínech a změnách (<? echo ManualLink(7, 'upozorňování'); ?>).</li>
<? } ?>
</ul>
<?
}
//______________________________________________________________
else if ($man_ch == 2)
{
?>
<p>V členském menu klikněte na <b>Přihlášky na závody</b>. Nahoře můžete seznam filtrovat podle typu akce (závod, trénink, soustředění…), sportu (OB, MTBO, LOB) a zařazení závodu.
Zaškrtnutím <b>Zobrazit staré závody</b> uvidíte i proběhlé akce.</p>
<?
	DrawPageSubTitle('Význam sloupců');
?>
<table class="manual_tbl">
	<tr><th>Sloupec</th><th>Význam</th></tr>
	<tr><td>Datum</td><td>Datum konání akce.</td></tr>
	<tr><td>Název</td><td>Kliknutím otevřete <b>Informace o závodě</b>: místo, pořadatel, termíny přihlášek, vedoucí, doprava, ubytování a interní poznámky.</td></tr>
	<tr><td>Místo, Poř.</td><td>Místo konání a pořádající oddíl.</td></tr>
	<tr><td>T</td><td>Typ akce: Z závod, T trénink, S soustředění, V sportovní vyšetření, N nákup oblečení, J jiné.</td></tr>
	<tr><td>S</td><td>Sport (OB, MTBO, LOB, O-Trail, jiné).</td></tr>
	<tr><td>W</td><td>Odkaz na web závodu.</td></tr>
<? if ($man_capacity) { ?>
	<tr><td>Účast</td><td>Počet přihlášených / kapacita akce. Žlutě, když zbývá méně než 10 míst.</td></tr>
<? } ?>
	<tr><td>Možnosti</td><td>Odkazy pro přihlášení, změnu a odhlášení (<? echo ManualLink(3, 'viz Přihláška'); ?>).</td></tr>
	<tr><td>Přihlášky</td><td>Aktuální termín přihlášek a jeho barva (<? echo ManualLink(4, 'viz Termíny přihlášek'); ?>).</td></tr>
<? if ($man_boss) { ?>
	<tr><td>Vedoucí</td><td>Vedoucí akce, na kterého se můžete obrátit s dotazy.</td></tr>
<? } ?>
</table>
<?
	DrawPageSubTitle('Co znamená sloupec Možnosti');
?>
<table class="manual_tbl">
	<tr><th>Vidíte</th><th>Znamená</th></tr>
	<tr><td><b>Přihl.</b> / <b>Zbr</b></td><td>Nejste přihlášeni a přihlášky jsou otevřené. <b>Přihl.</b> otevře přihlášku, <b>Zbr</b> ukáže, kdo je přihlášený.</td></tr>
	<tr><td>šedé <b>Zobrazit</b></td><td>Přihlášky jsou uzavřené; můžete se jen podívat, kdo je přihlášený.</td></tr>
	<tr><td><b>kategorie</b> / <b>Od.</b></td><td>Jste přihlášeni a přihlášku ještě můžete změnit (klik na kategorii) nebo zrušit (<b>Od.</b>).</td></tr>
	<tr><td>kategorie bez odkazu</td><td>Jste přihlášeni, ale přihláška je už uzamčená. Změny řeší přihlašovatel.</td></tr>
<? if ($man_services) { ?>
	<tr><td><b>D</b> / <b>U</b></td><td>Přihlášky skončily, ale dopravu nebo ubytování ještě můžete změnit.</td></tr>
<? } ?>
</table>
<p>Přeškrtnutý závod je zrušený a přihlásit se na něj nelze.</p>
<?
}
//______________________________________________________________
else if ($man_ch == 3)
{
	DrawPageSubTitle('Jak se přihlásit');
?>
<ol>
	<li>V řádku závodu klikněte ve sloupci <b>Možnosti</b> na <b>Přihl.</b> Otevře se okno <b>Přihláška na závod</b>.</li>
	<li>Klikněte na tlačítko své kategorie. Kategorie se vyplní do pole <b>Vybraná kategorie</b>, kam ji můžete také napsat ručně.
<? if ($man_oris) { ?>
		Tlačítko <b>Nebezim</b> znamená, že jedete s oddílem, ale nezávodíte; taková přihláška se do ORISu neposílá.
<? } ?>
	</li>
	<li>U vícedenních závodů zaškrtněte etapy, které poběžíte. U nové přihlášky jsou předvyplněné všechny.</li>
<? if ($man_transport) { ?>
	<li>Pokud oddíl zajišťuje dopravu, zaškrtněte <b>Chci využít společnou dopravu</b>. U sdílené dopravy vyberte, jestli místo potřebujete, nebo kolik lidí vezmete autem.
		Je-li doprava součástí přihlášky automaticky, okno to přímo napíše.</li>
<? } ?>
<? if ($man_accommodation) { ?>
	<li>Pokud oddíl zajišťuje ubytování, zaškrtněte <b>Chci využít společné ubytování</b>.</li>
<? } ?>
	<li>Podle potřeby vyplňte poznámky (každá nejvýše 250 znaků):
		<ul>
			<li><b>Poznámka (do přihlášky)</b> – jde pořadateli závodu (např. požadavek na start),</li>
			<li><b>Poznámka (interní)</b> – vidí ji jen oddíl (např. „přijedu až v sobotu“).</li>
		</ul>
	</li>
	<li>Klikněte na <b>Přihlásit na závod</b>. Okno se zavře a v seznamu uvidíte u závodu svou kategorii tučně.</li>
</ol>
<p>Pod formulářem je tabulka <b>Přihlášení závodníci</b>, kde vidíte, kdo další se přihlásil.</p>
<? if ($man_capacity) { ?>
<p>Má-li akce omezenou kapacitu, okno ukazuje počet volných míst. Když je plno, přihlásíte se jako <b>náhradník</b>; přihlášky nad kapacitou jsou v tabulce šedé.</p>
<? } ?>
<p>Přihlásit se můžete jen sami za sebe. Přihlášky za jiné členy (např. za děti) dělá trenér nebo přihlašovatel.</p>
<?
	DrawPageSubTitle('Změna a odhlášení');
?>
<ul>
	<li><b>Změna</b> – klikněte na svou tučnou kategorii ve sloupci Možnosti, upravte údaje a klikněte na <b>Změnit údaje</b>.</li>
	<li><b>Odhlášení</b> – klikněte na <b>Od.</b> v seznamu, nebo v okně přihlášky na <b>Odhlásit ze závodu</b>, a potvrďte dotaz.</li>
<? if ($man_services) { ?>
	<li><b>Doprava a ubytování po termínu přihlášek</b> – mají-li vlastní, pozdější termín, objeví se u závodu odkazy <b>D</b> (doprava) a <b>U</b> (ubytování), kterými je můžete ještě změnit.</li>
<? } ?>
</ul>
<p>Po termínu přihlášek už se kategorie, etapy ani poznámky změnit nedají a pole ve formuláři jsou zašedlá. Podrobnosti najdete v kapitole <? echo ManualLink(4); ?>.</p>
<?
}
//______________________________________________________________
else if ($man_ch == 4)
{
?>
<p>Sloupec <b>Přihlášky</b> v seznamu závodů ukazuje aktuální termín. Barva říká, kolik času zbývá:</p>
<table class="manual_tbl">
	<tr><th>Barva</th><th>Zbývá</th></tr>
	<tr><td><span class="TextAlert21">zelená</span></td><td>méně než 3 týdny</td></tr>
	<tr><td><span class="TextAlert7">žlutá</span></td><td>méně než týden</td></tr>
	<tr><td><span class="TextAlert2">červená</span></td><td>méně než 3 dny</td></tr>
	<tr><td><span class="TextAlertExp">šedá</span></td><td>termín už vypršel</td></tr>
</table>
<ul>
	<li><b>Více termínů</b> – závod může mít až 5 termínů přihlášek. Za datem je pak číslo právě platného termínu, např. „/&nbsp;2“.</li>
	<li><b>Přihláška patří k termínu</b>, ve kterém jste se přihlásili. Změnit nebo zrušit ji můžete, jen dokud tento termín platí. Jakmile začne další termín, je vaše přihláška uzamčená a změny řeší přihlašovatel.</li>
	<li><b>Značka ◷</b> za datem znamená, že termín nekončí o půlnoci. Zobrazuje se poslední celý den; přesný čas uvidíte po najetí myší na datum.</li>
<? if ($man_services) { ?>
	<li><b>Písmena D a U</b> za datem znamenají, že doprava nebo ubytování mají vlastní termín. Po jeho uplynutí jsou přeškrtnutá.
		Máte-li objednanou dopravu nebo ubytování a jejich termín už vypršel, nemůžete se sami odhlásit; odhlásí vás přihlašovatel.</li>
<? } ?>
	<li>Bez zadaného termínu se přihlášky uzavírají v den konání akce.</li>
</ul>
<? if ($man_exact) { ?>
<p>U závodů převzatých z ORISu je termín stejný jako u pořadatele, včetně času. U ostatních akcí termín zadává přihlašovatel.</p>
<? } else { ?>
<p>Termín v systému je <b>oddílový</b>. Přihlašovatel potřebuje čas na odeslání přihlášek, proto bývá dřív než termín u pořadatele.</p>
<? } ?>
<?
}
//______________________________________________________________
else if ($man_ch == 5)
{
?>
<p>U závodů převzatých z ORISu se vaše přihláška, změna i odhlášení odešlou do ORISu automaticky hned po uložení. Po uložení se zobrazí výsledek:</p>
<table class="manual_tbl">
	<tr><th>Hláška</th><th>Co dělat</th></tr>
	<tr><td>Přihlašování na ORIS ještě nezačalo</td><td>Přihláška je uložená v oddíle. Až se přihlášky v ORISu otevřou, uložte ji znovu tlačítkem <b>Změnit údaje</b>.</td></tr>
	<tr><td>Synchronizace s ORIS se nezdařila (síťová chyba)</td><td>Přihláška je uložená v oddíle. Zkuste ji uložit znovu později.</td></tr>
	<tr><td>Chyba při synchronizaci s ORIS: …</td><td>ORIS přihlášku odmítl (např. kvůli kategorii) a přihláška se neuložila. Opravte údaje podle hlášky.</td></tr>
</table>
<p>Ve sloupci <b>⇄</b> v tabulce přihlášených je stav synchronizace: ✔ odesláno, 🕒 nebo ⟳ čeká na odeslání, ⚠ odeslání selhalo.</p>
<p>Přihlášky na štafety se do ORISu neposílají, ty zadává přihlašovatel.</p>
<? if ($man_exact) { ?>
<p>Termín je stejný jako v ORISu, včetně času. Nekončí-li o půlnoci, zobrazí se předchozí den se značkou ◷ a přihlašovat se lze až do uzavření přihlášek v ORISu (viz <? echo ManualLink(4); ?>).</p>
<? } else { ?>
<p>Zobrazený termín bývá den před termínem v ORISu. Se značkou ◷ se lze přihlašovat ještě v noci na následující den, obvykle do 1:00; přesný čas uvidíte po najetí myší na datum (viz <? echo ManualLink(4); ?>).</p>
<? } ?>
<?
}
//______________________________________________________________
else if ($man_ch == 6)
{
	DrawPageSubTitle('Přihlašovací jméno a heslo');
?>
<p>V členském menu otevřete <b>Nastavení přístupu</b>.</p>
<ul>
	<li><b>Změna hesla</b> – vyplňte staré heslo a dvakrát nové heslo a klikněte na <b>Změnit heslo</b>. Heslo musí mít alespoň 4 znaky a lišit se od starého. Zvolte heslo, které nejde snadno uhodnout.</li>
	<li><b>Podpis a přihlašovací jméno</b> – podpis (nejvýše 20 znaků) se zobrazuje pod menu a u vašich novinek.
		Přihlašovací jméno musí mít 4–20 znaků, jen písmena bez diakritiky a číslice (nezačínat číslicí), bez mezer. Změnu potvrdíte současným heslem a tlačítkem <b>Změnit údaje</b>.</li>
</ul>
<?
	DrawPageSubTitle('Osobní údaje');
?>
<p>V členském menu otevřete <b>Nastavení zákl.údajů</b>. Sami si můžete upravit číslo SI čipu, adresu, e-mail, telefony a bankovní účet.
Uložíte je tlačítkem <b>Změnit údaje člena</b>.</p>
<p>Údaje slouží i pro centrální registraci a přihlášky na závody, udržujte je proto aktuální – zvlášť číslo SI čipu.</p>
<p>Jméno, registrační číslo, datum narození, národnost, pohlaví a typ příspěvku měnit nemůžete. Pokud je potřeba je opravit, napište trenérovi nebo správci.</p>
<? if ($man_finances) { ?>
<p>Pokud vás trenér zařadil do své skupiny, je tu i část <b>Platící člen</b>. Zaškrtnutím <b>Chci, aby za mne platil trenér …</b> se vaše platby budou počítat na účet tohoto trenéra.</p>
<? } ?>
<?
}
//______________________________________________________________
else if ($man_ch == 7)
{
?>
<p>V členském menu otevřete <b>Upozorňování</b>. Zaškrtněte <b>Upozornění na email</b>, vyplňte e-mail a vyberte, o čem chcete vědět:</p>
<ul>
	<li><b>Přidané novinky</b> – nová zpráva v systému.</li>
	<li><b>Blížící se konec termínu přihlášek</b> – kolik dní předem (1–14) a pro které typy závodů a žebříčky.</li>
	<li><b>Změny termínů nebo v kalendáři závodů</b> – změna termínu přihlášek, přidání závodu, změna data závodu.</li>
<? if ($man_finances) { ?>
	<li><b>Upozornit o finančním stavu</b> – když zůstatek klesne pod zvolenou částku nebo do mínusu.</li>
<? } ?>
</ul>
<p>Nastavení uložte tlačítkem <b>Změnit údaje</b>. Upozornění chodí souhrnně v e-mailu „Informace o oddílových přihláškách“.</p>
<?
}
//______________________________________________________________
else if ($man_ch == 8)
{
?>
<p>V členském menu otevřete <b>Finance</b>. Uvidíte historii svého oddílového účtu po letech: startovné, příspěvky, vklady a převody.
Poslední řádek <b>Konečný zůstatek</b> je váš aktuální stav; záporný je červeně.</p>
<?
	DrawPageSubTitle('Platba');
	if ($man_qr) {
?>
<p>V části <b>Platební příkaz</b> najdete číslo účtu a variabilní symbol. Zadejte částku a klikněte na <b>Vytvoř QR kód</b>; kód naskenujte v aplikaci své banky.
Platba se vám na účtu v systému objeví, až ji zpracuje finančník nebo bankovní import.</p>
<? } else { ?>
<p>Údaje pro platbu vám sdělí finančník oddílu. Připsaná platba se objeví v historii účtu.</p>
<? } ?>
<?
	DrawPageSubTitle('Transfer mezi členy');
?>
<p>Peníze ze svého účtu můžete převést jinému členovi (např. sourozenci). Vyberte komu, zadejte částku a poznámku a klikněte na <b>Provést transfer</b>. Převádět lze jen z kladného zůstatku.</p>
<? if ($man_claims) { ?>
<?
	DrawPageSubTitle('Reklamace');
?>
<p>Nesouhlasíte-li s nějakou položkou, klikněte u ní na <b>Problém?</b>, popište, co je špatně, a klikněte na <b>Odešli</b>. Odpověď finančníka uvidíte v historii reklamace.</p>
<? } ?>
<?
}
//______________________________________________________________
else if ($man_ch == 9)
{
?>
<table class="manual_tbl">
	<tr><th>Situace</th><th>Co dělat</th></tr>
	<tr><td>„Neexistující uživatel“ nebo „Špatně zadané heslo“</td><td>Zkontrolujte jméno a heslo (velká a malá písmena). Zapomenuté heslo vám nastaví trenér nebo správce.</td></tr>
	<tr><td>„Učet je zablokován“</td><td>Kontaktujte správce stránek.</td></tr>
	<tr><td>„Máte zamknutou možnost se přihlašovat“</td><td>Trenér vám dočasně zakázal přihlašování. Domluvte se s ním.</td></tr>
	<tr><td>U závodu je jen šedé <b>Zobrazit</b></td><td>Termín přihlášek vypršel. Pozdní přihlášku řešte s přihlašovatelem.</td></tr>
	<tr><td>„Odhlášení již není možné“ nebo „Termín přihlášek již vypršel“</td><td>Vaše přihláška je uzamčená. Změnu nebo odhlášení udělá přihlašovatel.</td></tr>
	<tr><td>„Musíš zadat kategorii“ nebo „Musíš vybrat alespoň jednu etapu“</td><td>Vyberte kategorii a aspoň jednu etapu.</td></tr>
</table>
<p>Další dotazy směřujte na trenéra, přihlašovatele nebo správce oddílu<? if (!empty($g_emailadr)) echo ', případně na kontaktní e-mail <a href="mailto:'.htmlspecialchars($g_emailadr).'"><b>'.htmlspecialchars($g_emailadr).'</b></a>'; ?>.</p>
<?
}
//______________________________________________________________

if ($man_ch != 0)
	ManualPager($man_ch);
?>
</div>
