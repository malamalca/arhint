<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\Account;
use Expenses\Model\Entity\BookingOrder;
use Expenses\Model\Table\AccountsTable;
use Expenses\Model\Table\BookingOrderEntriesTable;

/**
 * General ledger queries for one company: journal, account/partner cards,
 * trial balance and partner balances.
 *
 * Only posted and locked booking orders are included. The booking date of an
 * entry is the date of its booking order. Opening balances are counted from
 * the start of the year of the "from" date: balances from previous years are
 * expected to be carried over with an opening booking order on 1 January.
 */
class Ledger
{
    /**
     * Statuses of booking orders that count in the ledger.
     *
     * @var array<string>
     */
    public const LEDGER_STATUSES = [BookingOrder::STATUS_POSTED, BookingOrder::STATUS_LOCKED];

    /**
     * @var \Expenses\Model\Table\BookingOrderEntriesTable
     */
    private BookingOrderEntriesTable $Entries;

    /**
     * @var \Expenses\Model\Table\AccountsTable
     */
    private AccountsTable $Accounts;

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     */
    public function __construct(private string $ownerId)
    {
        $locator = TableRegistry::getTableLocator();
        /** @var \Expenses\Model\Table\BookingOrderEntriesTable $entries */
        $entries = $locator->get('Expenses.BookingOrderEntries');
        $this->Entries = $entries;
        /** @var \Expenses\Model\Table\AccountsTable $accounts */
        $accounts = $locator->get('Expenses.Accounts');
        $this->Accounts = $accounts;
    }

    /**
     * Journal: all ledger entries in the period, ordered by date, order number and position.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array<\Expenses\Model\Entity\BookingOrderEntry>
     */
    public function journal(Date $from, Date $to): array
    {
        /** @var array<\Expenses\Model\Entity\BookingOrderEntry> $entries */
        $entries = $this->entriesQuery($from, $to)
            ->orderBy([
                'BookingOrders.date_created' => 'ASC',
                'BookingOrders.no' => 'ASC',
                'BookingOrderEntries.no' => 'ASC',
            ])
            ->all()
            ->toList();

        return $entries;
    }

    /**
     * Card of an account (with its sub-accounts) and/or a partner.
     *
     * @param int|null $accountId Account id (null for all accounts).
     * @param string|null $partnerId Partner id (null for all partners).
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array{opening: array{debit: float, credit: float}, lines: array<\Expenses\Model\Entity\BookingOrderEntry>}
     */
    public function card(?int $accountId, ?string $partnerId, Date $from, Date $to): array
    {
        $conditions = [];
        if ($accountId !== null) {
            $conditions['BookingOrderEntries.account_id IN'] = $this->accountIds($accountId);
        }
        if ($partnerId !== null) {
            $conditions['BookingOrderEntries.partner_id'] = $partnerId;
        }

        $opening = ['debit' => 0.0, 'credit' => 0.0];
        $yearStart = $from->startOfYear();
        if ($from->greaterThan($yearStart)) {
            $opening = $this->sums($yearStart, $from->subDays(1), $conditions);
        }

        /** @var array<\Expenses\Model\Entity\BookingOrderEntry> $lines */
        $lines = $this->continuous($this->entriesQuery($from, $to), $from)
            ->where($conditions)
            ->orderBy([
                'BookingOrders.date_created' => 'ASC',
                'BookingOrders.no' => 'ASC',
                'BookingOrderEntries.no' => 'ASC',
            ])
            ->all()
            ->toList();

        return compact('opening', 'lines');
    }

    /**
     * Trial balance: debit and credit totals per account in the period, summed up the account tree.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array<array{account: \Expenses\Model\Entity\Account, debit: float, credit: float}>
     */
    public function trialBalance(Date $from, Date $to): array
    {
        $query = $this->continuous($this->ledgerQuery($from, $to), $from);
        $sums = $query
            ->select([
                'account_id' => 'BookingOrderEntries.account_id',
                'debit' => $query->func()->sum('BookingOrderEntries.debit'),
                'credit' => $query->func()->sum('BookingOrderEntries.credit'),
            ])
            ->groupBy(['BookingOrderEntries.account_id'])
            ->disableHydration()
            ->all()
            ->combine('account_id', fn($row) => $row)
            ->toArray();

        if (empty($sums)) {
            return [];
        }

        /** @var array<int, \Expenses\Model\Entity\Account> $accounts */
        $accounts = $this->Accounts->find()
            ->orderBy(['lft' => 'ASC'])
            ->all()
            ->indexBy('id')
            ->toArray();

        $totals = [];
        foreach ($sums as $accountId => $row) {
            $id = (int)$accountId;
            while ($id && isset($accounts[$id])) {
                $totals[$id]['debit'] = ($totals[$id]['debit'] ?? 0.0) + (float)$row['debit'];
                $totals[$id]['credit'] = ($totals[$id]['credit'] ?? 0.0) + (float)$row['credit'];
                $id = (int)$accounts[$id]->parent_id;
            }
        }

        $result = [];
        foreach ($accounts as $id => $account) {
            if (isset($totals[$id])) {
                $result[] = [
                    'account' => $account,
                    'debit' => round($totals[$id]['debit'], 2),
                    'credit' => round($totals[$id]['credit'], 2),
                ];
            }
        }

        return $result;
    }

    /**
     * Balances per partner on the given account (with sub-accounts).
     *
     * @param int|null $accountId Account id (null for all accounts).
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @param bool $openOnly Only partners with a non-zero balance.
     * @return array<array{partner: \Expenses\Model\Entity\Partner, debit: float, credit: float}>
     */
    public function partnerBalances(?int $accountId, Date $from, Date $to, bool $openOnly = true): array
    {
        $query = $this->continuous($this->ledgerQuery($from, $to), $from);
        $query
            ->select([
                'partner_id' => 'BookingOrderEntries.partner_id',
                'debit' => $query->func()->sum('BookingOrderEntries.debit'),
                'credit' => $query->func()->sum('BookingOrderEntries.credit'),
            ])
            ->where(['BookingOrderEntries.partner_id IS NOT' => null])
            ->groupBy(['BookingOrderEntries.partner_id'])
            ->disableHydration();
        if ($accountId !== null) {
            $query->where(['BookingOrderEntries.account_id IN' => $this->accountIds($accountId)]);
        }
        $sums = $query->all()->toList();

        if (empty($sums)) {
            return [];
        }

        /** @var array<string, \Expenses\Model\Entity\Partner> $partners */
        $partners = $this->Entries->Partners->find()
            ->contain(['Contacts'])
            ->where(['Partners.id IN' => array_column($sums, 'partner_id')])
            ->all()
            ->indexBy('id')
            ->toArray();

        $result = [];
        foreach ($sums as $row) {
            $debit = round((float)$row['debit'], 2);
            $credit = round((float)$row['credit'], 2);
            if ($openOnly && abs($debit - $credit) < 0.005) {
                continue;
            }
            if (!isset($partners[$row['partner_id']])) {
                continue;
            }
            $result[] = ['partner' => $partners[$row['partner_id']], 'debit' => $debit, 'credit' => $credit];
        }

        usort($result, fn($a, $b) => strcasecmp(
            (string)($a['partner']->contact->title ?? ''),
            (string)($b['partner']->contact->title ?? ''),
        ));

        return $result;
    }

    /**
     * Open items (odprte postavke) on the given day: per account, partner and document
     * (doc_no) of posted entries with a non-zero balance. Entries without a document form
     * one item per account and partner.
     *
     * @param int|null $accountId Account id with its sub-accounts; null for all accounts.
     * @param \Cake\I18n\Date $until Last day.
     * @param string|null $partnerId Only this partner.
     * @return array<array{account: \Expenses\Model\Entity\Account, partner: \Expenses\Model\Entity\Partner, items: array<array{doc_no: string|null, order_no: string|null, date: \Cake\I18n\Date|null, date_due: \Cake\I18n\Date|null, amount: float, open: float}>, open: float}>
     */
    public function openItems(?int $accountId, Date $until, ?string $partnerId = null): array
    {
        // The opening order carries the open items of the previous years; count from it.
        $query = $this->ledgerQuery($this->openingDate($until), $until);
        $query
            ->select([
                'account_id' => 'BookingOrderEntries.account_id',
                'partner_id' => 'BookingOrderEntries.partner_id',
                'doc_no' => 'BookingOrderEntries.doc_no',
                'debit' => $query->func()->sum('BookingOrderEntries.debit'),
                'credit' => $query->func()->sum('BookingOrderEntries.credit'),
                'date' => $query->func()->min('BookingOrders.date_created', ['date']),
                'date_due' => $query->func()->max('BookingOrderEntries.date_due', ['date']),
                'order_no' => $query->func()->min('BookingOrders.no', ['string']),
            ])
            ->where(['BookingOrderEntries.partner_id IS NOT' => null])
            ->groupBy([
                'BookingOrderEntries.account_id',
                'BookingOrderEntries.partner_id',
                'BookingOrderEntries.doc_no',
            ])
            ->disableHydration();
        if ($accountId !== null) {
            $query->where(['BookingOrderEntries.account_id IN' => $this->accountIds($accountId)]);
        }
        if ($partnerId !== null) {
            $query->where(['BookingOrderEntries.partner_id' => $partnerId]);
        }

        $groups = [];
        foreach ($query->all() as $row) {
            $debit = round((float)$row['debit'], 2);
            $credit = round((float)$row['credit'], 2);
            $open = round($debit - $credit, 2);
            if (abs($open) < 0.005) {
                continue;
            }
            $key = $row['account_id'] . '|' . $row['partner_id'];
            $groups[$key]['account_id'] = (int)$row['account_id'];
            $groups[$key]['partner_id'] = (string)$row['partner_id'];
            $groups[$key]['items'][] = [
                'doc_no' => $row['doc_no'] === null || $row['doc_no'] === '' ? null : (string)$row['doc_no'],
                'order_no' => $row['order_no'] === null ? null : (string)$row['order_no'],
                'date' => $row['date'] ? Date::parse($row['date']) : null,
                'date_due' => $row['date_due'] ? Date::parse($row['date_due']) : null,
                'amount' => max($debit, $credit) === $debit ? $debit : -$credit,
                'open' => $open,
            ];
        }
        if (empty($groups)) {
            return [];
        }

        /** @var array<int, \Expenses\Model\Entity\Account> $accounts */
        $accounts = $this->Accounts->find()
            ->where(['id IN' => array_unique(array_column($groups, 'account_id'))])
            ->all()
            ->indexBy('id')
            ->toArray();
        /** @var array<string, \Expenses\Model\Entity\Partner> $partners */
        $partners = $this->Entries->Partners->find()
            ->contain(['Contacts' => ['PrimaryAddresses']])
            ->where(['Partners.id IN' => array_unique(array_column($groups, 'partner_id'))])
            ->all()
            ->indexBy('id')
            ->toArray();

        $result = [];
        foreach ($groups as $group) {
            if (!isset($accounts[$group['account_id']], $partners[$group['partner_id']])) {
                continue;
            }
            usort($group['items'], fn($a, $b) => [$a['date'], $a['doc_no']] <=> [$b['date'], $b['doc_no']]);
            $result[] = [
                'account' => $accounts[$group['account_id']],
                'partner' => $partners[$group['partner_id']],
                'items' => $group['items'],
                'open' => round(array_sum(array_column($group['items'], 'open')), 2),
            ];
        }
        usort($result, fn($a, $b) => [(string)$a['account']->code, strtolower((string)$a['partner']->contact?->title)]
            <=> [(string)$b['account']->code, strtolower((string)$b['partner']->contact?->title)]);

        return $result;
    }

    /**
     * Date of the last posted opening order on or before the day, or 1 January 1900 without one.
     *
     * @param \Cake\I18n\Date $until Day.
     * @return \Cake\I18n\Date
     */
    public function openingDate(Date $until): Date
    {
        $opening = $this->Entries->BookingOrders->find()
            ->select(['date_created'])
            ->where([
                'BookingOrders.owner_id' => $this->ownerId,
                'BookingOrders.status IN' => self::LEDGER_STATUSES,
                'BookingOrders.kind' => FiscalYear::KIND_OPENING,
                'BookingOrders.date_created <=' => $until,
            ])
            ->orderBy(['BookingOrders.date_created' => 'DESC'])
            ->first();
        $date = $opening?->get('date_created');

        return $date instanceof Date ? $date : Date::create(1900, 1, 1);
    }

    /**
     * Debit and credit totals per account and partner in the period; with $byDocument also per
     * document (doc_no) with its latest due date.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @param string|null $excludeKind Leave out booking orders of this kind.
     * @param bool $byDocument Group also by document.
     * @return array<array{account_id: int, partner_id: string|null, debit: float, credit: float, doc_no?: string|null, date_due?: \Cake\I18n\Date|null}>
     */
    public function balances(Date $from, Date $to, ?string $excludeKind = null, bool $byDocument = false): array
    {
        $query = $this->ledgerQuery($from, $to);
        if ($excludeKind !== null) {
            $query->where(['OR' => [
                'BookingOrders.kind IS' => null,
                'BookingOrders.kind !=' => $excludeKind,
            ]]);
        }
        $query
            ->select([
                'account_id' => 'BookingOrderEntries.account_id',
                'partner_id' => 'BookingOrderEntries.partner_id',
                'debit' => $query->func()->sum('BookingOrderEntries.debit'),
                'credit' => $query->func()->sum('BookingOrderEntries.credit'),
            ])
            ->groupBy(['BookingOrderEntries.account_id', 'BookingOrderEntries.partner_id']);
        if ($byDocument) {
            $query
                ->select([
                    'doc_no' => 'BookingOrderEntries.doc_no',
                    'date_due' => $query->func()->max('BookingOrderEntries.date_due', ['date']),
                ])
                ->groupBy(['BookingOrderEntries.doc_no']);
        }
        $rows = $query->disableHydration()->all()->toList();

        return array_map(function ($row) use ($byDocument) {
            $result = [
                'account_id' => (int)$row['account_id'],
                'partner_id' => $row['partner_id'] === null ? null : (string)$row['partner_id'],
                'debit' => round((float)$row['debit'], 2),
                'credit' => round((float)$row['credit'], 2),
            ];
            if ($byDocument) {
                $result['doc_no'] = $row['doc_no'] === null || $row['doc_no'] === '' ? null : (string)$row['doc_no'];
                $result['date_due'] = $row['date_due'] ? Date::parse($row['date_due']) : null;
            }

            return $result;
        }, $rows);
    }

    /**
     * Returns the id of the account and of all its sub-accounts.
     *
     * @param int $accountId Account id.
     * @return array<int>
     */
    public function accountIds(int $accountId): array
    {
        /** @var \Expenses\Model\Entity\Account|null $account */
        $account = $this->Accounts->find()->where(['id' => $accountId])->first();
        if (!$account instanceof Account) {
            return [0];
        }

        return array_map('intval', $this->Accounts->find()
            ->select(['id'])
            ->where(['lft >=' => $account->lft, 'rght <=' => $account->rght])
            ->all()
            ->extract('id')
            ->toList());
    }

    /**
     * Debit and credit sums of ledger entries in the period.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @param array<string, mixed> $conditions Extra conditions.
     * @return array{debit: float, credit: float}
     */
    private function sums(Date $from, Date $to, array $conditions): array
    {
        $query = $this->ledgerQuery($from, $to);
        $row = $query
            ->select([
                'debit' => $query->func()->sum('BookingOrderEntries.debit'),
                'credit' => $query->func()->sum('BookingOrderEntries.credit'),
            ])
            ->where($conditions)
            ->disableHydration()
            ->first();

        return [
            'debit' => round((float)($row['debit'] ?? 0), 2),
            'credit' => round((float)($row['credit'] ?? 0), 2),
        ];
    }

    /**
     * Leaves out opening orders after the first day: over a period that spans years they would
     * restate balances already summed from the previous year's entries.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query joined with BookingOrders.
     * @param \Cake\I18n\Date $from First day.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function continuous(SelectQuery $query, Date $from): SelectQuery
    {
        return $query->where(['OR' => [
            'BookingOrders.kind IS' => null,
            'BookingOrders.kind !=' => FiscalYear::KIND_OPENING,
            'BookingOrders.date_created <=' => $from,
        ]]);
    }

    /**
     * Base query for aggregates: ledger entries of the company in the period.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function ledgerQuery(Date $from, Date $to): SelectQuery
    {
        return $this->Entries->find()
            ->innerJoinWith('BookingOrders')
            ->where($this->orderConditions($from, $to));
    }

    /**
     * Query for listing entries with their order, account and partner.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function entriesQuery(Date $from, Date $to): SelectQuery
    {
        return $this->Entries->find()
            ->contain(['BookingOrders', 'Accounts', 'Partners' => ['Contacts']])
            ->where($this->orderConditions($from, $to));
    }

    /**
     * Conditions on the booking order: company, ledger status and date range.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array<string, mixed>
     */
    private function orderConditions(Date $from, Date $to): array
    {
        return [
            'BookingOrders.owner_id' => $this->ownerId,
            'BookingOrders.status IN' => self::LEDGER_STATUSES,
            'BookingOrders.date_created >=' => $from,
            'BookingOrders.date_created <=' => $to,
        ];
    }
}
