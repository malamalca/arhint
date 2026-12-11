<?php
declare(strict_types=1);

use Migrations\BaseSeed;

/**
 * Kontni načrt za majhno gospodarsko družbo (storitvena dejavnost, en zaposleni).
 *
 * Razredi (1 mesto) in skupine (2 mesti) sledijo Enotnemu kontnemu okviru
 * (Uradni list RS, št. 107/15, 1/16 in 129/23). Okvir predpisuje le razrede in skupine;
 * sintetični (3 mesta) in analitični konti (4 mesta) so kontni načrt družbe in jih
 * lahko prilagajate v aplikaciji (Nastavitve -> Konti).
 *
 * Imena razredov 0-9 in skupin 00-28 so preverjena z objavljenim besedilom okvira.
 * Imena skupin 29-99 še niso primerjana z uradnim besedilom: preverite jih
 * z Uradnim listom RS, št. 107/15.
 *
 * Zagon (le v prazno tabelo accounts):
 *   bin/cake seeds run Accounts --plugin Expenses
 */
class AccountsSeed extends BaseSeed
{
    /**
     * Koda<TAB>Ime. Nadrejeni konto se določi iz kode (koda brez zadnjega mesta).
     */
    private const CHART = <<<'TXT'
0	DOLGOROČNA SREDSTVA
00	Neopredmetena sredstva in dolgoročne aktivne časovne razmejitve
003	Premoženjske pravice
005	Druga neopredmetena sredstva
007	Neopredmetena sredstva v pridobivanju
008	Dolgoročne aktivne časovne razmejitve
009	Popravek in oslabitev vrednosti neopredmetenih sredstev
01	Naložbene nepremičnine
010	Naložbene nepremičnine
02	Nepremičnine
020	Zemljišča
021	Zgradbe
023	Nepremičnine v gradnji ali izdelavi
03	Popravek in oslabitev vrednosti nepremičnin
031	Popravek vrednosti zgradb
04	Oprema in druga opredmetena osnovna sredstva
040	Oprema
041	Drobni inventar
042	Vozila
043	Druga opredmetena osnovna sredstva
047	Oprema v gradnji ali izdelavi
05	Popravek in oslabitev vrednosti opreme in drugih opredmetenih osnovnih sredstev
050	Popravek vrednosti opreme
051	Popravek vrednosti drobnega inventarja
052	Popravek vrednosti vozil
053	Popravek vrednosti drugih opredmetenih osnovnih sredstev
06	Dolgoročne finančne naložbe, razen posojil
060	Dolgoročne finančne naložbe v deleže
07	Dana dolgoročna posojila in terjatve za nevplačani vpoklicani kapital
070	Dana dolgoročna posojila
08	Dolgoročne poslovne terjatve
080	Dolgoročno dane varščine
09	Odložene terjatve za davek
090	Odložene terjatve za davek
1	KRATKOROČNA SREDSTVA, RAZEN ZALOG, IN KRATKOROČNE AKTIVNE ČASOVNE RAZMEJITVE
10	Denarna sredstva v blagajni in takoj udenarljivi vrednostni papirji
100	Gotovina v blagajni
109	Denar na poti
11	Dobroimetje pri bankah in drugih finančnih inštitucijah
110	Dobroimetje na transakcijskih računih
111	Dobroimetje na deviznih računih
113	Kratkoročni depoziti na odpoklic
12	Kratkoročne terjatve do kupcev
120	Kratkoročne terjatve do kupcev v državi
121	Kratkoročne terjatve do kupcev v EU
122	Kratkoročne terjatve do kupcev zunaj EU
129	Popravek vrednosti kratkoročnih terjatev do kupcev
13	Dani kratkoročni predujmi in varščine
130	Dani kratkoročni predujmi
131	Dane kratkoročne varščine
14	Kratkoročne terjatve iz poslovanja za tuj račun
15	Kratkoročne terjatve, povezane s finančnimi prihodki
150	Kratkoročne terjatve za obresti
16	Druge kratkoročne terjatve
160	Kratkoročne terjatve za vstopni DDV
1600	Vstopni DDV po splošni stopnji 22 %
1601	Vstopni DDV po znižani stopnji 9,5 %
1602	Vstopni DDV po znižani stopnji 5 %
1605	Vstopni DDV od pridobitev iz EU in obrnjene davčne obveznosti
161	Terjatve za vračilo DDV
162	Terjatve za preveč plačani davek od dohodkov pravnih oseb
163	Terjatve za refundacije nadomestil plač (ZZZS)
165	Kratkoročne terjatve do zaposlenih
169	Druge kratkoročne terjatve
17	Kratkoročne finančne naložbe, razen posojil
170	Kratkoročne finančne naložbe
18	Kratkoročna posojila in kratkoročne terjatve za nevplačani kapital
180	Dana kratkoročna posojila
19	Kratkoročne aktivne časovne razmejitve
190	Kratkoročno odloženi stroški
191	Kratkoročno nezaračunani prihodki
2	KRATKOROČNE OBVEZNOSTI (DOLGOVI) IN KRATKOROČNE PASIVNE ČASOVNE RAZMEJITVE
21	Obveznosti, vključene v skupino za odtujitev
22	Kratkoročne obveznosti (dolgovi) do dobaviteljev
220	Kratkoročne obveznosti do dobaviteljev v državi
221	Kratkoročne obveznosti do dobaviteljev v EU
222	Kratkoročne obveznosti do dobaviteljev zunaj EU
23	Prejeti kratkoročni predujmi in varščine
230	Prejeti kratkoročni predujmi
231	Prejete kratkoročne varščine
24	Kratkoročne obveznosti iz poslovanja za tuj račun
25	Kratkoročne obveznosti za plače
250	Obveznosti za čiste plače in nadomestila plač
251	Obveznosti za prispevke iz bruto plač
252	Obveznosti za akontacijo dohodnine od plač
253	Obveznosti za druge prejemke iz delovnega razmerja
26	Obveznosti do državnih in drugih inštitucij
260	Obveznosti za obračunani DDV
2600	Obračunani DDV po splošni stopnji 22 %
2601	Obračunani DDV po znižani stopnji 9,5 %
2602	Obračunani DDV po znižani stopnji 5 %
2605	Obračunani DDV od pridobitev iz EU in obrnjene davčne obveznosti
261	Obveznosti za plačilo DDV po obračunu
262	Obveznosti za prispevke delodajalca od plač
263	Obveznosti za davek od dohodkov pravnih oseb
264	Obveznosti za akontacijo dohodnine in prispevke od drugih dohodkov
269	Druge obveznosti do državnih in drugih inštitucij
27	Kratkoročne finančne obveznosti
270	Kratkoročna posojila, dobljena pri bankah
273	Kratkoročna posojila, dobljena od lastnikov
274	Obveznosti za izplačilo dobička
275	Obveznosti za obresti
28	Druge kratkoročne obveznosti
280	Obveznosti za povračila stroškov zaposlenim (potni nalogi)
284	Obveznosti iz podjemnih in avtorskih pogodb
285	Obveznosti iz poslovnih kartic
289	Druge kratkoročne obveznosti
29	Kratkoročne pasivne časovne razmejitve
290	Vnaprej vračunani stroški
291	Kratkoročno odloženi prihodki
3	ZALOGE SUROVIN IN MATERIALA
4	STROŠKI
40	Stroški materiala
403	Stroški energije
404	Stroški materiala in nadomestnih delov za vzdrževanje
405	Odpis drobnega inventarja
406	Stroški pisarniškega materiala in strokovne literature
409	Drugi stroški materiala
41	Stroški storitev
410	Stroški storitev podizvajalcev
411	Stroški prevoznih storitev
412	Stroški storitev vzdrževanja
413	Najemnine
414	Povračila stroškov zaposlenim v zvezi z delom
415	Stroški plačilnega prometa, bančnih storitev in zavarovalnih premij
416	Stroški intelektualnih in osebnih storitev
417	Stroški sejmov, reklame in reprezentance
418	Stroški storitev fizičnih oseb (podjemne in avtorske pogodbe)
419	Stroški drugih storitev
43	Amortizacija
430	Amortizacija neopredmetenih sredstev
431	Amortizacija zgradb
432	Amortizacija opreme
433	Amortizacija drobnega inventarja
434	Amortizacija vozil
47	Stroški dela
470	Plače zaposlenih
471	Nadomestila plač
472	Regres za letni dopust, odpravnine in jubilejne nagrade
473	Povračila stroškov prehrane med delom in prevoza na delo
474	Prispevki delodajalca za socialno varnost
4740	Prispevki delodajalca za pokojninsko in invalidsko zavarovanje
4741	Prispevki delodajalca za druga socialna zavarovanja
475	Premije za dodatno pokojninsko zavarovanje
479	Drugi stroški dela
48	Drugi stroški
480	Dajatve, ki niso odvisne od stroškov dela
485	Članarine
489	Drugi stroški
5	PROSTI RAZRED
6	ZALOGE PROIZVODOV, STORITEV, BLAGA IN NEKRATKOROČNIH SREDSTEV (SKUPINE ZA ODTUJITEV) ZA PRODAJO
7	ODHODKI IN PRIHODKI
72	Prevrednotovalni poslovni odhodki
720	Prevrednotovalni poslovni odhodki pri osnovnih sredstvih
721	Prevrednotovalni poslovni odhodki pri terjatvah
74	Finančni odhodki
744	Finančni odhodki iz posojil, prejetih od bank
745	Finančni odhodki iz drugih finančnih obveznosti
748	Finančni odhodki iz poslovnih obveznosti
75	Drugi odhodki
750	Denarne kazni in odškodnine
759	Drugi odhodki
76	Čisti prihodki od prodaje
760	Čisti prihodki od prodaje storitev na domačem trgu
761	Čisti prihodki od prodaje storitev na trgu EU
762	Čisti prihodki od prodaje storitev na trgu zunaj EU
768	Drugi poslovni prihodki
769	Prevrednotovalni poslovni prihodki
77	Finančni prihodki
772	Finančni prihodki iz danih posojil
777	Finančni prihodki iz poslovnih terjatev
78	Drugi prihodki
780	Prejete odškodnine in kazni
789	Drugi prihodki
8	POSLOVNI IZID
80	Izkazani poslovni izid
800	Poslovni izid pred obdavčitvijo
81	Davek iz dobička
810	Davek od dohodkov pravnih oseb
89	Čisti poslovni izid
890	Čisti poslovni izid obračunskega obdobja
9	KAPITAL, DOLGOROČNE OBVEZNOSTI (DOLGOVI) IN DOLGOROČNE REZERVACIJE
90	Vpoklicani kapital
900	Osnovni kapital
91	Kapitalske rezerve
910	Kapitalske rezerve
92	Rezerve iz dobička
920	Zakonske rezerve
93	Preneseni čisti poslovni izid
930	Preneseni čisti dobiček
931	Prenesena čista izguba
935	Čisti dobiček poslovnega leta
936	Čista izguba poslovnega leta
96	Dolgoročne finančne obveznosti
960	Dolgoročna posojila, dobljena pri bankah
963	Dolgoročna posojila, dobljena od lastnikov
97	Dolgoročne poslovne obveznosti
99	Izvenbilančni konti
TXT;

    /**
     * @inheritDoc
     */
    public function run(): void
    {
        $existing = $this->fetchRow('SELECT COUNT(*) AS cnt FROM accounts');
        if ($existing && (int)$existing['cnt'] > 0) {
            $this->getIo()?->warning(
                'Tabela accounts ni prazna; seed ne bo ničesar spremenil. Najprej izpraznite tabelo.',
            );

            return;
        }

        $this->table('accounts')->insert(self::buildRows(self::CHART))->save();
    }

    /**
     * Builds rows with ids, parent ids and nested-set values from the CODE<TAB>NAME list.
     *
     * @param string $chart Chart text.
     * @return array<int, array<string, mixed>>
     */
    public static function buildRows(string $chart): array
    {
        $nodes = [];
        $children = ['' => []];
        $id = 0;
        foreach (preg_split('/\R/', trim($chart)) ?: [] as $line) {
            [$code, $name] = explode("\t", $line, 2);
            $parentCode = strlen($code) > 1 ? substr($code, 0, -1) : null;
            if ($parentCode !== null && !isset($nodes[$parentCode])) {
                throw new RuntimeException(sprintf('Konto %s nima nadrejenega konta %s.', $code, $parentCode));
            }
            $nodes[$code] = [
                'id' => ++$id,
                'parent_id' => $parentCode === null ? null : $nodes[$parentCode]['id'],
                'code' => $code,
                'name' => $name,
                'lft' => 0,
                'rght' => 0,
                'level' => strlen($code) - 1,
            ];
            $children[$parentCode ?? ''][] = $code;
            $children[$code] = [];
        }

        $counter = 0;
        $walk = function (string $parent) use (&$walk, &$nodes, &$children, &$counter): void {
            foreach ($children[$parent] as $code) {
                $nodes[$code]['lft'] = ++$counter;
                $walk((string)$code);
                $nodes[$code]['rght'] = ++$counter;
            }
        };
        $walk('');

        $now = date('Y-m-d H:i:s');

        return array_map(fn($n) => $n + ['created' => $now, 'modified' => $now], array_values($nodes));
    }
}
