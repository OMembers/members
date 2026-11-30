<?
	header('Content-Type: text/css; charset=UTF-8');
	require_once('cfg/_colors.php');
	require_once('cfg/_cfg.php');

	// light club profiles need dark alert/ok colours
	$bg = ltrim($g_colors['body_bgcolor'], '#');
	$light = (hexdec(substr($bg, 0, 2)) * 299 + hexdec(substr($bg, 2, 2)) * 587 + hexdec(substr($bg, 4, 2)) * 114) / 1000 > 128;
?>
/* members - stranka Auta na akci (race_cars.php), barvy z profilu klubu */

.cars-page {
	--fg: <? echo $g_colors['body_text']; ?>;
	--bg: <? echo $g_colors['body_bgcolor']; ?>;
	--line: <? echo $g_colors['body_hr_line']; ?>;
	--muted: <? echo $g_colors['disable_text']; ?>;
	--alert: <? echo $light ? '#B00000' : '#FFFF00'; ?>;
	--ok: <? echo $light ? '#007000' : '#00FF00'; ?>;
	--soft-line: color-mix(in srgb, var(--line) 40%, transparent);
	color: var(--fg);
	padding: 4px 4px 40px;
	max-width: 1100px;
	font-family: Verdana, Arial, sans-serif;
	font-size: 10pt;
}
.cars-page * { box-sizing: border-box; }

.cars-page .race { font-weight: bold; font-size: 11pt; margin: 0 0 10px; }
.cars-page .race small { color: var(--muted); font-weight: normal; }
.cars-page .topbar { margin-bottom: 10px; }
.cars-page .msg { padding: 8px 10px; border-left: 4px solid var(--ok); color: var(--ok); font-weight: bold; margin-bottom: 10px; }
.cars-page .msg.err { border-color: var(--alert); color: var(--alert); }
.cars-page .closed { color: var(--muted); margin: 0 0 10px; }

.cars-page .info { border: 1px solid var(--soft-line); border-radius: 8px; padding: 8px 10px; margin-bottom: 14px; line-height: 1.6;
	display: flex; flex-wrap: wrap; gap: 4px 16px; align-items: flex-start; }
.cars-page .info .main { flex: 1 1 220px; }
.cars-page .info .rate { font-size: 12pt; font-weight: bold; }
.cars-page .info .share { text-align: right; }
.cars-page .info .share b { font-size: 12pt; }
.cars-page .info .warn { color: var(--alert); }
.cars-page .info details summary { color: var(--muted); cursor: pointer; }
.cars-page .info details p { margin: 4px 0; }
.cars-page #set-rate { display: inline-flex; gap: 6px; align-items: center; flex-wrap: wrap; }

.cars-page .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 12px; align-items: start; }
.cars-page .car { border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; background: color-mix(in srgb, var(--fg) 5%, var(--bg));
	display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.cars-page .car-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
.cars-page .car-driver { font-weight: bold; font-size: 11pt; overflow-wrap: anywhere; }
.cars-page .badge { white-space: nowrap; font-weight: bold; padding: 1px 8px; border-radius: 10px; border: 1px solid var(--line); }
.cars-page .badge.full { color: var(--alert); border-color: var(--alert); }
.cars-page .host, .cars-page .none { color: var(--muted); font-style: italic; font-weight: normal; }
.cars-page .seats { display: flex; flex-wrap: wrap; gap: 4px; }
.cars-page .seat { width: 14px; height: 14px; border-radius: 3px; border: 1px solid var(--line); }
.cars-page .seat.taken { background: var(--line); }
.cars-page .line { overflow-wrap: anywhere; }

.cars-page ul.car-people { list-style: none; margin: 2px 0; padding: 0; border-top: 1px solid var(--soft-line); }
.cars-page ul.car-people li { display: flex; align-items: center; gap: 6px; padding: 6px 0; border-bottom: 1px solid var(--soft-line); flex-wrap: wrap; }
.cars-page ul.car-people li .who { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
.cars-page .person-note { display: block; color: var(--muted); font-style: italic; font-size: 9pt; }
.cars-page .person-tools { display: flex; gap: 6px; align-items: center; }
.cars-page .person-tools form { margin: 0; }
.cars-page details.person-edit { display: contents; }
.cars-page details.person-edit > summary { list-style: none; }
.cars-page details.person-edit > summary::-webkit-details-marker { display: none; }
.cars-page details.person-edit > form { flex: 1 1 100%; order: 10; display: flex; gap: 6px; }
.cars-page details.person-edit > form input { flex: 1 1 auto; min-width: 0; }
.cars-page .icon-btn { display: inline-flex; align-items: center; justify-content: center; min-width: 34px; min-height: 34px; border-radius: 6px;
	border: 1px solid color-mix(in srgb, var(--line) 60%, transparent); background: transparent; color: var(--fg); cursor: pointer; font-size: 12pt; padding: 0 6px; }
.cars-page .empty { color: var(--muted); padding: 2px 0; }

.cars-page button, .cars-page .btn { min-height: 36px; padding: 6px 14px; border-radius: 6px; border: 1px solid var(--line); background: transparent;
	color: var(--fg); cursor: pointer; font-size: 10pt; font-family: inherit; }
.cars-page .btn.primary { background: var(--line); color: var(--bg); font-weight: bold; }
.cars-page .btn.danger { color: var(--alert); border-color: var(--alert); }
.cars-page input[type=text], .cars-page input[type=number], .cars-page input[type=date], .cars-page input[type=time], .cars-page select {
	min-height: 34px; padding: 4px 6px; border-radius: 6px; border: 1px solid color-mix(in srgb, var(--line) 60%, transparent);
	background: var(--bg); color: var(--fg); font-size: 10pt; font-family: inherit; max-width: 100%; color-scheme: <? echo $light ? 'light' : 'dark'; ?>; }
.cars-page input.num { width: 6em; }
.cars-page form { margin: 0; }
.cars-page form.enrol-self { display: flex; gap: 6px; }
.cars-page form.enrol-self input { flex: 1 1 auto; min-width: 0; }

.cars-page details.more { border-top: 1px dashed var(--soft-line); padding-top: 4px; }
.cars-page details.more > summary { cursor: pointer; color: var(--line); padding: 6px 0; }
.cars-page details.more[open] > summary { margin-bottom: 6px; }
.cars-page details.more > form + form { margin-top: 10px; padding-top: 10px; border-top: 1px dashed var(--soft-line); }
.cars-page .form-rows { display: grid; grid-template-columns: auto 1fr; gap: 6px 8px; align-items: center; }
.cars-page .form-rows > label { color: var(--muted); }
.cars-page .form-rows .wide { grid-column: 1 / -1; }
.cars-page .row { display: flex; gap: 6px; flex-wrap: wrap; min-width: 0; }
.cars-page .row > input, .cars-page .row > select { flex: 1 1 120px; min-width: 0; }

.cars-page details.add-car { border: 1px dashed var(--line); border-radius: 10px; padding: 10px 12px; margin-top: 16px; }
.cars-page details.add-car > summary { cursor: pointer; font-weight: bold; font-size: 11pt; }
.cars-page details.add-car[open] > summary { margin-bottom: 10px; }

@media (max-width: 600px) {
	.cars-page { padding: 0 0 40px; }
	.cars-page .grid { grid-template-columns: 1fr; }
	.cars-page .form-rows { grid-template-columns: 1fr; }
	.cars-page .info .share { text-align: left; }
}
