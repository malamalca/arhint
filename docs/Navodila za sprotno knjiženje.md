# Navodila za sprotno knjiženje

Dec 11, 2026 · @Miha

Vsak poslovni dogodek knjižiš na temeljnico. V glavno knjigo in v izpise pride šele, ko temeljnico zaključiš.

## Osnove

- **Temeljnica** (Odhodki → Temeljnice) je skupek knjižb z enim datumom. Številka (npr. 2026-0012) se dodeli sama.
- **Stanja:** *Osnutek* lahko spreminjaš, *Zaključena* je v glavni knjigi in je ne moreš več spreminjati, *Zaklenjena* je v zaklenjenem obdobju.
- **Uravnoteženost:** vsota breme mora biti enaka vsoti dobro, sicer temeljnice ne moreš zaključiti.
- **Partner** je obvezen na kontih terjatev (12x) in obveznosti (22x), sicer ni saldakontov in odprtih postavk.
- **Dokument** (številka računa) na knjižbi poveže račun in plačilo. Plačilo z isto številko zapre račun v odprtih postavkah.
- Napako v zaključeni temeljnici popravi administrator: vrne jo v osnutek, popravi in znova zaključi. V zaklenjenem obdobju to ni več mogoče.

## Izdani računi

Knjiži sproti, ko račun izdaš; datum temeljnice je datum opravljene storitve.

1. Odpri račun in v razdelku Knjiženje klikni **Knjiži**.
2. Izberi temeljnico (ali dodaj novo) in partnerja (kupca). Če kupec še ni partner, ga dodaj prek povezave pod poljem.
3. Preveri predlog: 120 kupec v breme, 760 prihodek in 260 DDV v dobro (za EU 121/761, za tujino 122/762).
4. Preveri, da sta vpisana **Dokument** (številka računa) in **Datum zapadlosti**. Klikni **Shrani**.
5. Ko so na temeljnici vsi računi, jo **zaključi**.

## Prejeti računi

Knjiži, ko račun prejmeš; datum temeljnice je datum računa.

1. Odpri prejeti račun in v razdelku Knjiženje klikni **Knjiži**.
2. Izberi temeljnico in partnerja (dobavitelja).
3. Predlog ima 220 dobavitelj v dobro in 160 vstopni DDV v breme. Vrstici brez konta določi **stroškovni konto** razreda 4 (npr. material 40x, storitve 41x).
4. Preveri **Dokument** (številka dobaviteljevega računa) in **Datum zapadlosti**. Klikni **Shrani**.
5. Zaključi temeljnico.

Če je račun za osnovno sredstvo, namesto stroška uporabi konto sredstva (npr. 040 oprema) in sredstvo vpiši še v register (glej Osnovna sredstva). Potni nalog knjižiš enako, prek gumba Knjiži na potnem nalogu.

## Banka (izpiski)

Vsak bančni izpisek knjižiš na svojo temeljnico, z datumom izpiska.

1. Uvozi izpisek (XML iz banke) v Bančni izpiski.
2. Odpri izpisek. Rdeč gumb pri prometu pomeni, da še ni knjižen; klikni ga.
3. Za prvi promet dodaj novo temeljnico (npr. »Izpisek 34«), za ostale izberi isto.
4. Partner se najde po IBAN-u, Dokument pa po sklicu ali znesku odprtega računa. Preveri ju.
5. Knjižba:

| Promet | Breme | Dobro |
| --- | --- | --- |
| Plačilo kupca | 110 banka | 120 kupec |
| Plačilo dobavitelju | 220 dobavitelj | 110 banka |
| Plača zaposlenemu | 250 neto plača, 253 povračila | 110 banka |
| Prispevki in davki od plač | 251, 252, 262 | 110 banka |
| Plačilo DDV | 261 obveznost za DDV | 110 banka |
| Bančni stroški | 415 stroški plačilnega prometa | 110 banka |

6. Ko je knjižen ves izpisek, zaključi temeljnico. Saldo konta 110 mora biti enak stanju na izpisku.

## Plače

Plačo knjižiš enkrat na mesec, ko imaš REK-1, z datumom izplačila. Stran je samo za administratorja.

1. Odpri **Plače**. Polja so izpolnjena z zneski zadnjega meseca.
2. Vpiši zneske iz REK-1: bruto plača, nadomestila, povračila (prehrana, prevoz), prispevki delavca, akontacija dohodnine, prispevki delodajalca (PIZ ter ostali). Neto plača se izračuna sama.
3. Klikni **Pripravi temeljnico za plačo**. Nastane osnutek:
   - stroški v breme: 470 plače, 473 povračila, 4740 in 4741 prispevki delodajalca;
   - obveznosti v dobro: 250 neto, 251 prispevki delavca, 252 dohodnina, 262 prispevki delodajalca, 253 povračila.
4. Primerjaj z REK-1 in temeljnico zaključi.
5. Izplačila in plačila prispevkov knjižiš z bančnega izpiska (glej Banka). Po plačilu morajo biti konti 250–262 na nič.

## Osnovna sredstva

Nabavo knjiži kot prejeti račun, sredstvo vpiši v register, amortizacijo pa knjiži na koncu leta (ali četrtletno).

1. **Nabava:** prejeti račun knjiži na konto sredstva namesto na strošek (npr. 040 oprema, 003 dolgoročne premoženjske pravice).
2. **Register:** Osnovna sredstva → Dodaj. Vpiši naziv, datum nabave in začetka uporabe, nabavno vrednost in amortizacijsko stopnjo (npr. 20 % za opremo, 50 % za računalnike). Konti popravka in stroška se izpolnijo sami (040 → 050 in 432).
3. **Amortizacija:** na strani Osnovna sredstva izberi obdobje in klikni **Pripravi temeljnico za amortizacijo**. Izračuna se samo še neknjiženi del, zato ponovni klik ne podvoji zneska.
4. Preveri in zaključi temeljnico.
5. **Odtujitev ali odpis:** v registru vpiši datum odtujitve; od takrat se sredstvo ne amortizira več.

## DDV

DDV obračunaš za vsako obdobje (mesec ali četrtletje), ko so knjiženi vsi računi tega obdobja.

1. Odpri **Glavna knjiga → DDV** in izberi obdobje.
2. Primerjaj stolpca *iz računov* in *iz knjig*. Razlika pomeni, da kakšen račun ni knjižen ali temeljnica ni zaključena.
3. Podatke prepiši v obrazec DDV-O na eDavkih.
4. Klikni **Pripravi obračun DDV**. Temeljnica zapre 260 in 160 na 261 (obveznost) ali 161 (terjatev). Zaključi jo.
5. Plačilo DDV knjižiš z bančnega izpiska: 261 v breme, 110 v dobro.

## Mesečni zaključek

Na koncu meseca preveri, da je knjiženo vse, in obdobje zakleni.

- [ ] Knjiženi so vsi izdani in prejeti računi ter potni nalogi.
- [ ] Knjiženi so vsi bančni izpiski; saldo 110 je enak stanju na banki.
- [ ] Knjižena je plača (in amortizacija, če jo knjižiš mesečno).
- [ ] Knjižen je obračun DDV za obdobje.
- [ ] Med temeljnicami ni več osnutkov (Temeljnice, filter Osnutek).
- [ ] Odprte postavke so smiselne: zapadli računi kupcev so terjatve, ki jih je treba izterjati.
- [ ] Obdobje je zaklenjeno: **Poslovno leto → Zaklenjeno do** zadnji dan meseca. Zaklep z osnutki v obdobju ni mogoč.

## Letni zaključek in otvoritev

Leto zaključiš 31. 12., novo leto odpreš z otvoritveno temeljnico 1. 1. Oboje je na strani **Poslovno leto** (samo administrator).

1. Opravi mesečni zaključek za december in knjiži letno amortizacijo.
2. Preveri **Izkaz poslovnega izida** in **Bruto bilanco** za celo leto.
3. V **Letni zaključek** izberi leto in vpiši davek od dohodkov pravnih oseb iz obračuna DDPO (0, če ga ni).
4. Klikni **Pripravi zaključno temeljnico**: razreda 4 in 7 se zapreta na 800, davek se knjiži 810/263, rezultat gre prek 890 na 935 (dobiček) ali 936 (izguba). Zaključi jo.
5. Za novo leto klikni **Pripravi otvoritveno temeljnico**: stanja kontov bilance se prenesejo na 1. 1., rezultat pa na 930 ali 931. Zaključi jo.
6. Zakleni preteklo leto (Zaklenjeno do 31. 12.).

## Pregledi in knjiženje z asistentom

Vsi izpisi so v **Glavna knjiga** in upoštevajo samo zaključene temeljnice.

| Izpis | Za kaj |
| --- | --- |
| Dnevnik knjiženja | vse knjižbe po datumih |
| Bruto bilanca | promet in saldo vsakega konta |
| Kartica | knjižbe enega konta ali partnerja |
| Saldakonti partnerjev | skupni dolg ali terjatev vsakega partnerja |
| Odprte postavke | neporavnani računi po dokumentih, z zamudo |
| Izkaz poslovnega izida | prihodki, odhodki in rezultat po AOP |
| DDV | obračun DDV za obdobje |

Vse zgoraj lahko knjižiš tudi prek asistenta (MCP), npr. »knjiži prejeti račun X na konto 410« ali »knjiži izpisek 34«. Asistent najprej pokaže predlog in shrani šele po tvoji potrditvi; temeljnice nato preveri in zaključi kot običajno.
