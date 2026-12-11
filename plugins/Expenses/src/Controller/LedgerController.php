<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\I18n\Date;
use Expenses\Lib\IncomeStatement;
use Expenses\Lib\Ledger;

/**
 * Ledger reports: journal, account and partner cards, trial balance, partner balances.
 *
 * All reports are read-only and scoped to the current user's company.
 */
class LedgerController extends AppController
{
    /**
     * Journal (dnevnik knjiženja).
     *
     * @return void
     */
    public function journal(): void
    {
        $this->Authorization->skipAuthorization();
        [$from, $to] = $this->period();

        $entries = $this->ledger()->journal($from, $to);

        $this->set(compact('entries', 'from', 'to'));
    }

    /**
     * Account or partner card (kartica konta / partnerja).
     *
     * @return void
     */
    public function card(): void
    {
        $this->Authorization->skipAuthorization();
        [$from, $to] = $this->period();
        $accountId = $this->accountId();
        $partnerId = $this->partnerId();

        $card = null;
        if ($accountId !== null || $partnerId !== null) {
            $card = $this->ledger()->card($accountId, $partnerId, $from, $to);
        }

        $accounts = $this->accountOptions();
        $partner = $partnerId === null ? null : $this->fetchTable('Expenses.Partners')
            ->find()
            ->contain(['Contacts'])
            ->where(['Partners.id' => $partnerId])
            ->first();

        $this->set(compact('card', 'from', 'to', 'accountId', 'partnerId', 'accounts', 'partner'));
    }

    /**
     * Trial balance (bruto bilanca).
     *
     * @return void
     */
    public function trialBalance(): void
    {
        $this->Authorization->skipAuthorization();
        [$from, $to] = $this->period();

        $rows = $this->ledger()->trialBalance($from, $to);

        $this->set(compact('rows', 'from', 'to'));
    }

    /**
     * Open items (odprte postavke) per account, partner and document on a day.
     *
     * @return void
     */
    public function openItems(): void
    {
        $this->Authorization->skipAuthorization();
        $until = $this->dateFromQuery('to') ?? Date::today();
        $accountId = $this->getRequest()->getQuery('account');
        $accountId = is_numeric($accountId) ? (int)$accountId : null;
        $partnerId = $this->getRequest()->getQuery('partner');
        $partnerId = is_string($partnerId) && $partnerId !== '' ? $partnerId : null;

        $companyId = (string)$this->getCurrentUser()->get('company_id');
        $groups = (new Ledger($companyId))->openItems($accountId, $until, $partnerId);
        $company = $this->fetchTable('Crm.Contacts')->find()
            ->contain(['PrimaryAddresses'])
            ->where(['Contacts.id' => $companyId])
            ->first();
        $accounts = $this->accountOptions();

        $this->set(compact('groups', 'until', 'accountId', 'partnerId', 'accounts', 'company'));
    }

    /**
     * Income statement (izkaz poslovnega izida) with AOP items.
     *
     * @return void
     */
    public function incomeStatement(): void
    {
        $this->Authorization->skipAuthorization();
        [$from, $to] = $this->period();

        $companyId = (string)$this->getCurrentUser()->get('company_id');
        $statement = (new IncomeStatement($companyId))->build($from, $to);
        $company = $this->fetchTable('Crm.Contacts')->find()
            ->contain(['PrimaryAddresses'])
            ->where(['Contacts.id' => $companyId])
            ->first();

        $this->set(compact('statement', 'company', 'from', 'to'));
    }

    /**
     * Partner balances (saldakonti).
     *
     * @return void
     */
    public function partners(): void
    {
        $this->Authorization->skipAuthorization();
        [$from, $to] = $this->period();
        $accountId = $this->accountId();
        $openOnly = (bool)$this->getRequest()->getQuery('open', true);

        $rows = $this->ledger()->partnerBalances($accountId, $from, $to, $openOnly);
        $accounts = $this->accountOptions();

        $this->set(compact('rows', 'from', 'to', 'accountId', 'openOnly', 'accounts'));
    }

    /**
     * Ledger for the current company.
     *
     * @return \Expenses\Lib\Ledger
     */
    private function ledger(): Ledger
    {
        return new Ledger((string)$this->getCurrentUser()->get('company_id'));
    }

    /**
     * Reads the period from the query (?from=yyyy-mm-dd&to=yyyy-mm-dd).
     * Defaults to the current year until today.
     *
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date}
     */
    private function period(): array
    {
        $today = Date::today();
        $from = $this->dateFromQuery('from') ?? $today->startOfYear();
        $to = $this->dateFromQuery('to') ?? $today;
        if ($to->lessThan($from)) {
            $to = $from;
        }

        return [$from, $to];
    }

    /**
     * Parses a yyyy-mm-dd date from the query.
     *
     * @param string $name Query parameter.
     * @return \Cake\I18n\Date|null
     */
    private function dateFromQuery(string $name): ?Date
    {
        $value = (string)$this->getRequest()->getQuery($name, '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));
        if (!checkdate($m, $d, $y)) {
            return null;
        }

        return Date::create($y, $m, $d);
    }

    /**
     * Account id from the query.
     *
     * @return int|null
     */
    private function accountId(): ?int
    {
        $value = $this->getRequest()->getQuery('account');

        return is_numeric($value) ? (int)$value : null;
    }

    /**
     * Partner id from the query.
     *
     * @return string|null
     */
    private function partnerId(): ?string
    {
        $value = (string)$this->getRequest()->getQuery('partner', '');

        return preg_match('/^[0-9a-f-]{36}$/i', $value) ? $value : null;
    }

    /**
     * Accounts for a select box: "code name", indented by level.
     *
     * @return array<int, string>
     */
    private function accountOptions(): array
    {
        /** @var array<int, string> $options */
        $options = $this->fetchTable('Expenses.Accounts')->find()
            ->select(['id', 'code', 'name', 'level'])
            ->orderBy(['lft' => 'ASC'])
            ->all()
            ->combine('id', fn($a) => str_repeat("\u{00A0}\u{00A0}", (int)$a->level) . $a->code . ' ' . $a->name)
            ->toArray();

        return $options;
    }
}
