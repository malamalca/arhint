# Pregled sistema dvostavnega knjigovodstva

11. 12. 2026

Sistem knjiži pravilno v osnovnih tokovih (temeljnice, zaključevanje, zaklep, izpisi), vendar ima 4 napake, ki dajo napačne številke ali dovolijo dostop, ki ga ne bi smel, in 8 manjših nedoslednosti. Pregledana je koda v plugins/Expenses, zakonodaja pa pri DDV, amortizaciji, DDPO in hrambi.

## Napake

Te štiri je treba popraviti, preden se sistem uporablja za pravo leto.

| # | Težava | Posledica | Kje |
| --- | --- | --- | --- |
| 1 | Odprte postavke seštevajo knjižbe od leta 1900, vključno z otvoritveno temeljnico. Ta pa že prenese lansko stanje partnerja. | Po otvoritvi novega leta so vse lanske odprte postavke prikazane dvakrat. | Ledger::openItems |
| 2 | Otvoritvena temeljnica združi stanja po kontu in partnerju, brez številke dokumenta in zapadlosti. | V novem letu se plačilo lanskega računa ne zapre z računom; vse lanske postavke so »brez dokumenta«. | FiscalYear::openingLines |
| 3 | V kontnem načrtu ni konta 2602 (obračunani DDV 5 %), predlog izdanega računa pa ga išče. | Izdani račun s 5 % DDV dobi vrstico brez konta; obračun DDV te vrstice ne zajame. | AccountsSeed, InvoiceBooking::vatSuffix |
| 4 | Pravica do urejanja in brisanja posamezne knjižbe ne preveri podjetja. | Uporabnik drugega podjetja lahko z ID-jem knjižbe ureja ali briše knjižbe tujega osnutka ali doda knjižbo v tujo temeljnico. | BookingOrderEntryPolicy, BookingOrderEntriesController |

Manjka tudi **samoobdavčitev** (obrnjena davčna obveznost, 76. člen ZDDV-1). Prejeti račun iz EU ali tujine knjiži samo neto znesek na 221/222. Ne knjiži pa hkrati obračunanega in vstopnega DDV, zato tak nakup manjka tudi v obračunu DDV. Za zdaj ga je treba dodati ročno (vstopni DDV 160x v breme in obračunani 260x v dobro, enak znesek).

## Nedoslednosti

| # | Težava | Posledica | Kje |
| --- | --- | --- | --- |
| 1 | Imena modelov niso enotna. Obrazec za knjižbo shrani »Invoices«, »BankStatements«, »TravelOrders«, knjiženje z računa ali izpiska pa »Invoice«, »BankStatementEntry«, »TravelOrder«. | Račun, povezan prek obrazca za knjižbo, je prikazan kot neknjižen in ga je mogoče knjižiti dvakrat. Pravilo, ki preveri obstoj povezanega dokumenta, za imena »Invoice« ne deluje. | BookingOrderEntriesTable::buildRules, BookingOrderEntriesController |
| 2 | Pravice za temeljnico niso usklajene: osnutek ureja samo avtor (ali root), zaključi pa ga lahko tudi administrator. Na strani za knjiženje računa pa lahko knjižbe v tuj osnutek doda vsak uporabnik podjetja. | Pravila so odvisna od tega, kje uporabnik knjiži. | BookingOrderPolicy, BookingOrdersController::links |
| 3 | Knjižba lahko po delnem popravku dobi znesek v breme in v dobro hkrati. Preverjanje gleda samo poslano polje. | Knjižba z obema stranema, kar ni pravilno. | BookingOrderEntriesTable::validationDefault |
| 4 | Knjižiti je mogoče na sintetične konte (npr. 12, 47), ne samo na analitične. | Izkaz poslovnega izida in DDV lahko tak znesek uvrstita v napačno postavko. | BookingOrderEntriesTable::buildRules |
| 5 | Partner na kontih terjatev in obveznosti (12x, 22x) ni obvezen. | Knjižba manjka v saldakontih in odprtih postavkah. | BookingOrderEntriesTable |
| 6 | Številka temeljnice se dodeli že osnutku. Izbrisan osnutek pusti luknjo v številčenju, sprememba datuma v drugo leto pa ohrani letnico starega leta. | Neprekinjenost številčenja temeljnic ni zagotovljena. | BookingOrdersTable::beforeRules |
| 7 | Kartica in bruto bilanca začneta začetno stanje na 1. 1. leta datuma »od«. Pri obdobju čez novo leto pa seštejeta lanske knjižbe in otvoritveno temeljnico. | Dvojno stanje pri izpisu čez dve leti. | Ledger::card, Ledger::trialBalance |
| 8 | Kontni načrt nima podjetja (owner_id), skupen je vsem podjetjem v aplikaciji. | Pri več podjetjih si delijo konte; za eno podjetje ni težave. | AccountsTable |

## Skladnost z zakonodajo

Večina pravil je v sistemu upoštevana; manjkata samoobdavčitev in konto za DDV 5 %. Viri so večinoma strani FURS, SPOT in strokovni portali; pred oddajo napovedi preveri veljavno besedilo na PISRS.

| Področje | Pravilo | Stanje v sistemu |
| --- | --- | --- |
| Obdobje DDV | Mesečno, četrtletno, če promet v preteklem letu ni presegel 210.000 EUR; DDV-O do zadnjega delovnega dne naslednjega meseca (ZDDV-1, 88. in 89. člen). Sprememb z ZDDV-1O (Ur. l. 104/2024) nisem preveril. | Podprta sta oba obdobja. Opomnika za rok ni. |
| Stopnje DDV | 22 %, 9,5 % in 5 %. | Manjka konto 2602 (napaka 3). |
| Samoobdavčitev | Prejemnik storitve iz EU obračuna DDV sam in ga hkrati odbije (76. člen ZDDV-1). | Ni podprta (glej Napake). |
| Odbitek vstopnega DDV | Sistem račun uvrsti v obdobje po datumu izdaje. Pravica do odbitka je vezana na prejem računa; ali je datum izdaje zadosten približek, nisem preveril. | Račun, izdan konec meseca in prejet v naslednjem, lahko pade v napačno obdobje. |
| Začetek amortizacije | Prvi dan naslednjega meseca, ko je sredstvo na razpolago za uporabo (SRS 1). | Upoštevano: od meseca po datumu začetka uporabe. |
| Davčno priznane stopnje | Največ 20 % za opremo in vozila, 50 % za računalniško opremo; samo enakomerna metoda (ZDDPO-2, 33. člen). | Računovodska stopnja je lahko višja. Sistem na to ne opozori; nepriznani del je treba ročno upoštevati v DDPO. |
| Davek od dohodkov pravnih oseb | 22 % za leta 2024–2028 (64. člen ZORZFS), sicer 19 %. | Sistem davka ne računa; vneseš ga iz obračuna DDPO. Ustrezno. |
| Hramba | Računi 10 let po koncu leta (86. člen ZDDV-1), nepremičnine 20 let. | Zaključenih temeljnic ni mogoče brisati. Brisanja računov nisem pregledal. |
| Številčenje temeljnic | Zakonske zahteve za neprekinjeno številčenje temeljnic nisem našel; zahtevano je za račune. | Luknje so mogoče (nedoslednost 6); priporočeno je popraviti zaradi sledljivosti. |

## Predlagani vrstni red popravkov

1. Pravice knjižb: preverjanje podjetja v BookingOrderEntryPolicy (napaka 4).
2. Odprte postavke računati od 1. 1. leta (z otvoritvijo), otvoritev pa za 12x in 22x prenaša po dokumentih z zapadlostjo (napaki 1 in 2).
3. Konto 2602 v kontni načrt in na lokalno bazo (napaka 3).
4. Samoobdavčitev pri prejetih računih iz EU in tujine ter vključitev v obračun DDV.
5. Enotna imena modelov in migracija obstoječih knjižb (nedoslednost 1).
6. Pravila za knjižbo: samo analitični konti, partner na 12x/22x, ena stran zneska (nedoslednosti 3–5).
7. Številka temeljnice ob zaključevanju namesto ob nastanku osnutka (nedoslednost 6).
8. Začetno stanje kartice in bruto bilance po letih (nedoslednost 7); usklajene pravice temeljnic (nedoslednost 2).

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
