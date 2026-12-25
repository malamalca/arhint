# Obračuni plač

## Nadgradnja

Za posamezno okolje zaženi `php bin/cake.php migrations migrate --plugin Payrolls`. Migracija `20261225180000` uvede enoličnost po podjetju, obdobju in vrsti. Če odkrije podvojene obračune, se pred spremembo tabel ustavi. Dvojnike je treba pregledati skupaj s pripadajočimi temeljnicami.

- Pri starejših osnutkih izberi **Preračunaj** in pred izvozom preveri zneske. Preračun posodobi obstoječe liste. Če manjka upravičenec, ustvari nov osnutek s pravilnimi podatki o zaposlitvi.
- Migracija ne spreminja že izračunanih zneskov in obstoječih temeljnic. Pri starejših knjiženih obračunih preveri že oddane obrazce in izplačila, posebej doplačila do najnižje osnove in presežke zimskega regresa.
- Predhodna knjiženja drugih dohodkov nimajo podatka o dejanskem nakazilu. Za že izvedena izplačila po preverjanju označi **Potrdi izplačilo** po časovnem vrstnem redu.
- Novi PDF-ji se izročijo prek dejanj Payrolls. Morebitne stare datoteke v skupnem imeniku TMP ostanejo predmet obstoječega čiščenja poročil.

## Obračun in izplačilo

Vrsta obračuna je po nastanku list zaklenjena. Sprememba datuma izplačila ali ur v glavi preračuna liste v isti transakciji. Če se je spremenil fond ur, preveri tudi že vnesene ure na listah. Če so se od pregleda spremenili podatki zaposlenih, stopnje ali prejšnja izplačila, izvoz in knjiženje osnutka zahtevata nov preračun.

Pri zimskem regresu vpiši datum prenehanja zaposlitve tudi pri neaktivnih delavcih. Polni mesec šteje kot dvanajstina, nepolni mesec pa sorazmerno koledarskim dnevom v tem mesecu. Pri upravičencih do izjeme za krajši delovni čas označi ustrezno polje zaposlenega. Ob spremembah delovnega časa med letom preveri znesek ročno, saj evidenca hrani eno tedensko obveznost.

Knjiženje ustvari osnutek temeljnice v Expenses. Pri drugih dohodkih **Potrdi izplačilo** uporabi samo po dejanskem nakazilu na navedeni datum. Potrditev zaklene obračun in se upošteva pri naslednjih izplačilih. Oprostitev prispevkov za zimski regres se vodi po letu upravičenosti, skupna dohodninska meja pa po letu izplačila. [ZPZR, členi 2–5](https://pisrs.si/pregledPredpisa?id=ZAKO9359)

Izvoz VD 1151 razdeli zimski regres in poslovno uspešnost na 1112 in 1111. Pri presežku ali nagradi potrdi pogoje za poslovno uspešnost samo, če so izpolnjeni. V nasprotnem primeru je treba presežek obravnavati ločeno na VD 1150/1109. Tega drugega obrazca vtičnik ne ustvari. [Navodilo FURS za leto 2026](https://www.fu.gov.si/novica/zimski_regres_se_od_leta_2026_poroca_na_vd_1151-585680/)

## Nastavitve

Pod `Payrolls.rates` so ključi datumi začetka veljavnosti v obliki `YYYY-MM-DD`. Osnovni primer oblike podatkov je v [Rates.php](src/Lib/Rates.php). Stopnje prispevkov se dopolnjujejo po imenih. Lestvico in seznam olajšav za otroke zamenjaj v celoti.

- Za vsako leto posebej vnesi `tax_brackets` (spodnja meja, odstotek, objavljeni fiksni del), `general_allowance`, `increased_allowance` (constant, coefficient, limit), `children`, `child_step`, `child_special_needs` in `other_dependent`. Preveri tudi minimalno plačo, regres, OZP ter najnižjo osnovo po datumih veljavnosti.
- Za poslovno uspešnost nastavi `Payrolls.rates.YYYY-MM-DD.bonus_tax_free_cap` na preverjeno skupno mejo. Brez nastavitve kalkulator opozori in obdavči celotno poslovno uspešnost.
- Vgrajena dohodninska lestvica pokriva leto 2026. Podatki za naslednje leto v testih so izmišljeni testni podatki.

## Preverjanje

Uporabi ločeno testno bazo. Hkratni zagoni PHPUnit na isti bazi lahko posegajo v iste testne tabele.

```sh
php vendor/bin/phpunit plugins/Payrolls/tests/TestCase plugins/Expenses/tests/TestCase/Lib/PayrollTest.php plugins/Expenses/tests/TestCase/Lib/RekImportTest.php plugins/Expenses/tests/TestCase/Controller/PayrollControllerTest.php
php vendor/bin/phpstan analyse plugins/Payrolls/src plugins/Expenses/src/Lib/RekImport.php
```

Testi preverijo tudi XML ob priloženih shemah XSD in ponovni uvoz v Expenses. Potrditev v eDavkih in pri banki ostane ločen korak.
