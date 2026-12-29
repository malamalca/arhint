# Pregled vtičnika CDE

## Stanje po popravkih 28. 12. 2026

Spremembe so v delovni kopiji. Oznaka **urejeno** pomeni, da je sprememba izvedena v kodi. Prvotni pregled in komentar pod njim opisujeta stanje pred popravki. Številke vrstic iz pregleda so se spremenile.

### Pomembnejše napake

| Št. | Stanje | Kaj je popravljeno in kako se preveri |
|---|---|---|
| N1 | Urejeno | `Register` pri izginulem izvozu primerja kontrolno vsoto zadnje revizije, fazo, stroko in končnico. Ob ujemanju register predlaga novo pot. Uporabnik jo potrdi na stari kartici. Če je pregled novo pot že registriral, lahko `saveMetadata()` v isti transakciji odstrani nedotaknjeno samodejno kartico brez revizij in povezav na vir. Ročno ustvarjene ali urejene kartice ostanejo zaščitene. Test preveri obe poti in ohranitev ID-ja ter R01. |
| N2 | Urejeno | Po vrnitvi, zavrnitvi ali umiku iz obeh seznamov je mogoče enako vsebino z istim namenom oddati v nov pregled. Nastane nova revizija z lastno sledjo. Podvojitev med pregledom ali ob veljavni izdaji ima svoje sporočilo. Test preveri ponovne oddaje do R04. |
| N3 | Urejeno | Kartica pri nedostopni referenci, viru ali odgovorni osebi ponudi ohranitev obstoječe vrednosti. Manjkajoče polje ne spreminja podatka. Izrecna prazna izbira ga izbriše. Test preveri ohranitev in izbris vseh treh polj. |
| N4 | Urejeno | Napaka branja posamezne datoteke počisti njeno kontrolno vsoto, jo označi za ponovitev in v registru pokaže pot pooblaščenim uporabnikom. Ostali izvozi se shranijo. Nepopoln seznam mape še vedno prekine pregled. Po treh zaporednih napakah povezave se pregled ustavi z napako, ohrani prejšnji indeks in čakajočo zahtevo za polni pregled. Testa preverita zavrnjene datoteke (HTTP 503) in izpad povezave. |
| N5 | Urejeno, koda napake na NAS ni preverjena | Kot obstoječo datoteko portal prepozna kodi 414 in 1805. Slednjo za nalaganje brez `overwrite` navaja dokumentacija Synology. Ob taki napaki pri shranjevanju revizije ali prve kopije izdaje `Workflow` obstoječo datoteko sprejme le ob enaki velikosti in SHA-256. Ob razliki se zapis razveljavi, sporočilo navede relativno pot za uskladitev. Testi preverijo ujemanje in razhajanje, zavrnitev razhajanja z obema kodama. |
| N6 | Urejeno | Obstoječe povezave do neaktivnega projekta so za upravičene člane samo za branje. Portal zavrne pisanje, `cde scan` projekt izpusti. Test preveri neposredni ogled, zavrnitev zahtev POST in preskok v ukazni vrstici. |
| N7 | Urejeno | Filter v `element/register.php` uporablja niz `$item->path`. Test odpre Modele in iskanje z datoteko `12345` v korenu WIP. |
| N8 | Urejeno | `Integrity` obravnava napake HTTP pri prenosu in popisu map. Zapiše prizadeto pot, po treh zaporednih napakah HTTP pa označi pregled kot nepopoln. Test ob eni nedosegljivi reviziji preveri še tri uspešne prenose. |
| N9 | Urejeno po dogovoru | Po preklicu novejše objave se pokaže opozorilo s številko revizije. Vodja mora posebej potrditi objavo starejše deljene revizije. Strežnik znova preveri številko novejše objave. Za gradnjo zahteva še ločeno dovoljenje. Test preveri obe manjkajoči potrditvi in uspeh z obema. |
| N10 | Urejeno | Izklopljena faza ohrani nastavitve v `disabled_stages`. Če ima trenutne izdaje, portal izklop zavrne in predlaga stanje »zaključena«. Test preveri obnovitev izvoznih map in izključene stroke GEO ter zaščito faze z izdajo. Že izgubljenih starih nastavitev ni mogoče samodejno rekonstruirati. |

### Manjše napake

| Št. | Stanje | Kaj je popravljeno |
|---|---|---|
| M1 | Urejeno | Stabilnost se meri od prvega lokalnega opažanja nespremenjene velikosti in časa spremembe. Preizkušeno tudi s časom NAS v prihodnosti. |
| M2 | Urejeno | Register pred oddajo pri podvojenem imenu izdaje prikaže pot drugega dokumenta. Ciljno ime ostane enolično. Za izdajo obeh je treba enega preimenovati in ponovno povezati. |
| M3 | Urejeno, koda napake na NAS ni preverjena | Nalaganje z odgovorom 414 ali 1805 sporoči, da datoteka na cilju že obstaja. Običajno nalaganje v WIP ostane brez prepisovanja. |
| M4 | Urejeno | Sličice dobijo ločen dogodek `thumbnail`, odprti predogledi PDF in slik pa `preview`. Test preveri ločena števca v dnevniku. |
| M5 | Urejeno | Po poteku pete rezervacije obvestilo dobi stanje `failed`. Test simulira prekinjen postopek in preveri, da šesto sporočilo ni poslano. |
| M6 | Urejeno | Neveljavna povezava projekta v načrtu SMB dobi izklopljen zapis brez pravic. Agent lahko umakne prejšnje dodelitve in obdela druge projekte. Če so neveljavni vsi projekti podjetja, na primer zaradi napačnega naslova NAS ali korenske mape, portal načrt zavrne in obstoječi dostopi ostanejo. To velja tudi za podjetje z enim samim projektom. Test preveri oba primera. |
| M7 | Urejeno | Agent izpusti dodelitev za nedovoljeno fazo in napako pripiše projektu. Manjkajoča že upokojena skupina ne ustavi drugih odvzemov. Druge napake pri umiku skupin iz odstranjenih projektov javi po obdelavi. Nadzor veljavnosti poti, podjetja in korena ostane obvezen. |
| M8 | Urejeno | `Issue` pri starejših zapisih preveri manjkajočo kodo namena in dovoljeno uporabo. Obrazec za ponovno oddajo izpusti `unset()` za `null`. |
| M9 | Urejeno | Zunaj registra, zgodovine in arhiva poizvedba izbere zadnje revizije za preglede in samo tiste trenutne izdaje, ki jih zavihek potrebuje. Vpliv na velikih projektih ni izmerjen. |
| M10 | Urejeno | Gumb za ročni pregled shrani zahtevo `scan_requested`. Naslednji zagon `cde scan` preveri tudi vsebino z nespremenjenimi metapodatki. Test preveri čakalno vrsto, spremenjeno kontrolno vsoto in zaključek zahteve. |
| M11 | Urejeno | Novi ukaz `cde relocate` preveri staro povezavo, ciljne mape in zaščitene revizije. Privzeto samo preverja. Z `--apply` posodobi povezavo projekta, ponastavi indeks in izklopi samodejni SMB. Test preveri zavrnitev napačne poti ali vsebine in uspešno selitev. Račune na drugem strežniku je treba posebej preveriti in povezati. [Postopek selitve](../plugins/Cde/README.md#moving-a-linked-project) |

### Odločitve in namestitev

- **Potrjevanje lastne oddaje je nastavljivo.** V nastavitvah faz in strok lahko skrbnik za posamezen projekt zahteva drugo osebo za odobritev deljenja, neposredno objavo in objavo po deljenju. Nastavitev je privzeto izklopljena. Preizkušeni sta obe možnosti.
- **Koš hrani več kopij.** Ob ponovnem premiku istega imena se nova kopija shrani v enolično podmapo. Obnovitev izbrane kopije upošteva prvotno pot in ne prepiše datoteke v WIP. Trajno brisanje ostaja zunaj portala.
- **Poimenovanje je usklajeno.** Navodila za NAS, glavni README vtičnika in vmesnik uporabljajo »Team and permissions«.

Pred uporabo nove kode je treba na ciljni bazi izvesti `bin/cake migrations migrate -p Cde` za migracijo `20261228180000_AddCdeRecoverySettings`. Posodobiti je treba [agenta NAS](../plugins/Cde/nas/README.md) iz [paketa ZIP](../plugins/Cde/nas/Cde-Synology-Sync.zip) ter ohraniti njegovo konfiguracijo in stanje. Za zahteve ročnega pregleda mora teči časovnik `cde scan` ali ustrezen zagon iz ukazne vrstice.

### Preverjanje po popravkih

| Preverjanje | Rezultat |
|---|---|
| PHPUnit CDE, PHP 8.5.8, ločena začasna MariaDB, simuliran File Station | 51 uspešnih testov, 8.381 preverjanj. Po dopolnitvi N4, N5, M3 in M6 v običajni testni bazi: 52 testov, 8.740 preverjanj |
| Agent NAS s simuliranim DSM | 11 uspešnih testov |
| `node plugins/Cde/tests/ifc.mjs` | Uspešno |
| PHPStan za `plugins/Cde/src` | Brez napak |
| PHPCS za `src`, `templates` in `tests` vtičnika | Brez napak in opozoril |

Migracija je bila preizkušena na začasni bazi. Namestitev na ciljno bazo in NAS, dejanske pravice DSM, preverjanje v brskalniku in obremenitveni preizkusi niso bili izvedeni.

## Prvotni pregled pred popravki

Datum: 28. 12. 2026. Pregledana je delovna kopija na veji `master` (zadnja potrditev `712dfad6` in nepotrjene spremembe), stanje ob približno 17:20.

> **Komentar ob ponovnem preverjanju, 28. 12. 2026 ob 17:28** — Pregled večinoma drži. Pri N1 zgodovina ostane pri starem dokumentu in je v določenih okoliščinah mogoče obnoviti povezavo brez posega v bazo. Pri M1 je zamik začasen, pri M4 se je oznaka vmes že spremenila. [Presoja posameznih ugotovitev](#komentar-k-ugotovitvam) je na koncu dokumenta.

## Povzetek

Osnovni potek (oddaja, pregled, deljenje, objava, umik) deluje, vsi testi vtičnika uspejo. Napake so predvsem na robovih: pri premikih datotek, umikih, prekinjenih prenosih in spremembah nastavitev. Najbolj nujne so štiri:

1. Ko se izvoz premakne v drugo mapo, dokument izgubi povezavo z zgodovino in je prek portala ni mogoče obnoviti (N1).
2. Pomotoma umaknjene ali zavrnjene revizije ni mogoče znova izdati z isto vsebino in istim namenom (N2).
3. Urejanje kartice dokumenta lahko brez opozorila izbriše referenco, vir ali odgovornega projektanta (N3).
4. En neberljiv izvoz ustavi osveževanje registra za ves projekt (N4).

Varnostne luknje, ki bi uporabniku razkrila datoteke druge stroke, faze ali projekta, nisem našel. Najbližje temu je N6: neaktiven projekt ostane članom dostopen prek neposrednih povezav.

### Kako brati oznake

- **Potrjeno:** vedenje sem sprožil s preizkusom. Preizkusi so tekli na ločeni bazi SQLite in s simuliranim File Stationom, ne na pravem NAS.
- **Iz kode:** ugotovitev temelji na branju kode in ni bila preizkušena.

Poti so relativne na `plugins/Cde/`. Številke vrstic veljajo za čas pregleda.

> Koda se je med pregledom spreminjala. Dodana sta bila umik izdaj in predogled slik. Predogled slik (`ImagePreview.php`, `element/image.php`, `media.js` in pripadajoče predloge) ob koncu pregleda še ni bil dokončan, zato ni v celoti pregledan.

## Pomembnejše napake

| Št. | Težava | Resnost | Dokaz |
|---|---|---|---|
| N1 | Premik izvoza pretrga zgodovino dokumenta | visoka | potrjeno |
| N2 | Umaknjene ali zavrnjene revizije ni mogoče znova izdati | visoka | potrjeno za umik |
| N3 | Urejanje kartice izbriše skrite povezave | visoka | potrjeno za referenco |
| N4 | En slab izvoz ustavi pregled vsega projekta | visoka | potrjeno |
| N5 | Ostanek prekinjenega prenosa trajno blokira dokument | srednja | potrjeno |
| N6 | Neaktiven projekt ostane dostopen in zapisljiv | srednja | potrjeno |
| N7 | Datoteka s številskim imenom podre stran | srednja | potrjeno |
| N8 | Preverjanje celovitosti se ustavi ob prvi napaki HTTP | srednja | potrjeno |
| N9 | Po preklicu objave je mogoče objaviti starejšo revizijo | srednja | potrjeno |
| N10 | Ponovno dodana faza izgubi nastavitve | srednja | potrjeno |

### N1. Premik izvoza pretrga zgodovino dokumenta

**Kje:** `src/Lib/Register.php:359`, `src/Model/Table/DocumentsTable.php:33`, `src/Lib/Workflow.php:190`

**Kaj se zgodi:** Dokument `ARC/05_EXPORT/A.pdf` ima revizijo R01. Nekdo datoteko prestavi v `ARC/05_EXPORT/sub/`. Naslednji stabilni pregled jo samodejno registrira kot nov dokument. Potem:

- povezava starega dokumenta z novo potjo je zavrnjena: »Ta datoteka že ima svoj ID dokumenta.«
- oddaja novega dokumenta je zavrnjena: »To ime izvoza že uporablja drug dokument.«

Portal registracije ne zna odstraniti, zato je izhod le ročni poseg v bazo. Pregled teče vsako minuto, tako da ima uporabnik za ročno povezavo približno minuto ali dve. Če se ob premiku spremeni tudi ime, je oddaja mogoča, zgodovina pa ostane razdeljena na dva dokumenta.

**Predlog:** Pri povezovanju naj portal dovoli prevzem poti, če jo ima samodejno registriran dokument brez revizij, in tak prazen zapis odstrani v isti transakciji. Dodatno naj pregled ob izginuli poti in novi datoteki z enako kontrolno vsoto predlaga povezavo, namesto da registrira nov dokument.

### N2. Umaknjene ali zavrnjene revizije ni mogoče znova izdati

**Kje:** `src/Lib/Workflow.php:174`, `src/Lib/Review.php:19` (`pending`), `templates/element/submit_revision.php:26`

**Kaj se zgodi:** Revizija R01 je deljena in nato pomotoma umaknjena. Ponovno deljenje vrne 403, ker izdana revizija nikoli več ni v pregledu. Ponovna oddaja iste datoteke z istim namenom je zavrnjena: »Dokument se je spremenil. Osvežite stran in poskusite znova.« Osvežitev ne pomaga, sporočilo pa ne pove pravega razloga.

Po kodi velja isto za revizijo, ki je bila pomotoma vrnjena ali zavrnjena. Uporabnik mora spremeniti vsebino datoteke ali izbrati drug namen, kar pokvari sled.

**Predlog:** Enako vsebino in namen dovoliti, kadar zadnja revizija ni več v pregledu in ni trenutno izdana. Za zavrnitev zaradi enake vsebine uvesti svoje sporočilo.

### N3. Urejanje kartice izbriše skrite povezave

**Kje:** `src/Lib/DocumentMetadata.php:121`, `src/Controller/DocumentsController.php:859` (`references`)

**Kaj se zgodi:** Vodja na dokument stroke ARC pripne referenco na STR R01. Ko STR izda R02, projektant ARC revizije R01 ne vidi več, zato je v obrazcu ni. Projektant popravi le naslov in shrani, referenca pa postane prazna. Obrazec ga na to ne opozori. Če bi obstoječi ID poslal nazaj, bi bil zavrnjen.

Po kodi velja isto za odgovornega projektanta, ki ni več na projektu, in za izvorno datoteko, ki ni več na seznamu.

**Predlog:** Že shranjeno vrednost vedno sprejeti in jo v obrazcu prikazati, na primer kot »trenutna vrednost, ni več na voljo«. Izbriše naj se le ob izrecni izbiri.

### N4. En slab izvoz ustavi pregled vsega projekta

**Kje:** `src/Lib/Register.php:306-315`

**Kaj se zgodi:** Če prenos ene datoteke ne uspe (zaklenjena, med branjem spremenjena, brez pravice branja), se prekine celoten pregled projekta. V preizkusu z eno slabo in eno dobro datoteko ni bila registrirana nobena. Izgubijo se tudi že izračunane kontrolne vsote, zato se delo vsako minuto začne znova. Trajno neberljiva datoteka register ustavi za nedoločen čas.

**Predlog:** Napako prenosa ujeti za vsako datoteko posebej, zapis pustiti kot nestabilen in nadaljevati. Imena preskočenih datotek pokazati v portalu. Nepopoln seznam mape naj še naprej prekine pregled, da se ne zdi kot množičen izbris.

### N5. Ostanek prekinjenega prenosa trajno blokira dokument

**Kje:** `src/Lib/Workflow.php:216`, `src/Lib/Workflow.php:331`, `src/Lib/FileStation.php:151`

**Kaj se zgodi:** Datoteka se naloži na NAS, transakcija v bazi pa se razveljavi. Ob ponovni oddaji portal izbere isto pot in dobi »Napaka storitve File Station (414)«, in to ob vsakem poskusu, tudi če je vsebina enaka.

Isto se zgodi po umiku, pri katerem premik kopije z NAS ni uspel: naslednja izdaja je zavrnjena z enako napako. README ročno uskladitev v obeh primerih opisuje, sporočilo v portalu pa nanjo ne napoti.

**Predlog:** Ob napaki 414 preveriti obstoječo datoteko. Če se velikost in kontrolna vsota ujemata, jo sprejeti kot uspešno shranjeno. Sicer izpisati pot in navodilo za uskladitev. Prijazno sporočilo za kodo 414 je zdaj vezano le na premikanje datotek, ne na nalaganje.

### N6. Neaktiven projekt ostane dostopen in zapisljiv

**Kje:** `src/Controller/DocumentsController.php:65` (`openProject`), `src/Controller/ProjectToolsTrait.php:61`, `src/Command/ScanCommand.php`

**Kaj se zgodi:** README pravi, da izbirnik prikazuje samo aktivne projekte. Neposredna povezava pa neaktiven projekt še vedno odpre. V preizkusu sta uspela tudi oddaja in deljenje revizije. Samodejni pregled neaktivne projekte prav tako obdeluje.

**Predlog:** Določiti pravilo. Smiselno se zdi, da je neaktiven projekt samo za branje in da ga samodejni pregled izpusti.

### N7. Datoteka s številskim imenom podre stran

**Kje:** `templates/element/register.php:15`

**Kaj se zgodi:** Če je v korenu mape WIP datoteka z imenom iz samih števk in brez končnice (npr. `12345`), zavihek **Modeli** in iskanje vrneta napako 500. PHP tak ključ polja pretvori v celo število, funkcija pa pričakuje niz.

**Predlog:** Pot v zanki pretvoriti v niz ali uporabljati `$item->path`.

### N8. Preverjanje celovitosti se ustavi ob prvi napaki HTTP

**Kje:** `src/Lib/Integrity.php:130`, `src/Lib/Integrity.php:149`

**Kaj se zgodi:** Zanka ujame samo `StorageException`. Če prenos ene datoteke vrne napako HTTP, se konča celotno preverjanje. V preizkusu je poročilo vsebovalo le »incomplete« za ves projekt, 0 preverjenih datotek in brez imena sporne datoteke. Pri okvari ene datoteke tako ostanejo neodkrite tudi vse druge.

Kako pravi DSM odgovori za manjkajočo datoteko, ni preverjeno. Če vrne odgovor JSON z napako, je ta primer že pravilno obravnavan.

**Predlog:** V zanki in v `inventory()` ujeti tudi `ExceptionInterface`. Ob izpadu povezave po nekaj zaporednih napakah prekiniti.

### N9. Po preklicu objave je mogoče objaviti starejšo revizijo

**Kje:** `src/Lib/Review.php:38` (`publishable`)

**Kaj se zgodi:** R01 je deljena, R02 je bila objavljena neposredno in nato preklicana. Zdaj je mogoče za gradnjo objaviti R01. README pravi, da starejša deljena revizija ne more nadomestiti novejše objave. Po preklicu primerjava s trenutno objavo tega ne zazna več, ker je vrednost 0.

To je lahko tudi želena vrnitev na prejšnjo različico, vendar vmesnik nanjo ne opozori.

**Predlog:** Odločiti, ali je dovoljeno. Če je, dodati izrecno opozorilo, da obstaja novejša preklicana revizija, in dopolniti README. Če ni, primerjati z najvišjo kadarkoli objavljeno številko.

### N10. Ponovno dodana faza izgubi nastavitve

**Kje:** `src/Lib/StageLayout.php:99`, `src/Lib/StageLayout.php:133-139`

**Kaj se zgodi:** Če se faza v nastavitvah odstrani in pozneje spet doda, se izgubi izbor map za izvoz. Pregled zato v njej ne najde ničesar. Izgubi se tudi seznam izključenih strok: datoteke prej skrite stroke po meri (v preizkusu `GEO`) znova postanejo vidne vodjem.

Po kodi ima odstranitev še eno posledico. Če ima faza trenutne izdaje, nočno preverjanje vsakič javi napako `inactive`.

**Predlog:** Faze ne brisati, temveč jo označiti kot izklopljeno. Pred odstranitvijo faze z izdajami opozoriti in ponuditi stanje »zaključena«.

## Manjše napake

| Št. | Težava | Kje | Dokaz |
|---|---|---|---|
| M1 | Datoteka s časom spremembe v prihodnosti nikoli ne postane stabilna, portal pa ne pove zakaj. | `src/Lib/Register.php:305` | potrjeno |
| M2 | Dve datoteki z enakim imenom v različnih podmapah iste stroke se obe registrirata, oddati pa je mogoče le prvo. Omejitev uporabnik odkrije šele ob oddaji. | `src/Lib/Workflow.php:190` | potrjeno |
| M3 | Zavrnjeno nalaganje zaradi obstoječega imena pokaže le »Napaka storitve File Station (414)«. | `src/Lib/FileStation.php:151` | iz kode |
| M4 | Odpiranje kartice dokumenta naloži sličico, ta pa se v reviziji beleži kot »Predogled PDF«, čeprav dokumenta nihče ni odprl. Enako oznako dobijo tudi slike. | `src/Controller/DocumentsController.php:1515`, `src/Lib/Journal.php:34` | iz kode |
| M5 | Obvestilo, ki vsakič sesuje proces, se ponavlja brez omejitve. Meja petih poskusov velja samo za ujete napake. | `src/Command/NotifyCommand.php:45-65` | iz kode |
| M6 | Napačno nastavljena mapa enega projekta ustavi načrt dostopov SMB za celotno podjetje, tudi odvzeme pravic. | `src/Lib/SyncPlan.php:76` | iz kode |
| M7 | Faza, ki je ni v lokalnem seznamu `stages` agenta na NAS, zavrne celoten načrt. Ročno izbrisana upokojena skupina lahko prekine sinhronizacijo, preden so odvzete druge pravice. | `nas/cde_sync.py:238`, `nas/cde_sync.py:286-295` | iz kode |
| M8 | Stare revizije brez kode namena v PHP 8.5 sprožijo opozorilo o `null` kot ključu polja. | `src/Lib/Issue.php:57`, `src/Lib/Issue.php:109`, `templates/element/submit_revision.php:26` | opozorilo PHP potrjeno, mesta iz kode |
| M9 | Vsak zavihek naloži vse revizije faze. Pri velikih projektih bo stran vse počasnejša. | `src/Controller/DocumentsController.php:217` (`index`) | iz kode |
| M10 | Ročni pregled znova prenese in izračuna vse izvoze v eni spletni zahtevi, zato lahko preseže časovno omejitev. | `src/Controller/DocumentsController.php:629` | iz kode |
| M11 | Sprememba naslova NAS ali korenske mape prekine povezavo vseh projektov in računov. Zaščita je namerna, orodja za prehod ali odstranitev napačne povezave pa ni. | `src/Lib/Location.php:65-82` | iz kode |

## Nejasnosti, ki zahtevajo odločitev

1. **Potrjevanje lastne oddaje.** Vodja lahko sam odda, odobri in objavi revizijo za gradnjo. Če je zahtevano načelo štirih oči, ga koda ne uveljavlja.
2. **Koš.** Za vsako izvorno pot hrani eno datoteko in nima trajnega brisanja. Datoteke z istim imenom zato ni mogoče drugič odstraniti. README to navaja, uporabnik pa nima izhoda brez dostopa do NAS.
3. **Poimenovanje.** `nas/README.md:11` omenja »Users and permissions«, vmesnik in glavni README pa »Team and permissions«.

## Izvedena preverjanja

| Preverjanje | Rezultat |
|---|---|
| PHPUnit, `plugins/Cde` | uspešno, 43 testov, 6651 preverb |
| Testi agenta NAS (`cde_sync_test`) | uspešno, 9 testov |
| Test pregledovalnika IFC (`tests/ifc.mjs`) | uspešno, pred zadnjimi spremembami `viewer.mjs` |
| PHPStan, `src` | 8 napak: 7 v `FileStation.php` (dvojni tip rezultata `call()`), 1 v `ImagePreview.php:48` |
| PHPCS, `src`, `templates`, `tests` | 36 napak in 68 opozoril, 34 jih popravi `phpcbf` |

Prvi zagon PHPUnit je pokazal napako pri filtru namena za gradbišče. Med pregledom je bila odpravljena in je ni več med ugotovitvami.

Ugotovitve PHPStan in PHPCS se nanašajo na tipe in slog. Med njimi nisem našel napake v delovanju.

## Česa pregled ne pokriva

- Delovanja s pravim Synology NAS, pravimi pravicami ACL in Synology Drive.
- Videza in uporabe v brskalniku. JavaScript in pregledovalnik IFC sta bila samo prebrana.
- Obremenitve z velikimi projekti in modeli.
- Popolnosti in kakovosti prevodov.
- Nedokončanega predogleda slik.

## Predlagani vrstni red

1. N1, N2 in N3, ker vplivajo na sledljivost dokumentov.
2. N4, N5 in N8, da ena slaba datoteka ne ustavi projekta.
3. N7, ki je popravek ene vrstice.
4. Odločitev o N6, N9 in potrjevanju lastne oddaje, nato popravek kode ali dokumentacije.
5. N10 in manjše napake.

Za vsako potrjeno napako je smiselno najprej dodati test. V obstoječih testih teh primerov ni, saj vsi uspejo.

## Komentar k ugotovitvam

Presoja velja za delovno kopijo ob ponovnem preverjanju. Oznake »potrjeno« v prvotnem pregledu opisujejo tam navedene preizkuse. Spodnje ocene temeljijo na branju kode in ciljanih preizkusih posameznih metod.

| Št. | Ocena | Komentar |
|---|---|---|
| N1 | Delno drži | Samodejna registracija zasede novo pot. Zgodovina ostane pri starem ID-ju. Če je na voljo druga obstoječa, neregistrirana datoteka iste stroke, območja in končnice, je mogoče nanjo prevezati prazno kartico in nato sproščeno pot povezati s starim ID-jem. Portal kartic ne zna združiti. V SQLite sem preveril zavrnitev zasedene poti in uspeh obeh prevezav v `DocumentsTable::saveMetadata()`. |
| N2 | Drži za zadnjo revizijo | `Workflow::submit()` primerja vsebino in namen samo z zadnjo revizijo, ne glede na izid pregleda ali umik. `Review::pending()` po umiku, vrnitvi ali zavrnitvi vrne `false`. |
| N3 | Drži | `DocumentMetadata::validate()` vsa tri prazna ali manjkajoča polja pretvori v `null`. ID zunaj seznama zavrne. V primeru STR mora R01 prenehati biti trenutna v obeh seznamih, Deljeno in Objavljeno, da projektant ARC izgubi dostop. |
| N4 | Drži | Napaka prenosa pred transakcijo prepreči shranjevanje sprememb celotnega pregleda projekta. Prejšnji uspešni indeks ostane. `ScanCommand` nadaljuje z naslednjim projektom. |
| N5 | Drži ob zasedeni poti | Zaščitene kopije in prve izdaje v posamezni mapi se nalagajo brez prepisovanja. Po neuspelem premiku ob umiku lahko ostanek blokira naslednjo izdajo v isti mapi. Simulacija vrne 414. Portal ob neuspelem umiku kopije že opozori, ob poznejšem nalaganju pa vrne splošno napako. |
| N6 | Vedenje drži | Izbirnik filtrira aktivne projekte. Pri obstoječi povezavi `requireActive()` preverja fazo. Članstvo in pravice še vedno veljajo. Ali mora neaktiven projekt preprečiti pisanje, je odprto vprašanje. |
| N7 | Drži | Pri ključu `12345` sem v PHP 8.5 ponovil `TypeError` za `pathinfo()` in `mb_stripos()`. Pretvorba v niz je šele v drugi zanki predloge. Ključ `0123` ostane niz. |
| N8 | Drži | Izjemo odjemalca HTTP pretvori v `StorageException` šele zunanji `FileStation::run()`. Pregled se prekine, števec predhodno uspešno preverjenih datotek pa ostane. Napaka API v veljavnem odgovoru JSON se lahko obravnava že pri posamezni datoteki. |
| N9 | Vedenje drži | Preklic objave R02 ponastavi `published` na 0. Če je R01 še vedno deljena in še nikoli ni bila objavljena, `Review::publishable()` dovoli njeno objavo. Za gradnjo mora imeti R01 ustrezen namen, vodja pa mora objavo izrecno potrditi. |
| N10 | Drži | Odstranitev in ponovno dodajanje izbrišeta izbor izvozov in izključitve po meri. Preveril sem tudi, da obstoječe stanje »zaključena« ob nespremenjenem izboru strok nastavitve ohrani. `Integrity` javi `inactive` ob manjkajoči fazi s trenutno izdajo. |

| Št. | Ocena | Komentar |
|---|---|---|
| M1 | Ne drži, da datoteka nikoli ne postane stabilna | Če se datoteka ne spreminja, jo prvi pregled ob ali po `max(observed, mtime) + stableSeconds` označi kot stabilno. Velik odmik ure lahko povzroči dolgo čakanje. |
| M2 | Drži | Ob enakem cilju v isti fazi ime rezervira prva uspešna oddaja. Vrstni red registracije ni pomemben. |
| M3 | Drži | Posebno sporočilo za 414 velja za `CopyMove`. Pri `Upload` ostane splošno sporočilo. |
| M4 | Delno drži | Sličica in odprt predogled se še vedno beležita z istim dogodkom `preview`. `Journal::labels()` zdaj uporablja prevod »Predogled dokumenta«. |
| M5 | Drži | Ob prekinitvi procesa brez ujete izjeme lahko po 15 minutah isti zapis znova pride na vrsto tudi po petem poskusu. |
| M6 | Drži za neveljavno konfiguracijo | Če `Location::project()` zavrne ime ali ključ mape, načrt podjetja ne nastane. Ta metoda ne preverja obstoja mape na NAS. |
| M7 | Delno drži | Agent preverja faze v poteh skupin. Manjkajoča skupina prekine celoten postopek le, če njenega projekta ni več v načrtu. Sicer `fail()` označi napako projekta in obdelava se nadaljuje. |
| M8 | Delno drži | V PHP 8.5.8 sem opozorilo ponovil pri `Issue::purpose()`, ko je bil `purpose_code` enak `null`, in pri `Issue::usage()`, ko je bil `suitability` enak `null`. Sam `unset()` v predlogi ga ni sprožil. |
| M9 | Drži | `index()` pri izbrani fazi prebere vse njene revizije in nato filtrira dostop. Vpliv na odzivni čas ni izmerjen. |
| M10 | Drži za stabilne izvoze | Ročni pregled nastavi `verifyAll=true`. Nestabilnih datotek še ne prenese. |
| M11 | Delno drži | Sprememba korenske mape vpliva na povezave projektov tega podjetja. Ključ računa je odvisen samo od naslova strežnika. Sprememba naslova lahko prizadene oboje. Za dostopen račun obstaja možnost odvezave v nastavitvah pravic, za selitev projektne povezave je nisem našel. |

**Odprta vprašanja.** Koda dopušča potrditev lastne oddaje pri nedodeljenem pregledu ali pregledu, dodeljenem vodji samemu. Koš blokira ponovni premik, dokler je ista ciljna pot zasedena. Razlika med »Users and permissions« in »Team and permissions« v navodilih še obstaja.

**Ponovljena preverjanja.** Uspelo je vseh 9 testov agenta NAS in test `tests/ifc.mjs`. PHPStan je našel 7 napak v `FileStation.php`, PHPCS pa 35 napak in 65 opozoril, od tega 33 samodejno popravljivih kršitev. Med pregledoma se je koda spreminjala. V `DocumentsControllerTest.php` je zdaj 44 testnih metod. Celotnega PHPUnit nisem znova zagnal. Uspeh testov sam po sebi ne dokazuje, da scenariji niso pokriti. Na primer, `testPurposeReissueAndSiteAccess()` že preverja zavrnitev istega namena pri enaki vsebini, vendar tega ne preverja po umiku. Preverjanje ni zajelo pravega NAS, brskalnika ali celovite varnostne presoje.
