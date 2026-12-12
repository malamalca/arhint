# Pregled sistema dvostavnega knjigovodstva

11. 12. 2026

Sistem knjiži pravilno v osnovnih tokovih (temeljnice, zaključevanje, zaklep, izpisi), Pregled je našel 3 napake, ki so dale napačne številke ali dovolile dostop, ki ga ne bi smel, manjkajočo samoobdavčitev in 8 manjših nedoslednosti. Napake in samoobdavčitev so popravljene (11. 12. 2026), nedoslednosti razen kontnega načrta po podjetjih pa 12. 12. 2026. Pregledana je koda v plugins/Expenses, zakonodaja pa pri DDV, amortizaciji, DDPO in hrambi.

## Napake

Vse so popravljene in pokrite s testi. Točka 3 je bila napačna ugotovitev.

| # | Težava | Posledica | Kje | Stanje |
| --- | --- | --- | --- | --- |
| 1 | Odprte postavke seštevajo knjižbe od leta 1900, vključno z otvoritveno temeljnico. Ta pa že prenese lansko stanje partnerja. | Po otvoritvi novega leta so vse lanske odprte postavke prikazane dvakrat. | Ledger::openItems | Popravljeno: odprte postavke začnejo pri zadnji otvoritveni temeljnici. |
| 2 | Otvoritvena temeljnica združi stanja po kontu in partnerju, brez številke dokumenta in zapadlosti. | V novem letu se plačilo lanskega računa ne zapre z računom; vse lanske postavke so »brez dokumenta«. | FiscalYear::openingLines | Popravljeno: otvoritev prenaša terjatve in obveznosti po dokumentih z zapadlostjo. |
| 3 | ~~V kontnem načrtu ni konta 2602 (obračunani DDV 5 %).~~ | Napačna ugotovitev: konti 1602, 1605, 2602 in 2605 so v kontnem načrtu in v bazi. | AccountsSeed | Ni bilo napake. |
| 4 | Pravica do urejanja in brisanja posamezne knjižbe ne preveri podjetja. | Uporabnik drugega podjetja lahko z ID-jem knjižbe ureja ali briše knjižbe tujega osnutka ali doda knjižbo v tujo temeljnico. | BookingOrderEntryPolicy, BookingOrderEntriesController | Popravljeno: knjižba mora pripadati temeljnici podjetja, urejati in brisati je mogoče samo v osnutku. |

Manjkala je tudi **samoobdavčitev** (obrnjena davčna obveznost, 76. člen ZDDV-1). Zdaj predlog knjižbe prejetega računa iz tujine brez DDV doda 22 % vstopnega DDV na 1605 v breme in obračunanega na 2605 v dobro; obračun DDV ga prikaže v posebni vrstici. Pri uvozu blaga izven EU DDV obračuna carina, zato ti vrstici odstrani; pri storitvah z nižjo stopnjo popravi znesek.

## Nedoslednosti

Popravljenih je 7 od 8 (12. 12. 2026).

| # | Težava | Posledica | Kje | Stanje |
| --- | --- | --- | --- | --- |
| 1 | Imena modelov niso enotna. Obrazec za knjižbo shrani »Invoices«, »BankStatements«, »TravelOrders«, knjiženje z računa ali izpiska pa »Invoice«, »BankStatementEntry«, »TravelOrder«. | Račun, povezan prek obrazca za knjižbo, je prikazan kot neknjižen in ga je mogoče knjižiti dvakrat. Pravilo, ki preveri obstoj povezanega dokumenta, za imena »Invoice« ne deluje. | BookingOrderEntriesTable::buildRules, BookingOrderEntriesController | Popravljeno: povsod imena entitet (Invoice, Document, TravelOrder, BankStatementEntry), migracija obstoječih knjižb, temeljnic in pravil. Ob tem popravljena pravila za knjiženje, ki zaradi istih imen niso nikoli ujela računa. |
| 2 | Pravice za temeljnico niso usklajene: osnutek ureja samo avtor (ali root), zaključi pa ga lahko tudi administrator. Na strani za knjiženje računa pa lahko knjižbe v tuj osnutek doda vsak uporabnik podjetja. | Pravila so odvisna od tega, kje uporabnik knjiži. | BookingOrderPolicy, BookingOrdersController::links | Popravljeno: osnutek in njegove knjižbe ureja, zaključi ali izbriše avtor ali administrator, tudi pri knjiženju z računa ali izpiska. |
| 3 | Knjižba lahko po delnem popravku dobi znesek v breme in v dobro hkrati. Preverjanje gleda samo poslano polje. | Knjižba z obema stranema, kar ni pravilno. | BookingOrderEntriesTable::validationDefault | Popravljeno: pravilo preveri celotno knjižbo. |
| 4 | Knjižiti je mogoče na sintetične konte (npr. 12, 47), ne samo na analitične. | Izkaz poslovnega izida in DDV lahko tak znesek uvrstita v napačno postavko. | BookingOrderEntriesTable::buildRules | Popravljeno: dovoljeni so samo konti brez podkontov. |
| 5 | Partner na kontih terjatev in obveznosti (12x, 22x) ni obvezen. | Knjižba manjka v saldakontih in odprtih postavkah. | BookingOrderEntriesTable | Popravljeno: na kontih 12x in 22x je partner obvezen. |
| 6 | Številka temeljnice se dodeli že osnutku. Izbrisan osnutek pusti luknjo v številčenju, sprememba datuma v drugo leto pa ohrani letnico starega leta. | Neprekinjenost številčenja temeljnic ni zagotovljena. | BookingOrdersTable::beforeRules | Popravljeno: številka se dodeli ob zaključitvi po letu datuma knjiženja; oštevilčene temeljnice ni mogoče izbrisati ali prestaviti v drugo leto. |
| 7 | Kartica in bruto bilanca začneta začetno stanje na 1. 1. leta datuma »od«. Pri obdobju čez novo leto pa seštejeta lanske knjižbe in otvoritveno temeljnico. | Dvojno stanje pri izpisu čez dve leti. | Ledger::card, Ledger::trialBalance | Popravljeno: otvoritev znotraj obdobja se pri kartici, bruto bilanci in saldih partnerjev izpusti. |
| 8 | Kontni načrt nima podjetja (owner_id), skupen je vsem podjetjem v aplikaciji. | Pri več podjetjih si delijo konte; za eno podjetje ni težave. | AccountsTable | Ni popravljeno: za eno podjetje ni potrebno, poseg pa je velik (kontni načrt, iskanje po kodah). |

## Skladnost z zakonodajo

Večina pravil je v sistemu upoštevana. Viri so večinoma strani FURS, SPOT in strokovni portali; pred oddajo napovedi preveri veljavno besedilo na PISRS.

| Področje | Pravilo | Stanje v sistemu |
| --- | --- | --- |
| Obdobje DDV | Mesečno, četrtletno, če promet v preteklem letu ni presegel 210.000 EUR; DDV-O do zadnjega delovnega dne naslednjega meseca (ZDDV-1, 88. in 89. člen). Sprememb z ZDDV-1O (Ur. l. 104/2024) nisem preveril. | Podprta sta oba obdobja. Opomnika za rok ni. |
| Stopnje DDV | 22 %, 9,5 % in 5 %. | Upoštevano (konti 1600–1605, 2600–2605). |
| Samoobdavčitev | Prejemnik storitve iz EU obračuna DDV sam in ga hkrati odbije (76. člen ZDDV-1). | Podprta pri prejetih računih iz tujine (22 %). |
| Odbitek vstopnega DDV | Sistem račun uvrsti v obdobje po datumu izdaje. Pravica do odbitka je vezana na prejem računa; ali je datum izdaje zadosten približek, nisem preveril. | Račun, izdan konec meseca in prejet v naslednjem, lahko pade v napačno obdobje. |
| Začetek amortizacije | Prvi dan naslednjega meseca, ko je sredstvo na razpolago za uporabo (SRS 1). | Upoštevano: od meseca po datumu začetka uporabe. |
| Davčno priznane stopnje | Največ 20 % za opremo in vozila, 50 % za računalniško opremo; samo enakomerna metoda (ZDDPO-2, 33. člen). | Računovodska stopnja je lahko višja. Sistem na to ne opozori; nepriznani del je treba ročno upoštevati v DDPO. |
| Davek od dohodkov pravnih oseb | 22 % za leta 2024–2028 (64. člen ZORZFS), sicer 19 %. | Sistem davka ne računa; vneseš ga iz obračuna DDPO. Ustrezno. |
| Hramba | Računi 10 let po koncu leta (86. člen ZDDV-1), nepremičnine 20 let. | Zaključenih temeljnic ni mogoče brisati. Brisanja računov nisem pregledal. |
| Številčenje temeljnic | Zakonske zahteve za neprekinjeno številčenje temeljnic nisem našel; zahtevano je za račune. | Številka se dodeli ob zaključitvi, zato izbrisani osnutki ne puščajo lukenj. |

## Predlagani vrstni red popravkov

1. ~~Pravice knjižb (napaka 4).~~ Narejeno.
2. ~~Odprte postavke in otvoritev po dokumentih (napaki 1 in 2).~~ Narejeno.
3. ~~Konto 2602 (napaka 3).~~ Ni bilo potrebno.
4. ~~Samoobdavčitev in vključitev v obračun DDV.~~ Narejeno.
5. ~~Enotna imena modelov (nedoslednost 1).~~ Narejeno.
6. ~~Pravila za knjižbo (nedoslednosti 3–5).~~ Narejeno.
7. ~~Številka temeljnice ob zaključitvi (nedoslednost 6).~~ Narejeno.
8. ~~Kartica in bruto bilanca po letih, pravice temeljnic (nedoslednosti 7 in 2).~~ Narejeno.
9. Kontni načrt po podjetjih (nedoslednost 8), če bo aplikacija vodila več podjetij.

## Viri

- [Predložitev DDV-O: roki in obdobja (racunovodstvo.net)](https://www.racunovodstvo.net/tabelice/4/predlozitev-obracuna-ddv-o-roki-obdobje-porocanja-posebnosti)
- [Davek na dodano vrednost (FURS)](https://www.fu.gov.si/davki_in_druge_dajatve/podrocja/davek_na_dodano_vrednost_ddv)
- [ZDDV-1, 76. člen (racunovodstvo.net)](https://www.racunovodstvo.net/zakonodaja/zddv/76-clen)
- [ZDDV-1, 86. člen (racunovodstvo.net)](https://www.racunovodstvo.net/zakonodaja/zddv/86-clen)
- [ZDDPO-2, 33. člen (racunovodstvo.net)](https://www.racunovodstvo.net/zakonodaja/zddpo/33-clen)
- [Davek od dohodkov pravnih oseb (FURS)](https://www.fu.gov.si/davki_in_druge_dajatve/podrocja/davek_od_dohodkov_pravnih_oseb_ddpo)
- [Splošno o davkih (SPOT)](https://spot.gov.si/sl/teme/splosno-o-davkih)
- [Slovenski računovodski standardi 2024 (gov.si)](https://www.gov.si/assets/ministrstva/MGTS/Dokumenti/DNT/Slovenski-racunovodski-standardi-2024.pdf)
- [Kdaj začeti z amortiziranjem (Unija)](https://unija.com/sl/kdaj-pravilno-zaceti-z-amortiziranjem/)
