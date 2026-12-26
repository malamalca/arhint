<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use RuntimeException;

/**
 * Year-end closing booking order (zaključna temeljnica), dated 31 December:
 *
 * 1. costs (class 4) and expenses and revenues (class 7) are closed into 800 (result before tax),
 * 2. corporate income tax: debit 810, credit 263 (amount from the tax return),
 * 3. 800 and 810 are closed into 890 (net result),
 * 4. 890 is closed into 935 (net profit of the year) or 936 (net loss of the year).
 *
 * Afterwards classes 4, 7 and 8 have no balance and the result is in class 9,
 * so the opening order of the next year carries it over as a balance sheet item.
 */
class YearEndClosing
{
    /**
     * Booking order kind of a closing order.
     */
    public const KIND_CLOSING = 'closing';

    /**
     * Classes closed into the result.
     *
     * @var array<string>
     */
    private const CLOSED_CLASSES = ['4', '7'];

    private const RESULT_BEFORE_TAX = '800';
    private const TAX_EXPENSE = '810';
    private const TAX_PAYABLE = '263';
    private const NET_RESULT = '890';
    private const NET_PROFIT = '935';
    private const NET_LOSS = '936';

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
     * Totals of the year from posted booking orders (without the closing order):
     * costs and expenses (debit saldo), revenues (credit saldo) and the result before tax.
     *
     * @param int $year Year.
     * @return array{expenses: float, revenues: float, result: float}
     */
    public function preview(int $year): array
    {
        $expenses = 0.0;
        $revenues = 0.0;
        foreach ($this->closedBalances($year) as $row) {
            $saldo = $row['debit'] - $row['credit'];
            if ($row['class'] === '4' || $saldo > 0) {
                $expenses += $saldo;
            } else {
                $revenues -= $saldo;
            }
        }

        return [
            'expenses' => round($expenses, 2),
            'revenues' => round($revenues, 2),
            'result' => round($revenues - $expenses, 2),
        ];
    }

    /**
     * Returns the closing booking order of the year, if any.
     *
     * @param int $year Year.
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    public function findClosing(int $year): ?BookingOrder
    {
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()
            ->where([
                'owner_id' => $this->ownerId,
                'kind' => self::KIND_CLOSING,
                'date_created' => Date::create($year, 12, 31),
            ])
            ->first();

        return $order;
    }

    /**
     * Creates (or recreates, while still a draft) the closing booking order of the year.
     *
     * @param int $year Year.
     * @param float $tax Corporate income tax of the year (from the tax return), 0 when none.
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When the closing cannot be created.
     */
    public function create(int $year, float $tax): BookingOrder
    {
        $tax = round($tax, 2);
        if ($tax < 0) {
            throw new RuntimeException(__d('expenses', 'Amounts must not be negative.'));
        }

        $existing = $this->findClosing($year);
        if ($existing !== null && $existing->status !== BookingOrder::STATUS_DRAFT) {
            throw new RuntimeException(__d(
                'expenses',
                'The closing booking order for {0} is already posted. Return it to draft first.',
                $year,
            ));
        }

        /** @var \Expenses\Model\Table\BookingOrdersTable $BookingOrders */
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $drafts = $BookingOrders->find()
            ->where([
                'owner_id' => $this->ownerId,
                'status' => BookingOrder::STATUS_DRAFT,
                'date_created >=' => Date::create($year, 1, 1),
                'date_created <=' => Date::create($year, 12, 31),
            ]);
        if ($existing !== null) {
            $drafts->where(['id !=' => $existing->id]);
        }
        $draftCount = $drafts->count();
        if ($draftCount > 0) {
            throw new RuntimeException(__d(
                'expenses',
                'There are {0} draft booking orders until {1}. Post or delete them first.',
                $draftCount,
                Date::create($year, 12, 31)->format('d.m.Y'),
            ));
        }

        $balances = $this->closedBalances($year);
        if (empty($balances) && $tax === 0.0) {
            throw new RuntimeException(__d('expenses', 'There are no posted entries in {0}.', $year));
        }

        [$id800, $id810, $id263, $id890, $id935, $id936] = $this->accountIds([
            self::RESULT_BEFORE_TAX, self::TAX_EXPENSE, self::TAX_PAYABLE,
            self::NET_RESULT, self::NET_PROFIT, self::NET_LOSS,
        ]);

        $lines = [];
        $result = 0.0;
        foreach ($balances as $row) {
            $saldo = round($row['debit'] - $row['credit'], 2);
            $result -= $saldo;
            $lines[] = self::line($row['account_id'], -$saldo, $row['partner_id']);
        }
        // Result before tax: profit is a credit, loss a debit on 800.
        $result = round($result, 2);
        $lines[] = self::line($id800, -$result);

        if ($tax > 0) {
            $lines[] = self::line($id810, $tax);
            $lines[] = self::line($id263, -$tax);
        }

        // Close 800 and 810 into 890.
        $lines[] = self::line($id800, $result);
        $lines[] = self::line($id890, -$result);
        if ($tax > 0) {
            $lines[] = self::line($id810, -$tax);
            $lines[] = self::line($id890, $tax);
        }

        // Close 890 into 935 or 936.
        $net = round($result - $tax, 2);
        if ($net !== 0.0) {
            $lines[] = self::line($id890, $net);
            $lines[] = self::line($net > 0 ? $id935 : $id936, -$net);
        }

        $lines = array_values(array_filter(
            $lines,
            fn($line) => $line['debit'] !== '0.00' || $line['credit'] !== '0.00',
        ));
        $title = __d('expenses', 'Year-end closing {0}', $year);

        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $BookingOrders->getConnection()->transactional(
            function () use ($BookingOrders, $existing, $year, $title, $lines) {
                $order = $existing;
                if ($order === null) {
                    $order = $BookingOrders->newEntity([
                        'owner_id' => $this->ownerId,
                        'opener_id' => $this->userId,
                        'title' => $title,
                        'date_created' => Date::create($year, 12, 31),
                        'status' => BookingOrder::STATUS_DRAFT,
                    ]);
                    $order->kind = self::KIND_CLOSING;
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
     * Balances of class 4 and 7 accounts in the year, per account and partner, without the closing order.
     *
     * @param int $year Year.
     * @return array<array{account_id: int, partner_id: string|null, debit: float, credit: float, class: string, doc_no?: string|null, date_due?: \Cake\I18n\Date|null}>
     */
    private function closedBalances(int $year): array
    {
        $codes = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
            ->select(['id', 'code'])
            ->all()
            ->combine('id', 'code')
            ->toArray();

        $rows = [];
        $balances = (new Ledger($this->ownerId))
            ->balances(Date::create($year, 1, 1), Date::create($year, 12, 31), self::KIND_CLOSING);
        foreach ($balances as $row) {
            $class = substr((string)($codes[$row['account_id']] ?? ''), 0, 1);
            if (!in_array($class, self::CLOSED_CLASSES, true) || abs($row['debit'] - $row['credit']) < 0.005) {
                continue;
            }
            $rows[] = $row + ['class' => $class];
        }
        usort($rows, fn($a, $b) => strcmp((string)$codes[$a['account_id']], (string)$codes[$b['account_id']]));

        return $rows;
    }

    /**
     * Account ids in the order of the codes.
     *
     * @param array<string> $codes Codes.
     * @return list<int>
     * @throws \RuntimeException When an account is missing.
     */
    private function accountIds(array $codes): array
    {
        $ids = TableRegistry::getTableLocator()->get('Expenses.Accounts')->find()
            ->select(['id', 'code'])
            ->where(['code IN' => $codes])
            ->all()
            ->combine('code', 'id')
            ->toArray();
        foreach ($codes as $code) {
            if (!isset($ids[$code])) {
                throw new RuntimeException(__d('expenses', 'Account {0} is missing in the chart of accounts.', $code));
            }
        }

        return array_map(fn($code) => (int)$ids[$code], array_values($codes));
    }

    /**
     * One booking line: a positive amount is debit, a negative one credit.
     *
     * @param int $accountId Account id.
     * @param float $amount Amount.
     * @param string|null $partnerId Partner id.
     * @return array{account_id: int, partner_id: string|null, debit: string, credit: string}
     */
    private static function line(int $accountId, float $amount, ?string $partnerId = null): array
    {
        $amount = round($amount, 2);

        return [
            'account_id' => $accountId,
            'partner_id' => $partnerId,
            'debit' => $amount > 0 ? number_format($amount, 2, '.', '') : '0.00',
            'credit' => $amount < 0 ? number_format(-$amount, 2, '.', '') : '0.00',
        ];
    }
}
