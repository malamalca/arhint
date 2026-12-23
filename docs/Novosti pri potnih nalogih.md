# Novosti pri potnih nalogih

22. december 2026 · Slovenija · Zasebni sektor

## Kaj se spremeni pri delu

V seznamu označite enega ali več nalogov. V glavi tabele se prikažejo skupinska dejanja. Na voljo so tiskanje, podpis, odobritev, zavrnitev, oddaja obračuna, zaključek, storno in brisanje. Izvedete lahko le dejanje, dovoljeno za vse označene naloge. Če kdo med pregledom spremeni enega izmed njih, se skupinska potrditev ustavi. Ponovno odprite izbor in preverite spremembe.

Tudi pri nalogu brez zneska ostaneta uslužbenec in status v svojih stolpcih. Na obrazcu so vrste prevoza v ločeni skupini pred podatki o vozilu. Izberete lahko več možnosti, na primer lastno vozilo in letalski prevoz.

## Od osnutka do izplačila

1. **Pred odhodom** izpolnite potnika, datum izdaje in poti, namen, opis relacije ter čas odhoda in vrnitve. Označite predlagane vrste prevoza. Pri lastnem ali službenem vozilu vnesite registracijo. Za predujem navedite tudi datum izplačila.
2. **Pri podpisu** preverite predogled. Aplikacija zabeleži uporabnika, čas in različico naloga. To je potrditev z uporabniškim računom. Aplikacija s tem ne ustvari kvalificiranega elektronskega podpisa.
3. **Pri odobritvi** skrbnik preveri pot in načine prevoza ter potrdi, da je pooblaščen. To velja tudi za lastni nalog. Pooblastilo mora zagotoviti delodajalec. Vsebinska sprememba izdanega naloga ga vrne v osnutek za ponovni podpis in odobritev.
4. **Po vrnitvi** preverite dejansko pot in čas. Na odobren nalog vnesite kilometrino, dnevnice in druge stroške ter priložite račune ali navedite sklice na arhiv. Nato oddajte obračun.
5. **Ob zaključku** skrbnik za vsak nalog pregleda postavke, dokazila, predujem in razliko za izplačilo. Vpiše veljavno podlago za povračilo, na primer naziv kolektivne pogodbe ali internega akta, in potrdi pooblastilo. Če podlage niso enake, naloge zaključite ločeno.

## Izračun cestne razdalje

Ob izbiri **Dodaj kilometrino** se v obrazec preneseta čas odhoda in vrnitve. Pri delni vožnji popravite oba časa. Predlagano ceno na kilometer preverite glede na pravila delodajalca. Skrbnik lahko v lokalni konfiguraciji nastavi **Documents.mileageRate**. Če nastavitev ostane prazna, se predlaga davčna meja, ki od [julija 2022](https://www.uradni-list.si/glasilo-uradni-list-rs/vsebina/2022-01-2098?sop=2022-01-2098) znaša 0,43 EUR/km. Ob spremembi razdalje ali cene se predvideni znesek sproti posodobi.

Če opis naloga že vsebuje vrstico z relacijo, jo obrazec predlaga in ob nastavljenem ključu ponudi izračun. V opisu poti navedite od dva do osem postankov v vrstnem redu vožnje. Med kraji uporabite presledka in vezaj, na primer `Ljubljana - Koper - Ljubljana`. Za povratno pot ponovno navedite izhodišče.

Kliknite ikono **Izračunaj razdaljo** desno od polja **Opis poti** in preverite, katere postanke boste poslali. Po potrditvi aplikacija pošlje kraje oziroma naslove ponudniku HeiGIT, nato pa koordinate storitvi openrouteservice za izračun avtomobilske poti. V polje vpisujte le podatke o poti. Ne dodajajte imen zaposlenih, namena obiska ali drugih podatkov iz naloga.

Izračunana razdalja se neposredno vpiše v polje **Razdalja (km)** na desetinko kilometra. Pred shranjevanjem jo preverite. Če je kraj dvoumen, dodajte poštno številko ali državo. Ob obvozu, nedosegljivi storitvi ali manjkajočem ključu lahko vnesete dejansko število kilometrov ročno.

## Stroški in davčni pregled

Ob izbiri **Dodaj strošek** se predlagajo odhod in vrnitev z naloga, količina 1 in valuta EUR. Izberite vrsto stroška. Polje **Tip** se izpolni z nazivom izbrane vrste, ki ga lahko dopolnite.

Pri dnevnici se prikažeta cilj in zajtrk. Predlagana sta Slovenija ter prvo še neobračunano obdobje poti. Preverite državo oziroma mesto in po potrebi popravite predlagani znesek po pogodbi. Pri drugih vrstah se namesto podatkov za dnevnico prikaže sklic na dokazilo. Polja za tečaj, datum in vir se odprejo ob vnosu tuje valute. Pri shranjevanju se podatki skritih skupin ne upoštevajo.

Primer za 32-urno pot po Sloveniji brez vključenega zajtrka je prva dnevnica za 24 ur in druga za preostalih 8 ur. Predlagani davčni meji sta 27,81 EUR in 9,69 EUR.

- **Kilometrina** zahteva odobreno uporabo lastnega vozila, relacijo in čas vožnje znotraj potovanja. Če je dogovorjena cena 0,50 EUR/km, je pri 100 km povračilo 50 EUR. Ob davčni meji 0,43 EUR/km aplikacija posebej prikaže 7 EUR za pregled pri obračunu plače.
- **Dejanski stroški** potrebujejo vrsto in pri povračilu tudi sklic na račun ali zunanji arhiv. Za gorivo je potrebno odobreno službeno vozilo. Odobreni znesek v EUR lahko spremeni skrbnik. Izrecno odobrenih 0 EUR pomeni, da se postavka ne povrne.
- **Tuja valuta** zahteva datum, vir in tečaj v EUR za eno enoto tuje valute. Pri računu za 100 USD in tečaju 0,91 EUR za USD se v seštevek vključi 91 EUR. Shranita se tudi izvirni znesek in valuta.
- **Dnevnice** vnašajte po eno za vsako obdobje 24 ur od odhoda in še eno za preostanek, kadar pripada. Količina je 1. Izberite cilj in označite zajtrk, kadar je vključen v prenočitev. Za dolarske meje uporabite USD in vnesite tečaj. Za tujino je vključena [tabela zneskov od leta 2026](https://www.uradni-list.si/files/RS_-2025-102-03494-OB~P001-0000.PDF#page=1).
- **Pregled pri plači** združuje presežke nad davčnimi mejami in stroške iz kategorije drugih stroškov. Računovodstvo presodi njihovo obravnavo. Posebej preverite terensko delo z vsakodnevnim vračanjem domov, prehrano, poti skozi več držav in morebitna druga povračila za isto obdobje.

Višino pravice preverite glede na [130. člen ZDR-1](https://pisrs.si/api/datoteke/integracije/355729653#page=51) in za delodajalca veljavne podlage. [Davčna uredba v 4.–6. členu](https://pisrs.si/api/datoteke/integracije/358600520#page=3) določa pogoje davčne obravnave. Aplikacija dogovorjenega povračila samodejno ne zniža na davčno mejo. Obračun plače, poročanje in izplačilo ostajajo ločeni opravili.

## Izvoz, storno in hramba

V meniju **Izvoz** so na voljo PDF, XML in **Zgodovina sprememb (JSON)**. Pred zaključkom so v predogledu obračuna vidne tudi kilometrine in stroški. Zgodovina vsebuje posnetke podatkov naloga, postavk in podatke o prilogah.

Izbrišete lahko le neizdan osnutek brez povezanih dokazil, dnevnikov ali postavk. Izdani nalog skrbnik stornira z razlogom. Prilog izdanega naloga ni mogoče prepisati ali odstraniti. Izvoz JSON ne vsebuje datotek računov. Izvirnike, priloge, podatkovno zbirko in varnostne kopije hranite skladno s [pravili hrambe in evidentiranja sprememb v ZDavP-2](https://pisrs.si/pregledPredpisa?id=ZAKO4703).

## Navodila za skrbnika

1. Pred nadgradnjo varnostno kopirajte zbirko in priloge. V korenu aplikacije izvedite `bin/cake migrations migrate -p Documents`. Po nadgradnji osvežite predpomnilnik sheme. Preverite tudi prilagojene predloge PDF in XML.
2. Preverite odprte stare naloge ter dopolnite podatke o prevozu, kategorijah, dokazilih in tečajih. Migracija ne rekonstruira starih podpisov in sprememb. Pred prvo spremembo obstoječega naloga se zabeleži njegovo dotedanje stanje.
3. Za izračun razdalje pridobite ključ [HeiGIT](https://account.heigit.org/) z dostopom do [Photon](https://ask.openrouteservice.org/t/deprecating-geocoding-service-pelias-in-favour-of-photon/8276) in [openrouteservice](https://ask.openrouteservice.org/t/deprecating-api-openrouteservice-org-in-favour-of-api-heigit-org/7912/). Preverite omejitve paketa in pravila za posredovanje naslovov zunanjemu ponudniku.
4. Na strežniku nastavite okoljsko spremenljivko `ORS_API_KEY`. V [vzorčni konfiguraciji](../config/app_local.example.php) je prikazana tudi možnost vnosa v zasebno datoteko `config/app_local.php`. Dejanskega ključa ne vključujte v repozitorij.

```php
'ORS_API_KEY' => env('ORS_API_KEY', ''),
```

[Prvotni pregled skladnosti](Pregled%20skladnosti%20potnih%20nalogov.md) opisuje ugotovitve pred nadgradnjo in pravne vire.
