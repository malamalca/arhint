<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\Datasource\EntityInterface;
use Cake\ORM\TableRegistry;

/**
 * Booking proposal for issued and received invoices (Documents.Invoices).
 *
 * Received invoice:  debit cost account (left empty, per VAT rate) with the base,
 *                    debit input VAT 160x, credit supplier 22x with the total.
 * Issued invoice:    debit customer 12x with the total,
 *                    credit revenue 76x (per VAT rate) with the base, credit output VAT 260x.
 *
 * The invoice must be loaded with DocumentsCounters, InvoicesTaxes, InvoicesItems, Issuers and Receivers.
 * Amounts are also exposed as virtual fields for booking rules (see applyAmounts()).
 */
class InvoiceBooking
{
    /**
     * EU member states except Slovenia (ISO 3166-1 alpha-2, Greece as both GR and EL).
     *
     * @var array<string>
     */
    private const EU = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'GR', 'HR',
        'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SK',
    ];

    /**
     * Returns true when the invoice is a received (supplier) invoice.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return bool
     */
    public static function isReceived(EntityInterface $invoice): bool
    {
        return ($invoice->get('documents_counter')?->get('direction') ?? '') === 'received';
    }

    /**
     * Returns the client on the other side: the issuer of a received invoice, the receiver of an issued one.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return \Cake\Datasource\EntityInterface|null
     */
    public static function counterparty(EntityInterface $invoice): ?EntityInterface
    {
        $client = self::isReceived($invoice) ? $invoice->get('issuer') : $invoice->get('receiver');

        return $client instanceof EntityInterface ? $client : null;
    }

    /**
     * Finds the partner for the invoice's counterparty contact.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return \Expenses\Model\Entity\Partner|null
     */
    public static function partner(EntityInterface $invoice): ?EntityInterface
    {
        $contactId = self::counterparty($invoice)?->get('contact_id');
        if (empty($contactId)) {
            return null;
        }

        /** @var \Expenses\Model\Entity\Partner|null $partner */
        $partner = TableRegistry::getTableLocator()->get('Expenses.Partners')->find()
            ->contain(['Contacts'])
            ->where(['Partners.contact_id' => $contactId])
            ->orderBy(['Partners.role' => self::isReceived($invoice) ? 'DESC' : 'ASC'])
            ->first();

        return $partner;
    }

    /**
     * Amounts of the invoice: total, net_total, vat_total, and per VAT rate base_{rate} and vat_{rate},
     * where rate is the percentage with "_" instead of the decimal point (base_22, vat_9_5, base_0).
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return array<string, float>
     */
    public static function amounts(EntityInterface $invoice): array
    {
        $amounts = [
            'total' => round((float)$invoice->get('total'), 2),
            'net_total' => round((float)$invoice->get('net_total'), 2),
            'vat_total' => 0.0,
        ];
        foreach (self::rates($invoice) as $key => $rate) {
            $amounts['base_' . $key] = $rate['base'];
            $amounts['vat_' . $key] = $rate['vat'];
            $amounts['vat_total'] += $rate['vat'];
        }
        $amounts['vat_total'] = round($amounts['vat_total'], 2);

        return $amounts;
    }

    /**
     * Sets amounts() and the market (SI, EU, OTHER) as virtual fields on the invoice so booking
     * rules can use them (e.g. account 1600 = vat_22, account 220 = -total, filter market = SI).
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return void
     */
    public static function applyAmounts(EntityInterface $invoice): void
    {
        foreach (self::amounts($invoice) as $field => $value) {
            if ($field === 'total' || $field === 'net_total') {
                continue;
            }
            $invoice->set($field, $value, ['setter' => false, 'guard' => false]);
            $invoice->setDirty($field, false);
        }
        // Market of the counterparty (SI, EU or OTHER), so a rule can apply to domestic invoices only.
        $invoice->set('market', self::market($invoice), ['setter' => false, 'guard' => false]);
        $invoice->setDirty('market', false);
    }

    /**
     * Rate of self-assessed VAT (samoobdavčitev, 76. člen ZDDV-1): the general rate; change the lines for
     * a supply at a reduced rate.
     */
    public const REVERSE_CHARGE_PERCENT = 22.0;

    /**
     * Input and output account of self-assessed VAT.
     */
    public const REVERSE_CHARGE_INPUT = '1605';
    public const REVERSE_CHARGE_OUTPUT = '2605';

    /**
     * Self-assessed VAT of a received invoice from the EU or another country that carries no VAT
     * (the recipient calculates and deducts it); 0 for other invoices.
     *
     * Goods imported from outside the EU are taxed at customs instead: remove the lines for those.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return array{base: float, vat: float}
     */
    public static function reverseCharge(EntityInterface $invoice): array
    {
        $none = ['base' => 0.0, 'vat' => 0.0];
        if (!self::isReceived($invoice) || self::market($invoice) === 'SI') {
            return $none;
        }
        $rates = self::rates($invoice);
        if (array_sum(array_column($rates, 'vat')) !== 0.0) {
            return $none;
        }
        $base = empty($rates)
            ? round((float)$invoice->get('net_total'), 2)
            : round(array_sum(array_column($rates, 'base')), 2);

        return ['base' => $base, 'vat' => round($base * self::REVERSE_CHARGE_PERCENT / 100, 2)];
    }

    /**
     * Proposed booking lines: account_id (null when the account must be chosen), debit, credit.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return array<array{account_id: int|null, debit: float, credit: float}>
     */
    public static function propose(EntityInterface $invoice): array
    {
        $received = self::isReceived($invoice);
        $market = self::market($invoice);
        $rates = self::rates($invoice);
        $total = round((float)$invoice->get('total'), 2);

        // Without VAT lines treat the whole net amount as base without VAT.
        if (empty($rates)) {
            $rates['0'] = ['percent' => 0.0, 'base' => round((float)$invoice->get('net_total'), 2), 'vat' => 0.0];
        }

        // Put a cent-level rounding difference into the largest VAT amount, so the proposal balances.
        $diff = round($total - array_sum(array_column($rates, 'base')) - array_sum(array_column($rates, 'vat')), 2);
        if ($diff !== 0.0 && abs($diff) <= 0.05) {
            $largest = array_key_first($rates);
            foreach ($rates as $key => $rate) {
                if (abs($rate['vat']) > abs($rates[$largest]['vat'])) {
                    $largest = $key;
                }
            }
            if ($rates[$largest]['vat'] !== 0.0) {
                $rates[$largest]['vat'] = round($rates[$largest]['vat'] + $diff, 2);
            }
        }

        $codes = $received
            ? ['party' => ['SI' => '220', 'EU' => '221', 'OTHER' => '222'][$market], 'base' => null]
            : ['party' => ['SI' => '120', 'EU' => '121', 'OTHER' => '122'][$market],
                'base' => ['SI' => '760', 'EU' => '761', 'OTHER' => '762'][$market]];
        $vatPrefix = $received ? '160' : '260';

        $lines = [];
        if (!$received) {
            $lines[] = self::line(self::accountId($codes['party']), $total, 'debit');
        }
        foreach ($rates as $rate) {
            $baseAccount = $codes['base'] === null ? null : self::accountId($codes['base']);
            $lines[] = self::line($baseAccount, $rate['base'], $received ? 'debit' : 'credit');
            if ($rate['vat'] !== 0.0) {
                $lines[] = self::line(
                    self::accountId($vatPrefix . self::vatSuffix($rate['percent'])),
                    $rate['vat'],
                    $received ? 'debit' : 'credit',
                );
            }
        }
        if ($received) {
            $lines[] = self::line(self::accountId($codes['party']), $total, 'credit');
            // Self-assessed VAT: output and deductible input VAT of the same amount.
            $reverse = self::reverseCharge($invoice);
            if ($reverse['vat'] !== 0.0) {
                $lines[] = self::line(self::accountId(self::REVERSE_CHARGE_INPUT), $reverse['vat'], 'debit');
                $lines[] = self::line(self::accountId(self::REVERSE_CHARGE_OUTPUT), $reverse['vat'], 'credit');
            }
        }

        return $lines;
    }

    /**
     * Base and VAT per VAT rate.
     *
     * A received invoice carries its VAT in the tax breakdown (invoices_taxes); an issued invoice only on
     * its line items (invoices_items, its invoices_taxes stay empty), summed here by VAT rate.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return array<string, array{percent: float, base: float, vat: float}>
     */
    public static function rates(EntityInterface $invoice): array
    {
        $bases = [];
        if (self::isReceived($invoice)) {
            foreach ((array)$invoice->get('invoices_taxes') as $tax) {
                $bases[] = [(float)$tax->get('vat_percent'), (float)$tax->get('base')];
            }
        } else {
            foreach ((array)$invoice->get('invoices_items') as $item) {
                $bases[] = [(float)$item->get('vat_percent'), (float)$item->get('net_total')];
            }
        }

        // VAT is rounded per line, as InvoicesItem::tax_total does, so the rates add up to the invoice total.
        $rates = [];
        foreach ($bases as [$percent, $base]) {
            $percent = round($percent, 2);
            $key = str_replace('.', '_', rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.'));
            $rates[$key]['percent'] = $percent;
            $rates[$key]['base'] = round(($rates[$key]['base'] ?? 0.0) + $base, 2);
            $rates[$key]['vat'] = round(($rates[$key]['vat'] ?? 0.0) + round($base * $percent / 100, 2), 2);
        }

        return $rates;
    }

    /**
     * Market of the counterparty: SI, EU or OTHER.
     *
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return string
     */
    public static function market(EntityInterface $invoice): string
    {
        $country = strtoupper(trim((string)self::counterparty($invoice)?->get('country_code')));
        if ($country === '' || $country === 'SI') {
            return 'SI';
        }

        return in_array($country, self::EU, true) ? 'EU' : 'OTHER';
    }

    /**
     * Account suffix for a VAT rate: 0 general (22 %, formerly 20 %), 1 reduced 9,5 % (formerly 8,5 %), 2 for 5 %.
     *
     * @param float $percent VAT rate.
     * @return string
     */
    private static function vatSuffix(float $percent): string
    {
        return match (true) {
            $percent >= 15 => '0',
            $percent >= 7 => '1',
            default => '2',
        };
    }

    /**
     * One proposed line; negative amounts (credit notes) go to the opposite side.
     *
     * @param int|null $accountId Account id.
     * @param float $amount Amount.
     * @param string $side "debit" or "credit".
     * @return array{account_id: int|null, debit: float, credit: float}
     */
    private static function line(?int $accountId, float $amount, string $side): array
    {
        if ($amount < 0) {
            $side = $side === 'debit' ? 'credit' : 'debit';
            $amount = -$amount;
        }

        return [
            'account_id' => $accountId,
            'debit' => $side === 'debit' ? round($amount, 2) : 0.0,
            'credit' => $side === 'credit' ? round($amount, 2) : 0.0,
        ];
    }

    /**
     * Account id by code (null when the chart has no such account).
     *
     * @param string $code Account code.
     * @return int|null
     */
    private static function accountId(string $code): ?int
    {
        $account = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
            ->select(['id'])
            ->where(['code' => $code])
            ->disableHydration()
            ->first();

        return $account === null ? null : (int)$account['id'];
    }
}
