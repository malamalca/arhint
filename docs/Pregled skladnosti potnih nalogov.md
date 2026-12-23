# Pregled skladnosti potnih nalogov

22. december 2026 · Slovenija · Modul Documents

> Ta zapis opisuje stanje pred nadgradnjo. Spremembe, uvedbo in preostala preverjanja opisuje dokument [Novosti pri potnih nalogih](Novosti%20pri%20potnih%20nalogih.md).

**Prvotna ocena je bila delna skladnost.** Modul omogoča evidentiranje službene poti, potrjevanje, vnos kilometrine, stroškov in predujma ter izvoz obračuna. Pred uporabo kot edina davčna evidenca je treba razjasniti hrambo izvirnikov in odpraviti tveganja pri obračunu. Do takrat odsvetujem brisanje izdanih nalogov in množično zaključevanje brez pregleda vsakega obračuna.

Pregled zajema izvorno kodo in privzeto predlogo. Izhodišče so zaposleni v zasebnem sektorju. Konkretna kolektivna pogodba, pooblastila, interni akti, prilagojene predloge, zunanji arhiv, dejanska izplačila in davčno poročanje niso bili preverjeni. Ocena zato ne potrjuje skladnosti posameznega delodajalca ali izplačila.

## Prednostni ukrepi

### 1. Ohraniti izvirnike in spremembe

[Pravila dostopa](../plugins/Documents/src/Policy/TravelOrderPolicy.php) skrbniku dovoljujejo urejanje in brisanje tudi že odobrenega naloga, dokler ni zaključen. [Povezave v modelu](../plugins/Documents/src/Model/Table/TravelOrdersTable.php) predvidevajo izbris povezanih kilometrin, stroškov, zapisov o prilogah in dnevnikov. Enako velja za množično brisanje. V pregledani kodi nisem našel ločene, izpisljive zgodovine vseh različic.

Za davčne evidence je treba zagotoviti hrambo izvornih podatkov in poznejših sprememb ter njihov izpis. Rok hrambe je praviloma vezan na absolutno zastaranje pravice do izterjave davka. [ZDavP-2, 31., 32. in 38. člen, zlasti osmi in deveti odstavek](https://pisrs.si/pregledPredpisa?id=ZAKO4703).

**Predlog** je omejiti fizični izbris na neizdane osnutke brez dokazne vrednosti. Za izdane naloge uporabiti storniranje z razlogom, ohraniti različice in priloge ter ob vsebinski spremembi zahtevati ponovno odobritev. Preveriti je treba tudi spremembe prek drugih vmesnikov in možnost izpisa zgodovine.

### 2. Preprečiti napačen obračun

- [Obrazec stroška](../plugins/Documents/templates/TravelOrdersExpenses/edit.php) sprejme poljubno valuto. Pri preračunu po spremembah [stroškov](../plugins/Documents/src/Model/Table/TravelOrdersExpensesTable.php) ali [kilometrine](../plugins/Documents/src/Model/Table/TravelOrdersMileagesTable.php) se zneski seštevajo brez valute in tečaja. Tako lahko iz 100 USD in 20 EUR nastane skupni znesek 120. Do uvedbe preračuna je smiselno dovoliti le eno obračunsko valuto. Nato hraniti še izvirni znesek, valuto, vir, datum in vrednost tečaja.
- [Avtor s pravico urejanja](../plugins/Documents/src/Policy/TravelOrdersExpensePolicy.php) lahko v stanju odobrenega naloga vpiše tudi odobreni znesek. [Shranjevanje](../plugins/Documents/src/Controller/TravelOrdersExpensesController.php) tega polja ne loči od prijavljenega stroška. Odobreni znesek ima pri seštevku prednost. Priporočam, da ga lahko potrdi le pooblaščena oseba in da se zabeležita oseba in čas.
- [Predogled ob zaključevanju](../plugins/Documents/templates/TravelOrders/process.php) uporablja PDF, vendar [izvoz](../plugins/Documents/templates/TravelOrders/xml/generic.php) prikaže posamezne stroške in kilometrine šele po zaključku. Pred potrditvijo naj bo dostopen celoten obračun, tudi pri množični obdelavi.

### 3. Preveriti dokazila in odobreno vrsto prevoza

[Davčna uredba, 5. in 6. člen](https://pisrs.si/api/datoteke/integracije/358600520#page=4), za davčno obravnavo prevoza in prenočevanja zahteva ustrezno dokumentiranje. Iz naloga mora biti razvidna delodajalčeva odobritev posamezne vrste prevoza. Pri dejanskih stroških, denimo hotelu ali vozovnici, je treba zagotoviti tudi račune. Pri uporabi lastnega vozila sta pomembna odobritev in dokazljiva kilometrina.

Priloge so podprte, vendar [zaključevanje](../plugins/Documents/src/Controller/TravelOrdersController.php) ne preverja ustreznosti dokazil. [Validacija](../plugins/Documents/src/Model/Table/TravelOrdersTable.php) dovoljuje prazne ure odhoda in prihoda ter prazen opis poti. [Privzeti izpis](../plugins/Documents/webroot/doc_travel_order.xslt) za »Namen« bere polje `taskee`, ki je v [obrazcu](../plugins/Documents/templates/TravelOrders/edit.php) zakomentirano. Naloga se izpiše posebej v opisu.

**Predlog** je pred potrditvijo preveriti namen, relacijo, časovni potek, odobrene načine prevoza ter dokazila glede na vrsto stroška. Dovoliti sklic na dokument v zunanjem arhivu. Pri podpisu shraniti identiteto, čas in potrjeno različico. [Dejanje podpisa](../plugins/Documents/src/Model/Entity/TravelOrder.php) zdaj spremeni status, posebej pa beleži le odobritev in zaključek. Sam naziv gumba ne dokazuje kvalificiranega elektronskega podpisa. [Uredba eIDAS, 25. člen](https://eur-lex.europa.eu/eli/reg/2014/910/2024-05-20/slv).

## Pravila obračuna

[ZDR-1, 130. člen](https://pisrs.si/api/datoteke/integracije/355729653#page=51), ureja pravico do povračila in mesečno povračilo stroškov. Za znesek je treba ugotoviti, katera pravila veljajo za delodajalca, zlasti kolektivna pogodba dejavnosti. Davčne meje same ne določajo višine pravice delavca.

Po [4.–6. členu davčne uredbe](https://pisrs.si/api/datoteke/integracije/358600520#page=3) veljajo ob izpolnjenih pogojih naslednje zgornje meje za izvzetje iz davčne osnove.

| Primer | Meja ali pravilo |
|---|---|
| Slovenija, nad 6 do vključno 8 ur | 9,69 EUR |
| Slovenija, nad 8 do vključno 12 ur | 13,88 EUR |
| Slovenija, nad 12 do vključno 24 ur | 27,81 EUR |
| Lastno prevozno sredstvo | 0,43 EUR na prevoženi kilometer |
| Tujina, nad 6 do 8, nad 8 do 14 in nad 14 do 24 ur | 25 %, 75 % oziroma 100 % veljavnega zneska za državo ali območje |
| Zajtrk vključen v prenočitev | V srednjem časovnem razredu znižanje za 15 %, v najdaljšem za 10 % |

Modul sprejema ročno vpisane postavke. V njem nisem našel samodejne preverbe trajanja poti, države, zajtrka ali razmejitve davčno izvzetega in presežnega dela. Preveriti je treba, ali to opravi računovodstvo oziroma obračun plač. Presežka se ne sme samodejno odrezati, saj lahko delavcu pripada višje povračilo.

**Posebnost javnega sektorja.** Za zavezance po [uredbi za službena potovanja v tujino, 21. in 22. člen](https://pisrs.si/api/datoteke/integracije/414992673#page=9), je od 1. januarja 2026 pomemben tudi rok sedmih delovnih dni po vrnitvi na delo za predložitev obračuna in poročila. Uredba določa vsebino naloga, podpis pooblaščene osebe in dokazila. Tega roka ne gre samodejno prenesti na vse zasebne delodajalce. [Področje uporabe in pojasnila ministrstva](https://www.gov.si/teme/povracila-stroskov-in-drugi-osebni-prejemki/).
