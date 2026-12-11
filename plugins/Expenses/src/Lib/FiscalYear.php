<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use Expenses\Model\Table\BookingLocksTable;
use Expenses\Model\Table\BookingOrdersTable;
use RuntimeException;

/**
 * Fiscal year operations for one company: locking the ledger until a date and
 * creating the opening booking order of a year from the balances of the previous year.
 */
class FiscalYear
{
    /**
     * Booking order kind of an opening order.
     */
    public const KIND_OPENING = 'opening';

    /**
     * Account classes whose balances are not carried over (costs, free class, income and expenses, result).
     *
     * @var array<string>
     */
    private const RESULT_CLASSES = ['4', '5', '7', '8'];

    /**
     * Accounts for the carried-over result: profit (credit) and loss (debit).
     */
    private const PROFIT_ACCOUNT = '930';
    private const LOSS_ACCOUNT = '931';

    /**
     * @var \Expenses\Model\Table\BookingOrdersTable
     */
    private BookingOrdersTable $BookingOrders;

    /**
     * @var \Expenses\Model\Table\BookingLocksTable
     */
    private BookingLocksTable $BookingLocks;

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     * @param string $userId Current user id.
     */
    public function __construct(private string $ownerId, private string $userId)
    {
        $locator = TableRegistry::getTableLocator();
        /** @var \Expenses\Model\Table\BookingOrdersTable $orders */
        $orders = $locator->get('Expenses.BookingOrders');
        $this->BookingOrders = $orders;
        /** @var \Expenses\Model\Table\BookingLocksTable $locks */
        $locks = $locator->get('Expenses.BookingLocks');
        $this->BookingLocks = $locks;
    }

    /**
     * Locks the ledger until the given date (or unlocks it with null).
     *
     * Posted orders in the locked period become locked; when the date moves back,
     * locked orders after it become posted again. Draft orders must not be in the period.
     *
     * @param \Cake\I18n\Date|null $until Last locked day, or null to unlock everything.
     * @return void
     * @throws \RuntimeException When there are draft orders in the period.
     */
    public function lock(?Date $until): void
    {
        if ($until !== null) {
            $drafts = $this->BookingOrders->find()
                ->where([
                    'owner_id' => $this->ownerId,
                    'status' => BookingOrder::STATUS_DRAFT,
                    'date_created <=' => $until,
                ])
                ->count();
            if ($drafts > 0) {
                throw new RuntimeException(__d(
                    'expenses',
                    'There are {0} draft booking orders until {1}. Post or delete them first.',
                    $drafts,
                    $until->format('d.m.Y'),
                ));
            }
        }

        $this->BookingOrders->getConnection()->transactional(function () use ($until): void {
            $lock = $this->BookingLocks->forOwner($this->ownerId);
            $lock->locked_until = $until;
            $lock->user_id = $this->userId;
            $this->BookingLocks->saveOrFail($lock);

            $reopen = [
                'owner_id' => $this->ownerId,
                'status' => BookingOrder::STATUS_LOCKED,
            ];
            if ($until !== null) {
                $reopen['date_created >'] = $until;
                $this->BookingOrders->updateAll(['status' => BookingOrder::STATUS_LOCKED], [
                    'owner_id' => $this->ownerId,
                    'status' => BookingOrder::STATUS_POSTED,
                    'date_created <=' => $until,
                ]);
            }
            $this->BookingOrders->updateAll(['status' => BookingOrder::STATUS_POSTED], $reopen);
        });

        $this->BookingLocks->clearCache();
    }

    /**
     * Creates (or recreates, while still a draft) the opening booking order of the year
     * from the balances of the previous year. Result accounts (classes 4, 5, 7, 8) are not
     * carried over; their total is booked as carried-over profit (930) or loss (931).
     *
     * @param int $year Year to open.
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When the order cannot be created.
     */
    public function createOpening(int $year): BookingOrder
    {
        $opening = $this->findOpening($year);
        if ($opening !== null && $opening->status !== BookingOrder::STATUS_DRAFT) {
            throw new RuntimeException(__d(
                'expenses',
                'The opening booking order for {0} is already posted. Return it to draft first.',
                $year,
            ));
        }

        $lines = $this->openingLines($year);
        if (empty($lines)) {
            throw new RuntimeException(__d('expenses', 'There are no posted entries in {0}.', $year - 1));
        }

        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $this->BookingOrders->getConnection()->transactional(function () use ($opening, $year, $lines) {
            if ($opening === null) {
                $opening = $this->BookingOrders->newEntity([
                    'owner_id' => $this->ownerId,
                    'opener_id' => $this->userId,
                    'title' => __d('expenses', 'Opening balances {0}', $year),
                    'date_created' => Date::create($year, 1, 1),
                    'status' => BookingOrder::STATUS_DRAFT,
                ]);
                $opening->kind = self::KIND_OPENING;
                $this->BookingOrders->saveOrFail($opening);
            } else {
                $this->BookingOrders->BookingOrderEntries->deleteAll(['booking_order_id' => $opening->id]);
            }

            $entries = [];
            foreach ($lines as $i => $line) {
                $entries[] = $this->BookingOrders->BookingOrderEntries->newEntity($line + [
                    'booking_order_id' => $opening->id,
                    'no' => $i + 1,
                    'descript' => __d('expenses', 'Opening balances {0}', $year),
                ]);
            }
            $this->BookingOrders->BookingOrderEntries->saveManyOrFail($entries);

            return $opening;
        });

        return $order;
    }

    /**
     * Returns the opening booking order of the year, if any.
     *
     * @param int $year Year.
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    public function findOpening(int $year): ?BookingOrder
    {
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = $this->BookingOrders->find()
            ->where([
                'owner_id' => $this->ownerId,
                'kind' => self::KIND_OPENING,
                'date_created >=' => Date::create($year, 1, 1),
                'date_created <=' => Date::create($year, 12, 31),
            ])
            ->first();

        return $order;
    }

    /**
     * Opening entries: closing balances of the previous year per account and partner,
     * plus the result of the previous year.
     *
     * @param int $year Year to open.
     * @return array<array{account_id: int, partner_id: string|null, doc_no: string|null, date_due: \Cake\I18n\Date|null, debit: string, credit: string}>
     * @throws \RuntimeException When the result accounts are missing.
     */
    public function openingLines(int $year): array
    {
        $ledger = new Ledger($this->ownerId);
        // Per document, so that open items (invoices) and their due dates carry over to the new year.
        $balances = $ledger->balances(Date::create($year - 1, 1, 1), Date::create($year - 1, 12, 31), null, true);
        if (empty($balances)) {
            return [];
        }

        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $codes = $Accounts->find()
            ->select(['id', 'code'])
            ->all()
            ->combine('id', 'code')
            ->toArray();

        $lines = [];
        $result = 0.0;
        foreach ($balances as $row) {
            $saldo = round($row['debit'] - $row['credit'], 2);
            $class = substr((string)($codes[$row['account_id']] ?? ''), 0, 1);
            if (in_array($class, self::RESULT_CLASSES, true)) {
                $result += $saldo;
                continue;
            }
            if (abs($saldo) < 0.005) {
                continue;
            }
            $lines[] = [
                'account_id' => $row['account_id'],
                'partner_id' => $row['partner_id'],
                'doc_no' => $row['partner_id'] === null ? null : $row['doc_no'] ?? null,
                'date_due' => $row['partner_id'] === null ? null : $row['date_due'] ?? null,
                'debit' => $saldo > 0 ? number_format($saldo, 2, '.', '') : '0.00',
                'credit' => $saldo < 0 ? number_format(-$saldo, 2, '.', '') : '0.00',
            ];
        }

        $sortKey = fn(array $line): array => [
            (string)($codes[$line['account_id']] ?? ''),
            (string)$line['partner_id'],
            (string)$line['doc_no'],
        ];
        usort($lines, fn($a, $b) => $sortKey($a) <=> $sortKey($b));

        $result = round($result, 2);
        if (abs($result) >= 0.005) {
            // Debit saldo of result accounts is a loss, credit saldo a profit.
            $code = $result > 0 ? self::LOSS_ACCOUNT : self::PROFIT_ACCOUNT;
            $accountId = array_search($code, $codes, true);
            if ($accountId === false) {
                throw new RuntimeException(__d('expenses', 'Account {0} is missing in the chart of accounts.', $code));
            }
            $lines[] = [
                'account_id' => (int)$accountId,
                'partner_id' => null,
                'doc_no' => null,
                'date_due' => null,
                'debit' => $result > 0 ? number_format($result, 2, '.', '') : '0.00',
                'credit' => $result < 0 ? number_format(-$result, 2, '.', '') : '0.00',
            ];
        }

        return $lines;
    }
}
