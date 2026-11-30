# Auta na akci (4. typ dopravy) – design

Datum: 2026-11-26
Stav: návrh ke schválení

## Záměr

Požadavek z klubu: u akce (závod, soustředění…) chceme seznam aut, do kterých se lidé sami zapisují –
včetně lidí, kteří v members nejsou (rodiče, kamarádi). Detaily (čas, místo odjezdu) se domlouvají ústně
v autě; systém má jen říct *kdo jede s kým* a umožnit spravedlivé rozpočítání nákladů na dopravu
do financí.

Dnešní volba „Sdílená doprava“ (transport=3, `zavxus.sedadel`) umí jen součet nabídnutých/chtěných míst,
váže se na přihlášku do závodu a nezná externisty. Nová funkce ji **nenahrazuje** – je to nový 4. typ.

## Cíle

- U akce zapnout nový typ dopravy „Auta (zápis do aut)“ (`zavod.transport = 4`).
- Kdokoli přihlášený do members vypíše auto: řidič (člen nebo jméno textem), počet míst, poznámka.
- Do auta se člen zapíše sám, zapíše jiného člena (výběr ze seznamu – rodič dítě, trenér skupinu),
  nebo zapíše externistu (jméno textem). Zápis nevyžaduje přihlášku na závod.
  Zapsaný člen platí svůj podíl sám; za externistu platí ten, kdo ho zapsal.
- Jedno auto = cesta tam i zpět. Žádné časy, místa odjezdu.
- Ve financích závodu jedno tlačítko předvyplní sloupec Doprava podle vzorce níže; finančník potvrdí.
- Sazba Kč/km nastavitelná finančníkem v nové stránce „Nastavení financí“.

## Ne-cíle

- Čas/místo odjezdu, zpáteční jízda zvlášť, směry.
- Automatické účtování bez potvrzení finančníkem.
- Notifikace e-mailem, export, API.
- Změna chování typů 0–3.

## Anti-cíle (selhání i když to „funguje“)

- Externista nebo nepřihlášený doprovod se nemůže zapsat → funkce nesplní hlavní účel.
- Finance se samy zaúčtují / přepočítají staré akce po změně sazby.
- Rozbití existující sdílené dopravy (typ 3) nebo e2e testů.

## Omezení

- PHP + MariaDB, styl kódu jako zbytek `www/` (procedurální stránky, `query_db`, `ctable` / `ct_renderer`).
- DB změny přes nový `_SQL/zmeny_<verze>.sql.php` + `AddZmenyFile` v `_SQL/zmeny.sql.php`;
  verzi v `version.inc.php` PR nemění (upstream bumpuje při release).
- Tabulky definovat v `cfg/_tables.php` (`TBL_RACE_CARS`, …) dle stávajícího vzoru.
- Feature podmíněná `$g_enable_race_transport`.
- Escapování vstupů jako v okolním kódu (externí jména jsou volný text → XSS/SQL pozor).

## Zvažované přístupy

| | Přístup | Verdikt |
|---|---|---|
| **A** | Nové tabulky aut + pasažérů, samostatná stránka „Auta“, předvyplnění ve financích, tabulka nastavení | **Zvoleno** |
| B | Rozšířit `zavxus` (typ 3, `sedadel` = id auta) | Zamítnuto – `zavxus` je vázaný na člena + přihlášku, externisté nejdou |
| C | Sazba v `cfg/_cfg.php` | Zamítnuto – uživatel chce sazbu měnit v UI financí |

Vstup na stránku Auta: **ikona 🚗 v seznamu akcí** (vidí každý člen, i nepřihlášený na akci) – rozhodl uživatel.

## Návrh

### Data

```
race_cars
  id            int PK AI
  id_zavod      int NOT NULL            -> zavod.id
  id_driver     smallint NULL           -> users.id  (řidič člen)
  driver_name   varchar(100) NULL       (řidič externista; právě jedno z id_driver / driver_name)
  seats         tinyint NOT NULL        (místa pro spolujezdce, bez řidiče; orientační „plno/volno“)
  note          varchar(255) NULL
  id_created_by smallint NOT NULL       -> users.id (kdo auto vypsal; nese náklady/výnos za externího řidiče)

race_car_people
  id            int PK AI
  id_car        int NOT NULL            -> race_cars.id (smazání auta maže pasažéry)
  id_user       smallint NULL           -> users.id  (pasažér člen)
  name          varchar(100) NULL       (pasažér externista)
  id_added_by   smallint NOT NULL       -> users.id (kdo zápis udělal; platí za externistu)

zavod
  + doprava_km     int NULL             (ujeté km tam+zpět, jedna hodnota pro všechna auta)

settings  (obecná key/value, první použití)
  name  varchar(64) PK
  value varchar(255)
  -> 'fin_km_rate' = '4'
```

Člen smí být na akci nejvýš jednou (jako řidič nebo pasažér). Externisté se neunikátní.

### Stránka Auta (`race_cars.php` + `race_cars_exc.php`)

- Odkaz 🚗 v seznamu akcí (`ct_renderer_races.inc.php`) u akcí s `transport=4`, otevírá se `open_win` jako přihlášky.
- Zobrazí: auta (řidič, obsazeno/míst, poznámka, seznam lidí), pole „km“ a orientační výpočet podílu.
- Akce: Vypsat auto · Zapsat se · Zapsat externistu · Odepsat · Upravit/smazat auto.
- Plné auto: další zápis zablokován (místa = orientační, ale limit se vynucuje).
- Oprávnění:
  - auto upraví/smaže: řidič-člen, `id_created_by`, správci (admin, registrátor, finančník, trenér, vedoucí akce)
  - zápis smaže: dotčený člen, `id_added_by`, řidič auta, správci
  - „trenér“ = `IsLoggedManager()`; `IsLoggedSmallManager()` (vedoucí skupiny) jen u zápisů členů své skupiny.
    *(moje volba)*
  - jiného člena do auta zapíše kdokoli přihlášený (nejčastěji rodič/trenér); kontrola „člen max. 1× na akci“ platí.
  - km zadá: vedoucí akce, registrátor, finančník, admin
- Uzávěrka (rozhodl uživatel): běžní členové vypisují auta a zapisují/odepisují jen **do konce přihlášek**
  (poslední termín přihlášek akce, stejná logika jako otevřenost přihlášky v `us_race_regon.php`).
  Pak je stránka pro ně jen ke čtení; správci mohou upravovat dál (korekce před vyúčtováním).

### Editace akce

`race_edit.php`, `race_new.php`, zobrazení v `common_race.inc.php`: nová volba
„Auta – zápis do konkrétního auta“ (`transport=4`). V přihlášce (`us_race_regon.php`) jen text
„Doprava: zapiš se do auta“ + odkaz na stránku Auta (žádný checkbox).

### Výpočet (předvyplnění Doprava ve `race_finance.inc.php`)

```
sazba   = settings.fin_km_rate  (snapshot do zavod.doprava_sazba při výpočtu – změna sazby nepřepočítá staré akce)
celkem  = km × sazba × počet_aut
N       = počet všech lidí v autech (řidiči + pasažéři, členové i externisté)
podil   = celkem / N
řidič-člen            : + km × sazba − podil
externí řidič         : + km × sazba − podil   → připíše se id_created_by
člen (pasažér/řidič)  : − podil × (1 + počet externistů, které zapsal jako id_added_by)
```

- Zaokrouhlení na celé Kč (finance mají `int amount`). *Volba builderu: běžné zaokrouhlení, rozdíl zaokrouhlení se neřeší.*
- Tlačítko „🚗 Předvyplnit z aut“ je **serverová akce** ve dvou krocích:
  1. Člen v autě, který na akci **není přihlášený**, dostane řádek `zavxus` s `add_by_fin=1`
     (stejně jako `api_race_entry.php`). Tím se objeví v hlavním formuláři financí. Rozhodl uživatel,
     vědomě: člen se pak ukáže jako přihlášený (příznak „F“) i v přihláškách a exportech.
  2. Stránka se znovu načte s předvyplněným polem Doprava na každém řádku. Do tabulky `finance` se nic
     neuloží, dokud finančník neklikne na „Změnit platby“.
- Opakované kliknutí nesmí založit duplicitní `zavxus` (kontrola existence).
- **Klubové příspěvky (🪄 průvodce, pravidla dle `finance_type`)**: krátí se jen záporné částky (platby
  spolujezdců/řidičů za podíl); kladné proplacení řidiči se nekrátí. Kvůli tomu je potřeba v `finance.js`
  odlišit částku z aut od běžné dopravy (např. příznak na řádku / `data-car-transport`).
- Vzorec je v jedné funkci (`common_race_cars.inc.php`), protože ho uživatel bude ladit.
- Znaménko: kladné = připsání, záporné = platba, podle konvence `finance.amount`.

### Nastavení financí

Nová stránka v menu finančníka „Nastavení“ (`fin_settings.php` + `_exc`), zatím jedno pole Sazba Kč/km.
Přístup `IsLoggedFinance() || IsLoggedAdmin()`.

## Necháno builderu

- Přesný layout stránky Auta (tabulka/karty), texty.
- Jak se sazba snapshotuje (sloupec `zavod.doprava_sazba` nebo přímo při uložení km).
- E2E testy (Playwright, `tests/`) – minimálně: zapnutí typu 4, vypsání auta, zápis člena + externisty,
  plné auto, předvyplnění financí se správnými částkami.

## Smazání akce

`race_del_exc.php` (registrátor/admin) při smazání akce provede v tomto pořadí:

1. Všechny nestornované platby akce (`finance.id_zavod = akce AND storno IS NULL`) se stornují přes
   `stornoPayment()` (editor = přihlášený uživatel, poznámka `smazání akce: <název>`, max. 255 znaků).
   Platby se nemažou, jen přestanou započítávat do zůstatků. Claimy se nemění.
2. Smažou se `race_car_people` aut akce a pak `race_cars` akce.
3. Smažou se přihlášky (`zavxus`) a akce samotná.

Potvrzovací dialog „Smazat“ v seznamu akcí na to upozorňuje.

## Změna 2026-11-27: km u auta, řidič bez proplacení

Rozhodl uživatel po prvním demu. **Nahrazuje** části „Data“ (`zavod.doprava_km`), „Výpočet“ a oprávnění „km zadá“ výše.

- **Km u auta:** `race_cars.km INT NULL` (tam+zpět, dle cestovního příkazu). `zavod.doprava_km` zrušeno (větev nebyla nasazena → úprava přímo v migraci 3.5.3.680). Snapshot sazby `zavod.doprava_sazba` zůstává.
- **Kdo zadá km:**
  - do konce 7. dne po akci (konec = `datum2`, jinak `datum`): řidič-člen, u externího řidiče `id_created_by`; dále vedoucí akce, registrátor, finančník, admin *(moje volba)*;
  - potom: jen finančník, admin, vedoucí akce (rozhodl uživatel).
  - Km zadání je samostatné od ostatních úprav auta (ty dál končí uzávěrkou přihlášek pro běžné členy). Celé číslo 0–10000, prázdné = nezadáno.
- **Výpočet podle typu akce (`typ0`):**
  - Závod (Z), Trénink (T): `celkem = Σ km_auta × sazba` přes auta se zadanými km; `N` = lidé v těchto autech (řidiči + pasažéři, i externisté); `podil = celkem / N`. Každý platí `− podil × (1 + jeho externisté)`. **Řidič nic nedostává** (proplácí se cestovním příkazem mimo members). Externí řidič = externista `id_created_by` (platí za něj podíl) *(moje volba)*.
  - Soustředění (S) a ostatní (V, N, J *(moje volba)*): žádný výpočet, všichni členové v autech dostanou dopravu 0 (a záznam `zavxus` add_by_fin jako dřív).
  - Auto bez km: ve výpočtu se nepočítá, jeho lidé mají 0; stránka Auta i finance upozorní „U N aut chybí km.“ *(moje volba)*
- API: km dál mimo API (beze změny endpointů).
- **Sazba u akce (rozhodl uživatel):** `zavod.doprava_sazba` se naplní z `settings.fin_km_rate`, jakmile akce dostane `transport=4` (založení/úprava akce; u starších akcí typu 4 bez sazby při prvním otevření stránky Auta). Na stránce Auta je sazba vždy vidět a mění ji **finančník a admin** (celé číslo 0–100). Změna globální sazby se týká jen nových akcí. 🚗 ve financích sazbu už nesnapshotuje, jen použije sazbu akce; po změně sazby finančník znovu klikne 🚗 a uloží.

## Změna 2026-11-30: odjezd auta, poznámka k zápisu

Rozhodl uživatel (návrh schválen).

- **Odjezd auta:** `race_cars.depart_place VARCHAR(100) NULL` (odkud) a `race_cars.depart_time INT NULL`
  (unix timestamp, kdy – stejná konvence jako `zavod.datum`). Obě nepovinná. Formulář: místo (text),
  datum (`type=date`, předvyplněné dnem akce) a čas (`type=time`); bez času se `depart_time` neukládá.
  Upravuje se spolu s místy a poznámkou auta (tlačítko Upravit, stejná práva). V tabulce sloupec
  **Odjezd** ve tvaru „So 14.3. 6:30, Brno Tesco“.
- **Poznámka k zápisu:** `race_car_people.note VARCHAR(255) NULL`. Volitelné pole u „Zapsat se / člena /
  hosta“; zobrazuje se za jménem kurzívou. Dodatečně ji mění ti, kdo smějí člověka odepsat
  (`race_cars_can_remove_person`), akcí `set_person_note`.
- Migrace 3.5.3.680 nevyšla → sloupce přímo v `CREATE TABLE`.
- **API:** `cars` vrací `depart_place`, `depart_time` (ISO `YYYY-MM-DDTHH:MM` místního času nebo null)
  a u lidí `note`; `car_add`/`car_edit` přijímají `depart_place`, `depart_time`; `enrol` přijímá `note`;
  nový `POST /race/{id}/car/{car_id}/person/{person_id}` mění `note`.

## Změna 2026-11-30: vzhled stránky Auta, mobil

Schválil uživatel podle náhledu. Stránka `race_cars.php` místo tabulky ukazuje karty aut (na telefonu pod sebou,
na počítači v mřížce), má `meta viewport` a vlastní `race_cars.css.php` s barvami z profilu klubu (`$g_colors`).
Hlavní akce „Zapsat se“ (s poznámkou) je vidět hned a skrývá se tomu, kdo už v některém autě je;
„Zapsat někoho jiného“, „Upravit auto, km“, úprava poznámky (✎) a „Vypsat auto“ jsou v rozbalovacích `<details>`.
Logika, oprávnění a akce v `race_cars_exc.php` se nemění. Zbytek aplikace beze změny.
