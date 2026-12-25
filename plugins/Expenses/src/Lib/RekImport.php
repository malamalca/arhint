<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Reads the totals of a REK-O XML file (eDavki, REK_O_1.xsd) into the input fields of Payroll.
 *
 * Analytical items of all recipients are summed; the "O" (calculated) amounts are used:
 *
 *   A052 income by type (A051): 1101 pay -> gross, 1111/1112/1151/1190 bonuses and 1104 taxable
 *     reimbursements -> benefits
 *   A071O-A075O employee contributions (A075O total); A072aO compulsory health contribution
 *     goes to other deductions
 *   A081O employer pension and disability contribution; A086O employer total
 *   A093 income tax withheld
 *   B04, B05 reimbursements of meal and commuting costs
 *
 * S08 (net pay), when present, is compared with the net pay Payroll computes.
 */
class RekImport
{
    /**
     * Income types (vrsta dohodka) and the Payroll field they are booked to.
     * Numeric string keys are cast to int by PHP.
     */
    public const INCOME_TYPES = [
        '1101' => 'gross',
        '1104' => 'benefits',
        '1111' => 'benefits',
        '1112' => 'benefits',
        '1151' => 'benefits',
        '1190' => 'benefits',
    ];

    /**
     * Parses a REK-O XML document.
     *
     * @param string $xml File contents.
     * @return array{amounts: array<string, float>, title: string, date: string, payment_date: string|null,
     *   income_types: array<string>, recipients: int, warnings: array<string>}
     * @throws \RuntimeException When the file is not a REK-O document.
     */
    public static function parse(string $xml): array
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($xml) !== '' && $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new RuntimeException(__d('expenses', 'The file is not a valid XML document.'));
        }

        $header = self::first($doc->documentElement, 'REK_O');
        if ($header === null) {
            throw new RuntimeException(__d('expenses', 'The file is not a REK-O form.'));
        }
        $items = $doc->getElementsByTagNameNS('*', 'AnalyticalDataItem');
        if ($items->length === 0) {
            throw new RuntimeException(__d('expenses', 'The REK-O form has no analytical data.'));
        }

        $amounts = array_fill_keys(array_keys(Payroll::FIELDS), 0.0);
        $warnings = [];
        $incomeTypes = [];
        $netReported = null;

        foreach ($items as $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            foreach (self::children($item, 'IncomeTax') as $incomeTax) {
                $type = self::text($incomeTax, 'A051') ?? '';
                $income = self::amount($incomeTax, 'A052');
                $incomeTypes[$type] = true;
                $field = self::INCOME_TYPES[$type] ?? null;
                if ($field === null) {
                    $field = 'gross';
                    $warnings[$type] = __d(
                        'expenses',
                        'Income type {0} is not known; its amount was added to the gross pay. Check it.',
                        $type,
                    );
                }
                $amounts[$field] += $income;
            }

            $ozp = self::amount($item, 'A072aO');
            $employee = self::amount($item, 'A075O');
            if ($employee === 0.0) {
                foreach (['A071O', 'A072O', 'A072aO', 'A072bO', 'A073O', 'A074O'] as $tag) {
                    $employee += self::amount($item, $tag);
                }
            }
            $topUp = self::employerPaidDifference($item, $employee);
            $amounts['employee_contributions'] += $employee - $ozp - $topUp;
            $amounts['other_deductions'] += $ozp;

            $pension = self::amount($item, 'A081O');
            $employer = self::amount($item, 'A086O');
            if ($employer === 0.0) {
                foreach (['A081O', 'A082O', 'A082aO', 'A083O', 'A084O', 'A085O'] as $tag) {
                    $employer += self::amount($item, $tag);
                }
            }
            $amounts['employer_pension'] += $pension;
            $amounts['employer_contributions'] += $employer - $pension + $topUp;

            $amounts['income_tax'] += self::amount($item, 'A093');
            $amounts['reimbursements'] += self::amount($item, 'B04') + self::amount($item, 'B05');

            if (self::text($item, 'S08') !== null) {
                $netReported = ($netReported ?? 0.0) + self::amount($item, 'S08');
            }
        }

        $amounts = array_map(fn(float $a): float => round($a, 2), $amounts);

        if ($netReported !== null && abs(Payroll::net($amounts) - $netReported) >= 0.005) {
            $warnings[] = __d(
                'expenses',
                'The net pay {0} differs from the net pay {1} on the form. Check the amounts.',
                number_format(Payroll::net($amounts), 2, ',', '.'),
                number_format($netReported, 2, ',', '.'),
            );
        }

        $start = self::period(self::text($header, 'F011Start'));
        $paymentDate = self::text($header, 'F012');
        if ($start === null) {
            $paymentDay = $paymentDate !== null ? Date::parseDate($paymentDate, 'yyyy-MM-dd') : null;
            $start = ($paymentDay ?? Date::today())->startOfMonth();
            $end = $start;
        } else {
            $end = self::period(self::text($header, 'F011End')) ?? $start;
        }
        $period = $start->format('m/Y') === $end->format('m/Y')
            ? $start->format('m/Y')
            : $start->format('m/Y') . '–' . $end->format('m/Y');

        $onlyBenefits = $amounts['gross'] === 0.0 && $amounts['compensations'] === 0.0;

        return [
            'amounts' => $amounts,
            'title' => $onlyBenefits
                ? __d('expenses', 'Bonus {0}', $period)
                : __d('expenses', 'Payroll {0}', $period),
            'date' => $end->endOfMonth()->format('Y-m-d'),
            'payment_date' => $paymentDate,
            'income_types' => array_map('strval', array_keys($incomeTypes)),
            'recipients' => $items->length,
            'warnings' => array_values($warnings),
        ];
    }

    /**
     * Employee contributions on P02 are included in A075, but the employer bears them.
     * Only reclassify the difference when the contribution breakdown corroborates S08.
     * Leave unrelated net discrepancies visible to the existing reconciliation check.
     */
    private static function employerPaidDifference(DOMElement $item, float $employee): float
    {
        $bases = [];
        foreach (self::children($item, 'Contribution') as $row) {
            $key = self::text($row, 'A061');
            $bases[$key] = ($bases[$key] ?? 0.0) + self::amount($row, 'A062');
        }
        $difference = $bases['P02'] ?? 0.0;
        $gross = $bases['P01'] ?? 0.0;
        if ($difference <= 0 || $gross <= 0 || self::text($item, 'S08') === null) {
            return 0.0;
        }
        $topUp = round(self::amount($item, 'S08') + $employee + self::amount($item, 'A093') - $gross, 2);
        $share = $difference / ($gross + $difference);
        $expected = 0.0;
        foreach (['A071O', 'A072O', 'A072bO', 'A073O', 'A074O'] as $tag) {
            $expected += round(self::amount($item, $tag) * $share, 2);
        }

        return $topUp > 0 && abs($expected - $topUp) < 0.005 ? $topUp : 0.0;
    }

    /**
     * Parses a "MM.YYYY" period into the first day of the month.
     *
     * @param string|null $value Value.
     * @return \Cake\I18n\Date|null
     */
    private static function period(?string $value): ?Date
    {
        if ($value === null || !preg_match('/^(\d{2})\.(\d{4})$/', $value, $m)) {
            return null;
        }

        return new Date(sprintf('%s-%s-01', $m[2], $m[1]));
    }

    /**
     * Direct children with the local name.
     *
     * @param \DOMElement $parent Parent.
     * @param string $name Local name.
     * @return array<\DOMElement>
     */
    private static function children(DOMElement $parent, string $name): array
    {
        $result = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $result[] = $child;
            }
        }

        return $result;
    }

    /**
     * First descendant with the local name.
     *
     * @param \DOMElement|null $parent Parent.
     * @param string $name Local name.
     * @return \DOMElement|null
     */
    private static function first(?DOMElement $parent, string $name): ?DOMElement
    {
        if ($parent === null) {
            return null;
        }
        $node = $parent->getElementsByTagNameNS('*', $name)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    /**
     * Trimmed text of a direct child, null when missing or empty.
     *
     * @param \DOMElement $parent Parent.
     * @param string $name Local name.
     * @return string|null
     */
    private static function text(DOMElement $parent, string $name): ?string
    {
        $child = self::children($parent, $name)[0] ?? null;
        $value = $child === null ? '' : trim($child->textContent);

        return $value === '' ? null : $value;
    }

    /**
     * Amount of a direct child, 0 when missing.
     *
     * @param \DOMElement $parent Parent.
     * @param string $name Local name.
     * @return float
     */
    private static function amount(DOMElement $parent, string $name): float
    {
        return (float)str_replace(',', '.', self::text($parent, $name) ?? '0');
    }
}
