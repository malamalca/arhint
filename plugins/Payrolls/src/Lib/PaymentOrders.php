<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use DOMDocument;
use DOMElement;
use Payrolls\Model\Entity\PayrollRun;
use RuntimeException;

/**
 * Payment orders of a payroll run: list for the bank and SEPA credit transfer file
 * (ISO 20022 pain.001.001.03, as accepted by Slovenian banks).
 */
class PaymentOrders
{
    /**
     * Payment of each payslip with a positive payout.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run with slips.
     * @param string|null $reference Creditor reference (e.g. "SI00 2510"); default Payrolls.paymentReference
     *   or "SI99".
     * @return array<array{name: string, street: string, city: string, iban: string, bic: string,
     *   purpose: string, purpose_code: string, reference: string, amount: float}>
     */
    public static function payments(PayrollRun $run, ?string $reference = null): array
    {
        $reference = trim((string)($reference ?: Configure::read('Payrolls.paymentReference', 'SI99')));
        $payments = [];
        foreach ($run->payroll_slips as $slip) {
            $result = $slip->resultData();
            $amount = round((float)($result['payout'] ?? $slip->payout), 2);
            if ($amount < 0) {
                throw new RuntimeException(__d('payrolls', 'The deductions exceed the pay.'));
            }
            if ($amount === 0.0) {
                continue;
            }
            $employee = $result['employee'] ?? [];
            $payments[] = [
                'name' => (string)($employee['name'] ?? $slip->employee?->name),
                'street' => (string)($employee['street'] ?? ''),
                'city' => trim(($employee['zip'] ?? '') . ' ' . ($employee['city'] ?? '')),
                'iban' => (string)($employee['iban'] ?? ''),
                'bic' => (string)($employee['bic'] ?? ''),
                'purpose' => (string)$run->title,
                'purpose_code' => $run->isOther() ? 'BONU' : 'SALA',
                'reference' => $reference,
                'amount' => $amount,
            ];
        }
        $payout = array_sum(array_map(static fn($slip) => (float)$slip->payout, $run->payroll_slips));
        if (round($payout, 2) !== round(array_sum(array_column($payments, 'amount')), 2)) {
            throw new RuntimeException(__d('payrolls', 'Inconsistent payroll totals. Recalculate the payroll.'));
        }

        return $payments;
    }

    /**
     * SEPA credit transfer XML (pain.001.001.03).
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run with slips.
     * @param array{name: string, tax_no: string, street: string, city: string, iban: string, bic: string} $debtor
     *   Company and its bank account.
     * @param array<array<string, mixed>> $payments Result of payments().
     * @param \Cake\I18n\DateTime|null $created Creation time; now by default.
     * @return string
     * @throws \RuntimeException When an account is missing.
     */
    public static function sepaXml(PayrollRun $run, array $debtor, array $payments, ?DateTime $created = null): string
    {
        if (!$payments) {
            throw new RuntimeException(__d('payrolls', 'There are no positive payments.'));
        }
        if (empty($debtor['iban'])) {
            throw new RuntimeException(__d('payrolls', 'The company has no bank account (IBAN) in its contact.'));
        }
        foreach ($payments as $payment) {
            if ($payment['iban'] === '') {
                throw new RuntimeException(__d('payrolls', 'The employee {0} has no IBAN.', $payment['name']));
            }
        }
        $created ??= DateTime::now();
        $total = number_format(array_sum(array_column($payments, 'amount')), 2, '.', '');
        $count = (string)count($payments);

        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->formatOutput = true;
        $ns = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03';
        $root = $doc->createElementNS($ns, 'Document');
        $doc->appendChild($root);
        $add = function (DOMElement $parent, string $name, ?string $value = null) use ($doc, $ns): DOMElement {
            $el = $doc->createElementNS($ns, $name);
            if ($value !== null) {
                $el->appendChild($doc->createTextNode($value));
            }
            $parent->appendChild($el);

            return $el;
        };
        $address = function (DOMElement $parent, string $street, string $city) use ($add): void {
            $adr = $add($parent, 'PstlAdr');
            $add($adr, 'Ctry', 'SI');
            foreach (array_filter([$street, $city]) as $line) {
                $add($adr, 'AdrLine', mb_substr($line, 0, 70));
            }
        };

        $init = $add($root, 'CstmrCdtTrfInitn');
        $header = $add($init, 'GrpHdr');
        $msgId = $created->format('Y-m-d\TH:i:s') . '/' . substr((string)$run->id, 0, 8);
        $add($header, 'MsgId', mb_substr($msgId, 0, 35));
        $add($header, 'CreDtTm', $created->format('Y-m-d\TH:i:s'));
        $add($header, 'NbOfTxs', $count);
        $add($header, 'CtrlSum', $total);
        $party = $add($header, 'InitgPty');
        $add($party, 'Nm', mb_substr($debtor['name'], 0, 70));
        if (!empty($debtor['tax_no'])) {
            $add($add($add($add($party, 'Id'), 'OrgId'), 'Othr'), 'Id', $debtor['tax_no']);
        }

        $info = $add($init, 'PmtInf');
        $add($info, 'PmtInfId', $run->payment_date->format('Ymd') . substr((string)$run->id, 0, 8));
        $add($info, 'PmtMtd', 'TRF');
        $add($info, 'BtchBookg', 'false');
        $add($info, 'NbOfTxs', $count);
        $add($info, 'CtrlSum', $total);
        $type = $add($info, 'PmtTpInf');
        $add($type, 'InstrPrty', 'NORM');
        $add($add($type, 'SvcLvl'), 'Cd', 'SEPA');
        $add($add($type, 'LclInstrm'), 'Prtry', 'SEPA');
        $add($info, 'ReqdExctnDt', $run->payment_date->format('Y-m-d'));
        $dbtr = $add($info, 'Dbtr');
        $add($dbtr, 'Nm', mb_substr($debtor['name'], 0, 70));
        $address($dbtr, $debtor['street'], $debtor['city']);
        $acct = $add($info, 'DbtrAcct');
        $add($add($acct, 'Id'), 'IBAN', self::compact($debtor['iban']));
        $add($acct, 'Ccy', 'EUR');
        $agent = $add($add($info, 'DbtrAgt'), 'FinInstnId');
        if (!empty($debtor['bic'])) {
            $add($agent, 'BIC', $debtor['bic']);
        } else {
            $add($add($agent, 'Othr'), 'Id', 'NOTPROVIDED');
        }

        foreach ($payments as $i => $payment) {
            $reference = self::compact($payment['reference']);
            $tx = $add($info, 'CdtTrfTxInf');
            $id = $add($tx, 'PmtId');
            $add($id, 'InstrId', (string)($i + 1));
            $add($id, 'EndToEndId', $reference !== '' ? $reference : 'NOTPROVIDED');
            $amount = $add($add($tx, 'Amt'), 'InstdAmt', number_format($payment['amount'], 2, '.', ''));
            $amount->setAttribute('Ccy', 'EUR');
            $add($tx, 'ChrgBr', 'SLEV');
            if ($payment['bic'] !== '') {
                $add($add($add($tx, 'CdtrAgt'), 'FinInstnId'), 'BIC', $payment['bic']);
            }
            $cdtr = $add($tx, 'Cdtr');
            $add($cdtr, 'Nm', mb_substr($payment['name'], 0, 70));
            $address($cdtr, $payment['street'], $payment['city']);
            $add($add($add($tx, 'CdtrAcct'), 'Id'), 'IBAN', self::compact($payment['iban']));
            $add($add($tx, 'Purp'), 'Cd', $payment['purpose_code']);
            $strd = $add($add($tx, 'RmtInf'), 'Strd');
            if ($reference !== '') {
                $ref = $add($strd, 'CdtrRefInf');
                $add($add($add($ref, 'Tp'), 'CdOrPrtry'), 'Cd', 'SCOR');
                $add($ref, 'Ref', $reference);
            }
            $add($strd, 'AddtlRmtInf', mb_substr($payment['purpose'], 0, 140));
        }

        return (string)$doc->saveXML();
    }

    /**
     * Removes spaces.
     *
     * @param string $value Value.
     * @return string
     */
    private static function compact(string $value): string
    {
        return strtoupper((string)preg_replace('/\s+/', '', $value));
    }
}
