<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\Core\Configure;
use DOMDocument;
use DOMElement;
use Payrolls\Model\Entity\PayrollRun;
use RuntimeException;

/**
 * REK-O form (eDavki, REK_O_1.xsd with REK_O_Analytical_1.xsd) of a payroll run.
 *
 *  - Salary runs: income type 1001, A051 1101; overtime in M03, taxable reimbursements above the
 *    Uredba as A051 1104 linked to B04/B05 (A054) and M05.
 *  - Other income runs: income type 1151, winter allowance A051 1112, performance bonus A051 1111.
 *
 * Payment accounts and references (SI19 tax number - type of duty) follow the FURS accounts for
 * contributions and withholding tax; they can be overridden in Configure `Payrolls.rek.accounts`.
 */
class RekExport
{
    public const NS = 'http://edavki.durs.si/Documents/Schemas/REK_O_1.xsd';
    public const NS_EDP = 'http://edavki.durs.si/Documents/Schemas/EDP-Common-1.xsd';
    public const NS_PODO = 'http://edavki.durs.si/Documents/Schemas/REK_O_Analytical_1.xsd';

    /**
     * Header fields: [account, type of duty].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const ACCOUNTS = [
        'F101' => ['01100-8881000030', '40002'],
        'F201' => ['01100-8882000003', '44008'],
        'F202' => ['01100-8883000073', '45004'],
        'F202a' => ['01100-8883000073', '45004'],
        'F202b' => ['01100-8883000073', '45004'],
        'F203' => ['01100-8881000030', '43001'],
        'F204' => ['01100-8881000030', '42005'],
        'F301' => ['01100-8882000003', '44008'],
        'F302' => ['01100-8883000073', '45004'],
        'F302a' => ['01100-8883000073', '45004'],
        'F303' => ['01100-8881000030', '43001'],
        'F304' => ['01100-8881000030', '42005'],
        'F305' => ['01100-8883000073', '45004'],
        'F306' => ['01100-8882000003', '44008'],
    ];

    /**
     * Header field => analytical field (calculated amounts).
     *
     * @var array<string, string>
     */
    private const SUMS = [
        'F201' => 'A071', 'F202' => 'A072', 'F202a' => 'A072a', 'F202b' => 'A072b', 'F203' => 'A073',
        'F204' => 'A074', 'F301' => 'A081', 'F302' => 'A082', 'F302a' => 'A082a', 'F303' => 'A083',
        'F304' => 'A084', 'F305' => 'A085',
    ];

    /**
     * Calculator contribution keys => analytical fields.
     *
     * @var array<string, string>
     */
    private const EMPLOYEE = [
        'pension' => 'A071', 'health' => 'A072', 'longterm_care' => 'A072b', 'parental' => 'A073',
        'unemployment' => 'A074',
    ];

    /**
     * @var array<string, string>
     */
    private const EMPLOYER = [
        'pension' => 'A081', 'health' => 'A082', 'longterm_care' => 'A082a', 'parental' => 'A083',
        'unemployment' => 'A084', 'injury' => 'A085',
    ];

    /**
     * Builds the REK-O XML.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run with payroll_slips.
     * @param array<string, string> $company name, tax_no, street, zip, city, mat_no.
     * @param array<string, string> $contact name and phone of the responsible person.
     * @param array<string> $warnings Cases the form may not cover exactly, appended.
     * @return string
     * @throws \RuntimeException When required data is missing.
     */
    public static function xml(PayrollRun $run, array $company, array $contact, array &$warnings = []): string
    {
        $taxNo = preg_replace('/\D/', '', $company['tax_no'] ?? '');
        if (strlen((string)$taxNo) !== 8) {
            throw new RuntimeException(__d('payrolls', 'The tax number of the company is missing.'));
        }
        $other = $run->isOther();
        $slips = [];
        foreach ($run->payroll_slips as $slip) {
            $result = $slip->resultData();
            if (($result['gross'] ?? 0) > 0) {
                $slips[] = $result;
            }
        }
        if (!$slips) {
            throw new RuntimeException(__d('payrolls', 'The payroll has no calculated payslips.'));
        }

        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->formatOutput = true;
        $envelope = $doc->createElementNS(self::NS, 'Envelope');
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:edp', self::NS_EDP);
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:podo', self::NS_PODO);
        $doc->appendChild($envelope);

        $header = self::edp($envelope, 'Header');
        $taxpayer = self::edp($header, 'taxpayer');
        self::edp($taxpayer, 'taxNumber', (string)$taxNo);
        self::edp($taxpayer, 'taxpayerType', 'PO');
        self::edp($taxpayer, 'name', $company['name'] ?? '');
        self::edp($taxpayer, 'address1', $company['street'] ?? '');
        self::edp($taxpayer, 'city', $company['city'] ?? '');
        if (preg_match('/^\d{4}$/', $company['zip'] ?? '')) {
            self::edp($taxpayer, 'postNumber', $company['zip']);
            self::edp($taxpayer, 'postName', $company['city'] ?? '');
        }
        self::edp($envelope, 'Signatures');
        $body = self::add($envelope, 'body');
        self::edp($body, 'bodyContent');
        $rek = self::add($body, 'REK');
        $form = self::add($rek, 'REK_O');

        // Analytical data first: the header holds their sums
        $analytical = $doc->createElementNS(self::NS_PODO, 'AnalyticalData');
        $sums = [];
        foreach ($slips as $result) {
            self::item($analytical, $result, $run, $company, $sums, $warnings);
        }

        self::add($form, 'DocumentType', 'O');
        self::add($form, 'F004', 'false');
        self::add($form, 'F008', $contact['name'] ?? '');
        if (!empty($contact['phone'])) {
            self::add($form, 'F009', $contact['phone']);
        }
        self::add($form, 'F010', $other ? '1151' : '1001');
        self::add($form, 'F010a', 'false');
        self::add($form, 'F011Start', $other ? $run->period->format('01.Y') : $run->period->format('m.Y'));
        if ($other) {
            self::add($form, 'F011End', $run->period->format('m.Y'));
        }
        self::add($form, 'F012', $run->payment_date->format('Y-m-d'));
        self::add($form, 'F101R', self::account('F101', (string)$taxNo));
        self::add($form, 'F101P', self::money($sums['A093'] ?? 0));
        foreach (self::SUMS as $field => $source) {
            if ($field === 'F202a' && $other) {
                continue;
            }
            $amount = self::money($sums[$source] ?? 0);
            self::add($form, $field . 'R', self::account($field, (string)$taxNo));
            self::add($form, $field . 'O', $amount);
            self::add($form, $field . 'P', $amount);
        }
        self::add($form, 'F306R', self::account('F306', (string)$taxNo));
        $rek->appendChild($analytical);

        return (string)$doc->saveXML();
    }

    /**
     * Analytical item of one employee.
     *
     * @param \DOMElement $parent AnalyticalData.
     * @param array<string, mixed> $r Result of the payslip.
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @param array<string, string> $company Company.
     * @param array<string, float> $sums Sums of the analytical amounts, updated.
     * @param array<string> $warnings Warnings, appended.
     * @return void
     */
    private static function item(
        DOMElement $parent,
        array $r,
        PayrollRun $run,
        array $company,
        array &$sums,
        array &$warnings,
    ): void {
        $employee = $r['employee'] ?? [];
        $name = trim((string)($employee['name'] ?? ''));
        $taxNo = preg_replace('/\D/', '', (string)($employee['tax_no'] ?? ''));
        if (strlen((string)$taxNo) !== 8) {
            throw new RuntimeException(__d('payrolls', '{0}: the tax number is missing.', $name));
        }
        $other = ($r['kind'] ?? '') === 'other';
        $pay = $r['pay'] ?? [];
        $hours = $r['hours'] ?? [];

        $item = self::podo($parent, 'AnalyticalDataItem');
        self::podo($item, 'A001', (string)$taxNo);
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $surname = count($parts) > 1 ? (string)array_pop($parts) : '';
        self::podo($item, 'A003', implode(' ', $parts));
        if ($surname !== '') {
            self::podo($item, 'A003a', $surname);
        }
        self::podo($item, 'A004', 'R');
        if (!$other) {
            self::podo($item, 'A011a', 'false');
            self::podo($item, 'A012', 'false');
        }
        foreach (['A014', 'A017', 'A020', 'A021'] as $flag) {
            self::podo($item, $flag, 'false');
        }
        if (!$other) {
            self::podo($item, 'A028', 'true');
            self::podo($item, 'A028_' . $run->period->format('m'), 'true');
            self::podo($item, 'A032', 'false');
        }

        $taxableExtra = (float)($pay['meal_taxable'] ?? 0) + (float)($pay['commute_taxable'] ?? 0);
        if ($other) {
            $pay = ['winter' => $r['winter_exempt'], 'performance' => $r['performance_total']];
            if ($pay['performance'] > 0 && empty($r['input']['performance_eligible'])) {
                throw new RuntimeException(__d('payrolls', 'Confirm eligibility for performance pay before export.'));
            }
            foreach (['1112' => 'winter', '1111' => 'performance'] as $type => $key) {
                if (!empty($pay[$key])) {
                    $income = self::podo($item, 'IncomeTax');
                    self::podo($income, 'A051', (string)$type);
                    self::podo($income, 'A052', self::money($pay[$key]));
                    if ($key === 'performance' || !empty($r['winter_taxable'])) {
                        self::podo($income, 'A052a', self::money($r[$key . '_taxable'] ?? $r['taxable_income']));
                    }
                }
            }
        } else {
            $income = self::podo($item, 'IncomeTax');
            self::podo($income, 'A051', '1101');
            self::podo($income, 'A052', self::money((float)$r['gross'] - $taxableExtra));
            if ($taxableExtra > 0) {
                $income = self::podo($item, 'IncomeTax');
                self::podo($income, 'A051', '1104');
                self::podo($income, 'A052', self::money($taxableExtra));
                // Reimbursements above the Uredba included in the tax base, linked to their B field
                foreach (['B04' => 'meal_taxable', 'B05' => 'commute_taxable'] as $field => $key) {
                    if (!empty($pay[$key])) {
                        $link = self::podo($item, 'A054');
                        self::podo($link, 'A054a', $field);
                        self::podo($link, 'A054z', self::money($pay[$key]));
                    }
                }
            }
        }

        $paidHours = (int)round(
            ($hours['worked'] ?? 0) + ($hours['holiday'] ?? 0) + ($hours['vacation'] ?? 0) + ($hours['sick'] ?? 0),
        );
        $base = (float)($other ? $r['performance_total'] : ($r['contribution_base'] ?? 0));
        if ($base > 0) {
            $contribution = self::podo($item, 'Contribution');
            self::podo($contribution, 'A061', $other ? 'P04' : 'P01');
            self::podo($contribution, 'A062', self::money($other ? $base : $r['gross']));
            if (!$other) {
                $contribution = self::podo($item, 'Contribution');
                self::podo($contribution, 'A061', 'P01a');
                self::podo($contribution, 'A062', self::money($r['gross']));
                self::podo($contribution, 'A062a', (string)$paidHours);
            }
        }
        $topUp = (array)($r['top_up_by_type'] ?? []);
        if (!$other && $base > (float)$r['gross']) {
            $contribution = self::podo($item, 'Contribution');
            self::podo($contribution, 'A061', 'P02');
            self::podo($contribution, 'A062', self::money($base - (float)$r['gross']));
            // Older booked slips contain only the total, but include the original rates.
            if (!$topUp) {
                foreach ($r['rates']['employee'] ?? [] as $key => $rate) {
                    $topUp[$key] = round(($base - (float)$r['gross']) * $rate / 100, 2);
                }
            }
        }
        if (round(array_sum($topUp), 2) !== (float)($r['employer_top_up'] ?? 0)) {
            throw new RuntimeException(__d('payrolls', 'Inconsistent payroll totals. Recalculate the payroll.'));
        }

        $employeeTotal = 0.0;
        $values = ['A072a' => (float)($r['ozp'] ?? 0)];
        foreach (self::EMPLOYEE as $key => $field) {
            $values[$field] = (float)($r['employee_contributions'][$key] ?? 0) + (float)($topUp[$key] ?? 0);
        }
        foreach (['A071', 'A072', 'A072a', 'A072b', 'A073', 'A074'] as $field) {
            if ($field === 'A072a' && $other) {
                continue;
            }
            $amount = $values[$field];
            $employeeTotal += $amount;
            self::amounts($item, $field, $amount, $sums);
        }
        self::amounts($item, 'A075', $employeeTotal, $sums);
        $employerTotal = 0.0;
        foreach (self::EMPLOYER as $key => $field) {
            $amount = (float)($r['employer_contributions'][$key] ?? 0);
            $employerTotal += $amount;
            self::amounts($item, $field, $amount, $sums);
        }
        self::amounts($item, 'A086', $employerTotal, $sums);

        $tax = (float)($r['tax'] ?? 0);
        self::podo($item, 'D11', 'false');
        self::podo($item, 'A090', 'false');
        self::podo($item, 'A091', self::money($tax));
        self::podo($item, 'A092', self::money(0));
        self::podo($item, 'A093', self::money($tax));
        $sums['A093'] = ($sums['A093'] ?? 0) + $tax;

        if ($other) {
            return;
        }

        self::podo($item, 'B04', self::money($r['meal'] ?? 0));
        self::podo($item, 'B05', self::money($r['commute'] ?? 0));

        $period = [
            $r['employment_from'] ?? $run->period->format('Y-m-d'),
            $r['employment_to'] ?? $run->period->endOfMonth()->format('Y-m-d'),
        ];
        $overtime = (float)($pay['overtime'] ?? 0);
        $m01 = self::podo($item, 'M01');
        self::podo($m01, 'M01U', (string)$paidHours);
        self::podo($m01, 'M01Z', self::money((float)$r['gross'] - $overtime - $taxableExtra));
        self::podo($m01, 'M01OD', $period[0]);
        self::podo($m01, 'M01DO', $period[1]);
        if ($overtime > 0) {
            $m03 = self::podo($item, 'M03');
            self::podo($m03, 'M03U', (string)(int)round((float)($hours['overtime'] ?? 0)));
            self::podo($m03, 'M03Z', self::money($overtime));
            self::podo($m03, 'M03OD', $period[0]);
            self::podo($m03, 'M03DO', $period[1]);
        }
        if ($taxableExtra > 0) {
            $m05 = self::podo($item, 'M05');
            self::podo($m05, 'M05Z', self::money($taxableExtra));
            self::podo($m05, 'M05OD', $period[0]);
            self::podo($m05, 'M05DO', $period[1]);
        }
        if ($base > (float)$r['gross']) {
            $m08 = self::podo($item, 'M08');
            self::podo($m08, 'M08Z', self::money($base - (float)$r['gross']));
            self::podo($m08, 'M08OD', $period[0]);
            self::podo($m08, 'M08DO', $period[1]);
        }

        // S fields: base pay, performance part, allowances, compensations, net pay, hours
        $hourly = (float)($r['hourly'] ?? 0);
        $seniorityPct = (float)($employee['seniority_pct'] ?? 0);
        $workHours = (float)($hours['worked'] ?? 0) + (float)($hours['overtime'] ?? 0);
        $s04 = (float)($pay['bonus'] ?? 0);
        $s07 = (float)($pay['holiday'] ?? 0) + (float)($pay['vacation'] ?? 0) + (float)($pay['sick'] ?? 0);
        $s05 = round($hourly * $seniorityPct / 100 * $workHours, 2)
            + max(0.0, round($overtime - $hourly * (1 + $seniorityPct / 100) * (float)($hours['overtime'] ?? 0), 2));
        $s03 = (float)$r['gross'] - $taxableExtra - $s04 - $s05 - $s07;
        $matNo = preg_replace('/\D/', '', $company['mat_no'] ?? '');
        self::podo($item, 'S01', str_pad(substr((string)$matNo, 0, 10), 10, '0', STR_PAD_RIGHT));
        self::podo($item, 'S02', (string)Configure::read('Payrolls.rek.collectiveAgreement', '999'));
        self::podo($item, 'S03', self::money($s03));
        self::podo($item, 'S04', self::money($s04));
        self::podo($item, 'S05', self::money($s05));
        self::podo($item, 'S06', self::money(0));
        self::podo($item, 'S07', self::money($s07));
        self::podo($item, 'S08', self::money($r['net'] ?? 0));
        self::podo($item, 'S09', (string)(int)round($paidHours + (float)($hours['overtime'] ?? 0)));
    }

    /**
     * Calculated (O) and payable (P) amount of an analytical field, added to the sums.
     *
     * @param \DOMElement $item Item.
     * @param string $field Field without suffix.
     * @param float $amount Amount.
     * @param array<string, float> $sums Sums.
     * @return void
     */
    private static function amounts(DOMElement $item, string $field, float $amount, array &$sums): void
    {
        self::podo($item, $field . 'O', self::money($amount));
        self::podo($item, $field . 'P', self::money($amount));
        $sums[$field] = ($sums[$field] ?? 0) + round($amount, 2);
    }

    /**
     * Payment account with the reference of a header field.
     *
     * @param string $field Header field.
     * @param string $taxNo Tax number of the company.
     * @return string
     */
    private static function account(string $field, string $taxNo): string
    {
        $accounts = (array)Configure::read('Payrolls.rek.accounts') + self::ACCOUNTS;
        [$account, $type] = $accounts[$field];

        return sprintf('SI56%s SI19 %s-%s', $account, $taxNo, $type);
    }

    /**
     * @param string|float|int $amount Amount.
     * @return string
     */
    private static function money(float|int|string $amount): string
    {
        return number_format(round((float)$amount, 2), 2, '.', '');
    }

    /**
     * Child in the REK_O namespace.
     *
     * @param \DOMElement $parent Parent.
     * @param string $name Name.
     * @param string|null $value Text.
     * @return \DOMElement
     */
    private static function add(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        return self::child($parent, self::NS, $name, $value);
    }

    /**
     * @param \DOMElement $parent Parent.
     * @param string $name Name.
     * @param string|null $value Text.
     * @return \DOMElement
     */
    private static function edp(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        return self::child($parent, self::NS_EDP, 'edp:' . $name, $value);
    }

    /**
     * @param \DOMElement $parent Parent.
     * @param string $name Name.
     * @param string|null $value Text.
     * @return \DOMElement
     */
    private static function podo(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        return self::child($parent, self::NS_PODO, $name, $value);
    }

    /**
     * @param \DOMElement $parent Parent.
     * @param string $ns Namespace.
     * @param string $name Qualified name.
     * @param string|null $value Text.
     * @return \DOMElement
     */
    private static function child(DOMElement $parent, string $ns, string $name, ?string $value): DOMElement
    {
        /** @var \DOMDocument $doc */
        $doc = $parent->ownerDocument;
        $element = $doc->createElementNS($ns, $name);
        if ($value !== null) {
            $element->appendChild($doc->createTextNode($value));
        }
        $parent->appendChild($element);

        return $element;
    }
}
