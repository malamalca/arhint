<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;

/**
 * Income statement (izkaz poslovnega izida, različica I) with AOP items as in the AJPES form.
 *
 * Leaf items take balances of accounts by code prefix; an account belongs to the item with the
 * longest matching prefix (e.g. 4740 to AOP 141, other 474x to AOP 142). Revenue items show
 * credit minus debit, cost and expense items debit minus credit. Totals are computed from items.
 * The year-end closing booking order is left out, so the statement also works after closing.
 */
class IncomeStatement
{
    /**
     * Revenue leaf items (credit saldo).
     *
     * @var array<int, array<string>>
     */
    private const REVENUES = [
        112 => ['760'],
        116 => ['761'],
        119 => ['762'],
        125 => ['768', '769'],
        162 => ['772'],
        165 => ['777'],
        159 => ['77'],
        180 => ['78'],
    ];

    /**
     * Cost and expense leaf items (debit saldo).
     *
     * @var array<int, array<string>>
     */
    private const EXPENSES = [
        131 => ['400', '401', '402', '404'],
        132 => ['403'],
        133 => ['40'],
        135 => ['411'],
        136 => ['413'],
        137 => ['414'],
        138 => ['41'],
        140 => ['470', '471'],
        141 => ['4740'],
        142 => ['474'],
        143 => ['47'],
        145 => ['43'],
        146 => ['720'],
        147 => ['72'],
        150 => ['48'],
        171 => ['744'],
        173 => ['745', '74'],
        176 => ['748'],
        181 => ['75'],
        184 => ['810', '81'],
    ];

    /**
     * Items: AOP => [label, level, formula]. A formula is a list of AOP numbers, negative to subtract.
     *
     * @var array<int, array{0: string, 1: int, 2?: array<int>}>
     */
    private const ITEMS = [
        110 => ['A. Čisti prihodki od prodaje', 0, [111, 115, 118]],
        111 => ['I. Čisti prihodki od prodaje na domačem trgu', 1, [112, 113, 114]],
        112 => ['1. Čisti prihodki od prodaje proizvodov in storitev razen najemnin', 2],
        113 => ['2. Čisti prihodki od najemnin', 2],
        114 => ['3. Čisti prihodki od prodaje blaga in materiala', 2],
        115 => ['II. Čisti prihodki od prodaje na trgu EU', 1, [116, 117]],
        116 => ['1. Čisti prihodki od prodaje proizvodov in storitev', 2],
        117 => ['2. Čisti prihodki od prodaje blaga in materiala', 2],
        118 => ['III. Čisti prihodki od prodaje na trgu izven EU', 1, [119, 120]],
        119 => ['1. Čisti prihodki od prodaje proizvodov in storitev', 2],
        120 => ['2. Čisti prihodki od prodaje blaga in materiala', 2],
        121 => ['B. Povečanje vrednosti zalog proizvodov in nedokončane proizvodnje', 0],
        122 => ['C. Zmanjšanje vrednosti zalog proizvodov in nedokončane proizvodnje', 0],
        123 => ['Č. Usredstveni lastni proizvodi in lastne storitve', 0],
        124 => ['D. Subvencije, dotacije, regresi, kompenzacije in drugi prihodki, povezani s poslovnimi učinki', 0],
        125 => ['E. Drugi poslovni prihodki', 0],
        126 => ['F. Kosmati donos iz poslovanja', 0, [110, 121, -122, 123, 124, 125]],
        127 => ['G. Poslovni odhodki', 0, [128, 139, 144, 148]],
        128 => ['I. Stroški blaga, materiala in storitev', 1, [129, 130, 134]],
        129 => ['1. Nabavna vrednost prodanega blaga in materiala', 2],
        130 => ['2. Stroški porabljenega materiala', 2, [131, 132, 133]],
        131 => ['a) stroški materiala', 3],
        132 => ['b) stroški energije', 3],
        133 => ['c) drugi stroški materiala', 3],
        134 => ['3. Stroški storitev', 2, [135, 136, 137, 138]],
        135 => ['a) transportne storitve', 3],
        136 => ['b) najemnine', 3],
        137 => ['c) povračila stroškov zaposlencem v zvezi z delom', 3],
        138 => ['d) drugi stroški storitev', 3],
        139 => ['II. Stroški dela', 1, [140, 141, 142, 143]],
        140 => ['1. Stroški plač', 2],
        141 => ['2. Stroški pokojninskih zavarovanj', 2],
        142 => ['3. Stroški drugih socialnih zavarovanj', 2],
        143 => ['4. Drugi stroški dela', 2],
        144 => ['III. Odpisi vrednosti', 1, [145, 146, 147]],
        145 => ['1. Amortizacija', 2],
        146 => ['2. Prevrednotovalni poslovni odhodki pri neopredmetenih in opredmetenih osnovnih sredstvih', 2],
        147 => ['3. Prevrednotovalni poslovni odhodki pri obratnih sredstvih', 2],
        148 => ['IV. Drugi poslovni odhodki', 1, [149, 150]],
        149 => ['1. Rezervacije', 2],
        150 => ['2. Drugi stroški', 2],
        151 => ['H. Dobiček iz poslovanja', 0],
        152 => ['I. Izguba iz poslovanja', 0],
        153 => ['J. Finančni prihodki', 0, [155, 160, 163]],
        155 => ['I. Finančni prihodki iz deležev', 1, [156, 157, 158, 159]],
        156 => ['1. Finančni prihodki iz deležev v družbah v skupini', 2],
        157 => ['2. Finančni prihodki iz deležev v pridruženih družbah', 2],
        158 => ['3. Finančni prihodki iz deležev v drugih družbah', 2],
        159 => ['4. Finančni prihodki iz drugih naložb', 2],
        160 => ['II. Finančni prihodki iz danih posojil', 1, [161, 162]],
        161 => ['1. Finančni prihodki iz posojil, danih družbam v skupini', 2],
        162 => ['2. Finančni prihodki iz posojil, danih drugim', 2],
        163 => ['III. Finančni prihodki iz poslovnih terjatev', 1, [164, 165]],
        164 => ['1. Finančni prihodki iz poslovnih terjatev do družb v skupini', 2],
        165 => ['2. Finančni prihodki iz poslovnih terjatev do drugih', 2],
        166 => ['K. Finančni odhodki', 0, [168, 169, 174]],
        168 => ['I. Finančni odhodki iz oslabitve in odpisov finančnih naložb', 1],
        169 => ['II. Finančni odhodki iz finančnih obveznosti', 1, [170, 171, 172, 173]],
        170 => ['1. Finančni odhodki iz posojil, prejetih od družb v skupini', 2],
        171 => ['2. Finančni odhodki iz posojil, prejetih od bank', 2],
        172 => ['3. Finančni odhodki iz izdanih obveznic', 2],
        173 => ['4. Finančni odhodki iz drugih finančnih obveznosti', 2],
        174 => ['III. Finančni odhodki iz poslovnih obveznosti', 1, [175, 176, 177]],
        175 => ['1. Finančni odhodki iz poslovnih obveznosti do družb v skupini', 2],
        176 => ['2. Finančni odhodki iz obveznosti do dobaviteljev in meničnih obveznosti', 2],
        177 => ['3. Finančni odhodki iz drugih poslovnih obveznosti', 2],
        178 => ['L. Drugi prihodki', 0, [179, 180]],
        179 => ['I. Subvencije, dotacije in podobni prihodki, ki niso povezani s poslovnimi učinki', 1],
        180 => ['II. Drugi finančni prihodki in ostali prihodki', 1],
        181 => ['M. Drugi odhodki', 0],
        182 => ['N. Celotni dobiček', 0],
        183 => ['O. Celotna izguba', 0],
        184 => ['P. Davek iz dobička', 0],
        185 => ['R. Odloženi davki', 0],
        186 => ['S. Čisti dobiček obračunskega obdobja', 0],
        187 => ['Š. Čista izguba obračunskega obdobja', 0],
    ];

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     */
    public function __construct(private string $ownerId)
    {
    }

    /**
     * Income statement for the period.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array{items: array<int, array{label: string, level: int, total: bool, amount: float}>, unmapped: array<string, float>}
     */
    public function build(Date $from, Date $to): array
    {
        $codes = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
            ->select(['id', 'code'])
            ->all()
            ->combine('id', 'code')
            ->toArray();

        $amounts = array_fill_keys(array_keys(self::ITEMS), 0.0);
        $unmapped = [];
        $balances = (new Ledger($this->ownerId))->balances($from, $to, YearEndClosing::KIND_CLOSING);
        foreach ($balances as $row) {
            $code = (string)($codes[$row['account_id']] ?? '');
            if (!in_array(substr($code, 0, 1), ['4', '5', '7', '8'], true)) {
                continue;
            }
            $aop = self::aopFor($code);
            if ($aop === null) {
                if (!in_array(substr($code, 0, 2), ['80', '89'], true)) {
                    $unmapped[$code] = round(($unmapped[$code] ?? 0.0) + $row['debit'] - $row['credit'], 2);
                }
                continue;
            }
            $saldo = isset(self::REVENUES[$aop])
                ? $row['credit'] - $row['debit']
                : $row['debit'] - $row['credit'];
            $amounts[$aop] += $saldo;
        }

        // Totals from the bottom up (formulas refer only to lower-level or earlier items).
        $resolve = function (int $aop) use (&$resolve, &$amounts): float {
            $formula = self::ITEMS[$aop][2] ?? null;
            if ($formula === null) {
                return round($amounts[$aop], 2);
            }
            $sum = 0.0;
            foreach ($formula as $part) {
                $sum += $part < 0 ? -$resolve(-$part) : $resolve($part);
            }
            $amounts[$aop] = round($sum, 2);

            return $amounts[$aop];
        };
        foreach (array_keys(self::ITEMS) as $aop) {
            $resolve($aop);
        }

        $operating = $amounts[126] - $amounts[127];
        $amounts[151] = max(0.0, round($operating, 2));
        $amounts[152] = max(0.0, round(-$operating, 2));
        $total = $operating + $amounts[153] - $amounts[166] + $amounts[178] - $amounts[181];
        $amounts[182] = max(0.0, round($total, 2));
        $amounts[183] = max(0.0, round(-$total, 2));
        $net = $total - $amounts[184] - $amounts[185];
        $amounts[186] = max(0.0, round($net, 2));
        $amounts[187] = max(0.0, round(-$net, 2));

        $items = [];
        foreach (self::ITEMS as $aop => $item) {
            $items[$aop] = [
                'label' => $item[0],
                'level' => $item[1],
                'total' => isset($item[2]) || $item[1] === 0,
                'amount' => round($amounts[$aop], 2),
            ];
        }
        ksort($unmapped, SORT_STRING);

        return ['items' => $items, 'unmapped' => array_filter($unmapped, fn($v) => abs($v) >= 0.005)];
    }

    /**
     * AOP item of an account code: the leaf item with the longest matching prefix.
     *
     * @param string $code Account code.
     * @return int|null
     */
    public static function aopFor(string $code): ?int
    {
        $best = null;
        $bestLength = 0;
        foreach (self::REVENUES + self::EXPENSES as $aop => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($code, $prefix) && strlen($prefix) > $bestLength) {
                    [$best, $bestLength] = [$aop, strlen($prefix)];
                }
            }
        }

        return $best;
    }
}
