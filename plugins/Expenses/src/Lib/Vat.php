<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use RuntimeException;

/**
 * VAT return support for one company and tax period (month or quarter).
 *
 * - invoiceSummary(): bases and VAT per rate and market from issued invoices (by date of service)
 *   and received invoices (by date of issue), as a basis for filling in the DDV-O form.
 * - ledgerSummary(): VAT booked in the ledger on output (260x) and input (160x) VAT accounts.
 * - createSettlement(): draft booking order that closes 260x and 160x into 261 (VAT payable)
 *   or 161 (VAT refund).
 */
class Vat
{
    /**
     * Booking order kind of a VAT settlement.
     */
    public const KIND_VAT = 'vat';

    private const OUTPUT_PREFIX = '260';
    private const INPUT_PREFIX = '160';
    private const PAYABLE_ACCOUNT = '261';
    private const REFUND_ACCOUNT = '161';

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     * @param string $userId Current user id.
     */
    public function __construct(private string $ownerId, private string $userId = '')
    {
    }

    /**
     * Tax period: "1".."12" for a month, "Q1".."Q4" for a quarter.
     *
     * @param int $year Year.
     * @param string $period Period.
     * @return array{from: \Cake\I18n\Date, to: \Cake\I18n\Date, label: string}
     * @throws \RuntimeException On an invalid period.
     */
    public static function period(int $year, string $period): array
    {
        if (preg_match('/^Q([1-4])$/', $period, $m)) {
            $from = Date::create($year, ((int)$m[1] - 1) * 3 + 1, 1);
            $to = $from->addMonths(2)->endOfMonth();

            $label = sprintf('%s-%s/%d', $from->format('n'), $to->format('n'), $year);

            return ['from' => $from, 'to' => $to, 'label' => $label];
        }
        if (preg_match('/^(1[0-2]|[1-9])$/', $period)) {
            $from = Date::create($year, (int)$period, 1);

            return ['from' => $from, 'to' => $from->endOfMonth(), 'label' => $from->format('n/Y')];
        }

        throw new RuntimeException(__d('expenses', 'Invalid tax period.'));
    }

    /**
     * Period options for a select: quarters ("Q1".."Q4") and months (1..12).
     *
     * @return array<int|string, string>
     */
    public static function periodOptions(): array
    {
        $options = [];
        foreach ([1, 2, 3, 4] as $q) {
            $options['Q' . $q] = __d('expenses', 'Quarter {0}', $q);
        }
        foreach (range(1, 12) as $month) {
            $options[$month] = (string)Date::create(2000, $month, 1)->i18nFormat('LLLL');
        }

        return $options;
    }

    /**
     * Bases and VAT from invoices, grouped by direction (issued/received), market (SI/EU/OTHER) and rate.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * Received invoices from abroad without VAT add a row "rc" with the self-assessed VAT.
     * @return array<string, array<string, array<int|string, array{percent: float, base: float, vat: float, count: int, reverse_charge?: bool}>>>
     */
    public function invoiceSummary(Date $from, Date $to): array
    {
        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        $invoices = $Invoices->find()
            ->contain(['DocumentsCounters', 'InvoicesTaxes', 'InvoicesItems', 'Issuers', 'Receivers'])
            ->where([
                'Invoices.owner_id' => $this->ownerId,
                'DocumentsCounters.direction IN' => ['issued', 'received'],
                'OR' => [
                    [
                        'DocumentsCounters.direction' => 'issued',
                        'Invoices.dat_service >=' => $from,
                        'Invoices.dat_service <=' => $to,
                    ],
                    [
                        'DocumentsCounters.direction' => 'received',
                        'Invoices.dat_issue >=' => $from,
                        'Invoices.dat_issue <=' => $to,
                    ],
                ],
            ])
            ->all();

        $summary = [];
        foreach ($invoices as $invoice) {
            $direction = InvoiceBooking::isReceived($invoice) ? 'received' : 'issued';
            $market = InvoiceBooking::market($invoice);
            $rates = InvoiceBooking::rates($invoice);
            if (empty($rates)) {
                $rates['0'] = ['percent' => 0.0, 'base' => round((float)$invoice->get('net_total'), 2), 'vat' => 0.0];
            }
            foreach ($rates as $key => $rate) {
                $row = $summary[$direction][$market][$key]
                    ?? ['percent' => $rate['percent'], 'base' => 0.0, 'vat' => 0.0, 'count' => 0];
                $row['base'] = round($row['base'] + $rate['base'], 2);
                $row['vat'] = round($row['vat'] + $rate['vat'], 2);
                $row['count']++;
                $summary[$direction][$market][$key] = $row;
            }
            $reverse = InvoiceBooking::reverseCharge($invoice);
            if ($reverse['vat'] !== 0.0) {
                $row = $summary[$direction][$market]['rc'] ?? [
                    'percent' => InvoiceBooking::REVERSE_CHARGE_PERCENT,
                    'base' => 0.0,
                    'vat' => 0.0,
                    'count' => 0,
                    'reverse_charge' => true,
                ];
                $row['base'] = round($row['base'] + $reverse['base'], 2);
                $row['vat'] = round($row['vat'] + $reverse['vat'], 2);
                $row['count']++;
                $summary[$direction][$market]['rc'] = $row;
            }
        }

        foreach ($summary as &$markets) {
            ksort($markets);
            foreach ($markets as &$rows) {
                uasort($rows, fn($a, $b) => $b['percent'] <=> $a['percent']);
            }
        }

        return $summary;
    }

    /**
     * VAT booked in the ledger in the period (without VAT settlements), per account:
     * output VAT as credit saldo of 260x, input VAT as debit saldo of 160x.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array{output: array<string, array{account_id: int, name: string, amount: float}>, input: array<string, array{account_id: int, name: string, amount: float}>, output_total: float, input_total: float, balance: float}
     */
    public function ledgerSummary(Date $from, Date $to): array
    {
        $accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
            ->select(['id', 'code', 'name'])
            ->all()
            ->indexBy('id')
            ->toArray();

        $result = ['output' => [], 'input' => [], 'output_total' => 0.0, 'input_total' => 0.0, 'balance' => 0.0];
        $balances = (new Ledger($this->ownerId))->balances($from, $to, self::KIND_VAT);
        foreach ($balances as $row) {
            $account = $accounts[$row['account_id']] ?? null;
            if ($account === null) {
                continue;
            }
            $code = (string)$account->get('code');
            if (str_starts_with($code, self::OUTPUT_PREFIX) && $code !== self::OUTPUT_PREFIX) {
                $side = 'output';
                $amount = $row['credit'] - $row['debit'];
            } elseif (str_starts_with($code, self::INPUT_PREFIX) && $code !== self::INPUT_PREFIX) {
                $side = 'input';
                $amount = $row['debit'] - $row['credit'];
            } else {
                continue;
            }
            $line = $result[$side][$code]
                ?? ['account_id' => $row['account_id'], 'name' => (string)$account->get('name'), 'amount' => 0.0];
            $line['amount'] = round($line['amount'] + $amount, 2);
            $result[$side][$code] = $line;
        }

        foreach (['output', 'input'] as $side) {
            ksort($result[$side], SORT_STRING);
            $result[$side . '_total'] = round(array_sum(array_column($result[$side], 'amount')), 2);
        }
        $result['balance'] = round($result['output_total'] - $result['input_total'], 2);

        return $result;
    }

    /**
     * Returns the VAT settlement booking order of the period, if any.
     *
     * @param \Cake\I18n\Date $to Last day of the period.
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    public function findSettlement(Date $to): ?BookingOrder
    {
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()
            ->where(['owner_id' => $this->ownerId, 'kind' => self::KIND_VAT, 'date_created' => $to])
            ->first();

        return $order;
    }

    /**
     * Creates (or recreates, while still a draft) the VAT settlement of the period, dated on its last day.
     *
     * @param int $year Year.
     * @param string $period Period ("1".."12" or "Q1".."Q4").
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When the settlement cannot be created.
     */
    public function createSettlement(int $year, string $period): BookingOrder
    {
        $range = self::period($year, $period);
        $existing = $this->findSettlement($range['to']);
        if ($existing !== null && $existing->status !== BookingOrder::STATUS_DRAFT) {
            throw new RuntimeException(__d(
                'expenses',
                'The VAT settlement for {0} is already posted. Return it to draft first.',
                $range['label'],
            ));
        }

        $summary = $this->ledgerSummary($range['from'], $range['to']);
        $lines = [];
        foreach ($summary['output'] as $line) {
            if ($line['amount'] !== 0.0) {
                $lines[] = self::line($line['account_id'], $line['amount'], 'debit');
            }
        }
        foreach ($summary['input'] as $line) {
            if ($line['amount'] !== 0.0) {
                $lines[] = self::line($line['account_id'], $line['amount'], 'credit');
            }
        }
        if (empty($lines)) {
            throw new RuntimeException(__d('expenses', 'No VAT has been booked in {0}.', $range['label']));
        }
        if ($summary['balance'] !== 0.0) {
            $code = $summary['balance'] > 0 ? self::PAYABLE_ACCOUNT : self::REFUND_ACCOUNT;
            $accountId = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
                ->select(['id'])
                ->where(['code' => $code])
                ->all()
                ->extract('id')
                ->first();
            if ($accountId === null) {
                throw new RuntimeException(__d('expenses', 'Account {0} is missing in the chart of accounts.', $code));
            }
            $lines[] = self::line((int)$accountId, $summary['balance'], 'credit');
        }

        $title = __d('expenses', 'VAT settlement {0}', $range['label']);

        /** @var \Expenses\Model\Table\BookingOrdersTable $BookingOrders */
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');

        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $BookingOrders->getConnection()->transactional(
            function () use ($BookingOrders, $existing, $range, $title, $lines) {
                $order = $existing;
                if ($order === null) {
                    $order = $BookingOrders->newEntity([
                        'owner_id' => $this->ownerId,
                        'opener_id' => $this->userId,
                        'title' => $title,
                        'date_created' => $range['to'],
                        'status' => BookingOrder::STATUS_DRAFT,
                    ]);
                    $order->kind = self::KIND_VAT;
                    $BookingOrders->saveOrFail($order);
                } else {
                    $BookingOrders->BookingOrderEntries->deleteAll(['booking_order_id' => $order->id]);
                }

                $entries = [];
                foreach ($lines as $i => $line) {
                    $entries[] = $BookingOrders->BookingOrderEntries->newEntity($line + [
                        'booking_order_id' => $order->id,
                        'no' => $i + 1,
                        'descript' => $title,
                    ]);
                }
                $BookingOrders->BookingOrderEntries->saveManyOrFail($entries);

                return $order;
            },
        );

        return $order;
    }

    /**
     * One booking line; a negative amount goes to the opposite side.
     *
     * @param int $accountId Account id.
     * @param float $amount Amount.
     * @param string $side "debit" or "credit".
     * @return array{account_id: int, debit: string, credit: string}
     */
    private static function line(int $accountId, float $amount, string $side): array
    {
        if ($amount < 0) {
            $amount = -$amount;
            $side = $side === 'debit' ? 'credit' : 'debit';
        }
        $value = number_format($amount, 2, '.', '');

        return [
            'account_id' => $accountId,
            'debit' => $side === 'debit' ? $value : '0.00',
            'credit' => $side === 'credit' ? $value : '0.00',
        ];
    }
}
