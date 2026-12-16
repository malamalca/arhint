<?php
declare(strict_types=1);

namespace Expenses\Event;

use App\Model\Entity\User;
use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\Event;
use Cake\I18n\Date;
use Expenses\Lib\BookingLinker;
use Expenses\Lib\Depreciation;
use Expenses\Lib\FiscalYear;
use Expenses\Lib\IncomeStatement;
use Expenses\Lib\InvoiceBooking;
use Expenses\Lib\Ledger;
use Expenses\Lib\Payroll;
use Expenses\Lib\Vat;
use Expenses\Lib\YearEndClosing;
use Expenses\Model\Entity\BookingOrder;
use RuntimeException;

/**
 * Tools of the MCP server for double-entry bookkeeping: chart of accounts, booking orders (temeljnice),
 * ledger reports, income statement, VAT, payroll, fixed assets and the fiscal year. The logic is that of
 * the web pages (Ledger, Vat, Payroll, Depreciation, FiscalYear, YearEndClosing) with the same rules:
 * only draft orders change, posted orders are immutable, locked periods are refused.
 */
class AccountingMcpEvents extends ExpensesMcpEvents
{
    /**
     * Guidance for the model about bookkeeping.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $instructions Lines of the instructions.
     * @return void
     */
    public function mcpInstructions(Event $event, ArrayObject $instructions): void
    {
        $instructions->append(
            '- Bookkeeping (Slovenian double entry, SRS): accounts are given by code (list_accounts). A booking '
            . 'order (temeljnica) is created as a draft, must balance (debit = credit) and becomes part of the '
            . 'ledger only when posted (post_booking_order). Posted orders cannot change; return one to draft '
            . '(unpost_booking_order, admin) to correct it. Reports use posted orders only. Generated orders '
            . '(payroll, VAT settlement, depreciation, opening, year-end closing) are drafts for the user to check.',
        );
    }

    /**
     * @return array<int, \App\Mcp\Tool\ToolInterface>
     */
    public function definitions(): array
    {
        $date = fn(string $what): array => ['type' => 'string', 'description' => $what . ' (YYYY-MM-DD).'];
        $from = $date('First day; default 1 January of the current year');
        $to = $date('Last day; default today');
        $limit = ['type' => 'integer', 'default' => 50, 'description' => 'Most rows, at most 200.'];
        $id = ['type' => 'string', 'description' => 'Booking order id.'];
        $year = ['type' => 'integer', 'description' => 'Year.'];
        $period = [
            'type' => 'string',
            'description' => '"Q1".."Q4" for a quarter or "1".."12" for a month.',
        ];
        $money = fn(string $what): array => ['type' => 'number', 'description' => $what];

        return [
            $this->tool(
                'list_accounts',
                'List accounts',
                'The chart of accounts (kontni načrt): code, name and level. Filter by part of the code or name.',
                fn(array $args, User $user): array => $this->listChart($args),
                ['search' => ['type' => 'string', 'description' => 'Start of the code or part of the name.']],
            ),
            $this->tool(
                'search_partners',
                'Search partners',
                'Business partners (customers, suppliers) used on booking entries: id, name, tax number, role.',
                fn(array $args, User $user): array => $this->searchPartners($args),
                ['search' => ['type' => 'string', 'description' => 'Part of the name.'], 'limit' => $limit],
            ),
            $this->tool(
                'search_booking_orders',
                'Search booking orders',
                'Booking orders (temeljnice), newest first: id, number, date, title, status (draft, posted, '
                . 'locked), kind (opening, payroll, vat, depreciation, closing or empty) and totals.',
                fn(array $args, User $user): array => $this->searchOrders($args, $user),
                [
                    'start' => $date('On or after'),
                    'end' => $date('On or before'),
                    'status' => ['type' => 'string', 'enum' => ['draft', 'posted', 'locked']],
                    'kind' => ['type' => 'string', 'enum' => ['opening', 'payroll', 'vat', 'depreciation', 'closing']],
                    'search' => ['type' => 'string', 'description' => 'Part of the number or title.'],
                    'limit' => $limit,
                ],
            ),
            $this->tool(
                'get_booking_order',
                'Get a booking order',
                'A booking order with its entries: account code and name, partner, description, debit, credit.',
                fn(array $args, User $user): array => $this->getOrder((string)$args['id'], $user),
                ['id' => $id],
                ['id'],
            ),
            $this->tool(
                'get_journal',
                'Journal',
                'Journal (dnevnik): all entries of posted booking orders in the period, in date order.',
                fn(array $args, User $user): array => $this->journal($args, $user),
                ['from' => $from, 'to' => $to, 'limit' => [
                    'type' => 'integer',
                    'default' => 200,
                    'description' => 'Most entries, at most 1000.',
                ]],
            ),
            $this->tool(
                'get_account_card',
                'Account card',
                'Ledger card (kartica) of an account with its sub-accounts and/or a partner: opening balance at '
                . 'the start of the period, entries with running balance, closing balance.',
                fn(array $args, User $user): array => $this->card($args, $user),
                [
                    'account' => ['type' => 'string', 'description' => 'Account code.'],
                    'partner_id' => ['type' => 'string', 'description' => 'Partner id (search_partners).'],
                    'from' => $from,
                    'to' => $to,
                ],
            ),
            $this->tool(
                'get_trial_balance',
                'Trial balance',
                'Trial balance (bruto bilanca): debit, credit and balance per account in the period, '
                . 'with totals of classes and groups.',
                fn(array $args, User $user): array => $this->trialBalance($args, $user),
                [
                    'from' => $from,
                    'to' => $to,
                    'max_level' => ['type' => 'integer', 'description' => 'Deepest account level, 0 = classes.'],
                ],
            ),
            $this->tool(
                'get_partner_balances',
                'Partner balances',
                'Balances per partner (saldakonti), e.g. open receivables (account 120) or payables (220).',
                fn(array $args, User $user): array => $this->partnerBalances($args, $user),
                [
                    'account' => ['type' => 'string', 'description' => 'Account code; omit for all.'],
                    'from' => $from,
                    'to' => $to,
                    'open_only' => ['type' => 'boolean', 'default' => true, 'description' => 'Only non-zero.'],
                ],
            ),
            $this->tool(
                'get_income_statement',
                'Income statement',
                'Income statement (izkaz poslovnega izida) with AOP items 110-187 as in the AJPES form, and '
                . 'accounts with balances that have no AOP item.',
                fn(array $args, User $user): array => $this->incomeStatement($args, $user),
                ['from' => $from, 'to' => $to],
            ),
            $this->tool(
                'get_vat_summary',
                'VAT summary',
                'VAT of a tax period: bases and VAT from issued and received invoices per market and rate, VAT '
                . 'booked on accounts 260x and 160x, the balance (payable or refund) and the settlement order.',
                fn(array $args, User $user): array => $this->vatSummary($args, $user),
                ['year' => $year, 'period' => $period],
                ['year', 'period'],
            ),
            $this->tool(
                'get_fixed_assets',
                'Fixed assets',
                'Fixed assets register with cost, rate, posted depreciation and net value, and the depreciation '
                . 'due until the end of the period that is not booked yet.',
                fn(array $args, User $user): array => $this->fixedAssets($args, $user),
                ['year' => $year, 'period' => [
                    'type' => 'string',
                    'description' => '"Y" for the year (default), "Q1".."Q4" or "1".."12".',
                ]],
            ),
            $this->tool(
                'propose_invoice_booking',
                'Propose an invoice booking',
                'Proposed booking lines for an issued or received invoice (Documents): account codes, debit, '
                . 'credit and partner. The cost account of a received invoice is left empty for you to choose. '
                . 'Pass the lines to create_booking_order. Also says whether the invoice is already booked.',
                fn(array $args, User $user): array => $this->proposeInvoice((string)$args['invoice_id'], $user),
                ['invoice_id' => ['type' => 'string', 'description' => 'Invoice id.']],
                ['invoice_id'],
            ),

            $this->tool(
                'create_booking_order',
                'Create a booking order',
                'Creates a draft booking order (temeljnica) with entries. Each entry has an account code, '
                . 'debit or credit, and optionally partner_id, description, invoice_id (links the entry to '
                . 'an invoice) or transaction_id (links it to a bank transaction from search_bank_transactions, '
                . 'which then counts as booked). bank_statement_id links the whole order to a bank statement. '
                . 'Debit and credit must balance before posting. The number is assigned automatically. Needs a '
                . 'period that is not locked.',
                fn(array $args, User $user): array => $this->createOrder($args, $user),
                [
                    'title' => ['type' => 'string', 'description' => 'Title.'],
                    'date' => $date('Booking date'),
                    'bank_statement_id' => [
                        'type' => 'string',
                        'description' => 'Bank statement the order books (search_bank_statements).',
                    ],
                    'entries' => [
                        'type' => 'array',
                        'description' => 'Entries.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'account' => ['type' => 'string', 'description' => 'Account code.'],
                                'debit' => ['type' => 'number'],
                                'credit' => ['type' => 'number'],
                                'partner_id' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'invoice_id' => ['type' => 'string'],
                                'transaction_id' => [
                                    'type' => 'string',
                                    'description' => 'Bank transaction the entry books.',
                                ],
                                'doc_no' => ['type' => 'string', 'description' => 'Document no. for open items.'],
                                'date_due' => ['type' => 'string', 'description' => 'Due date (YYYY-MM-DD).'],
                            ],
                            'required' => ['account'],
                        ],
                    ],
                ],
                ['title', 'date', 'entries'],
                false,
            ),
            $this->tool(
                'post_booking_order',
                'Post a booking order',
                'Posts (zaključi) a draft booking order: it must balance and is then part of the ledger and '
                . 'can no longer change.',
                fn(array $args, User $user): array => $this->setStatus((string)$args['id'], 'post', $user),
                ['id' => $id],
                ['id'],
                false,
            ),
            $this->tool(
                'unpost_booking_order',
                'Return a booking order to draft',
                'Returns a posted booking order to draft so it can be corrected. Admins only; not for locked '
                . 'orders.',
                fn(array $args, User $user): array => $this->setStatus((string)$args['id'], 'unpost', $user),
                ['id' => $id],
                ['id'],
                false,
            ),
            $this->tool(
                'delete_booking_order',
                'Delete a booking order',
                'Deletes a draft booking order with its entries. Admins only.',
                fn(array $args, User $user): array => $this->deleteOrder((string)$args['id'], $user),
                ['id' => $id],
                ['id'],
                false,
            ),
            $this->tool(
                'book_payroll',
                'Book payroll',
                'Creates a draft payroll booking order from the totals of the REK-1 form. Net pay (250) is the '
                . 'difference. Employee contributions include the compulsory health contribution unless given '
                . 'separately in other_deductions. Admins only.',
                fn(array $args, User $user): array => $this->bookPayroll($args, $user),
                [
                    'title' => ['type' => 'string', 'description' => 'Title, e.g. "Plača 11/2026".'],
                    'date' => $date('Booking date, usually the last day of the month'),
                    'gross' => $money('Gross pay (470).'),
                    'compensations' => $money('Wage compensations (471).'),
                    'benefits' => $money('Holiday allowance and other benefits (472).'),
                    'reimbursements' => $money('Meals and commuting (473 / 253).'),
                    'employee_contributions' => $money('Employee contributions (251).'),
                    'income_tax' => $money('Income tax withheld (252).'),
                    'other_deductions' => $money('Other deductions (269).'),
                    'employer_pension' => $money('Employer pension and disability contribution (4740 / 262).'),
                    'employer_contributions' => $money('Other employer contributions (4741 / 262).'),
                ],
                ['title', 'date', 'gross'],
                false,
            ),
            $this->tool(
                'create_vat_settlement',
                'Create a VAT settlement',
                'Creates (or recreates while a draft) the VAT settlement order of a period on its last day: '
                . 'closes 260x and 160x into 261 (payable) or 161 (refund). Admins only.',
                fn(array $args, User $user): array => $this->generated(
                    $user,
                    fn() => (new Vat((string)$user->company_id, (string)$user->id))
                        ->createSettlement((int)$args['year'], (string)$args['period']),
                ),
                ['year' => $year, 'period' => $period],
                ['year', 'period'],
                false,
            ),
            $this->tool(
                'create_depreciation',
                'Create a depreciation booking',
                'Creates (or recreates while a draft) the depreciation order until the end of the period: '
                . 'debit 43x, credit accumulated depreciation; already booked depreciation is deducted. '
                . 'Admins only.',
                fn(array $args, User $user): array => $this->generated(
                    $user,
                    fn() => (new Depreciation((string)$user->company_id, (string)$user->id))
                        ->createBooking((int)$args['year'], (string)($args['period'] ?? 'Y')),
                ),
                ['year' => $year, 'period' => ['type' => 'string', 'description' => '"Y", "Q1".."Q4" or "1".."12".']],
                ['year'],
                false,
            ),
            $this->tool(
                'save_fixed_asset',
                'Save a fixed asset',
                'Adds a fixed asset to the register, or changes one (give id). The accumulated depreciation '
                . 'and expense accounts default from the asset account. Admins only.',
                fn(array $args, User $user): array => $this->saveAsset($args, $user),
                [
                    'id' => ['type' => 'string', 'description' => 'Asset id, to change an asset.'],
                    'no' => ['type' => 'string', 'description' => 'Inventory number.'],
                    'title' => ['type' => 'string'],
                    'account' => ['type' => 'string', 'description' => 'Asset account code (e.g. 040).'],
                    'correction_account' => ['type' => 'string', 'description' => 'Optional, e.g. 050.'],
                    'expense_account' => ['type' => 'string', 'description' => 'Optional, e.g. 432.'],
                    'date_acquired' => $date('Acquired'),
                    'date_in_use' => $date('In use since; depreciation starts next month'),
                    'date_disposed' => $date('Disposed'),
                    'cost' => $money('Cost.'),
                    'rate' => $money('Annual depreciation rate in %.'),
                    'opening_depreciation' => $money('Depreciation booked before the register.'),
                    'descript' => ['type' => 'string'],
                ],
                [],
                false,
            ),
            $this->tool(
                'create_opening_balances',
                'Create the opening balances',
                'Creates (or recreates while a draft) the opening order of a year on 1 January from the closing '
                . 'balances of the previous year. Admins only.',
                fn(array $args, User $user): array => $this->generated(
                    $user,
                    fn() => (new FiscalYear((string)$user->company_id, (string)$user->id))
                        ->createOpening((int)$args['year']),
                ),
                ['year' => $year],
                ['year'],
                false,
            ),
            $this->tool(
                'create_year_end_closing',
                'Create the year-end closing',
                'Creates (or recreates while a draft) the closing order on 31 December: classes 4 and 7 into '
                . '800, corporate income tax 810 / 263, result through 890 to 935 or 936. All orders of the year '
                . 'must be posted. Admins only.',
                fn(array $args, User $user): array => $this->generated(
                    $user,
                    fn() => (new YearEndClosing((string)$user->company_id, (string)$user->id))
                        ->create((int)$args['year'], (float)($args['tax'] ?? 0)),
                ),
                ['year' => $year, 'tax' => $money('Corporate income tax from the DDPO return; 0 when none.')],
                ['year'],
                false,
            ),
            $this->tool(
                'set_ledger_lock',
                'Lock the ledger',
                'Locks the ledger until a date (orders on or before it cannot change; posted ones become '
                . 'locked), or unlocks it with an empty date. Refused while drafts exist in the period. '
                . 'Admins only.',
                fn(array $args, User $user): array => $this->lock($args, $user),
                ['until' => $date('Last locked day; empty to unlock')],
                [],
                false,
            ),
            $this->tool(
                'get_open_items',
                'Open items',
                'Open items (odprte postavke, IOP) on a day: per account, partner and document (doc_no) the '
                . 'entries of posted orders that are not settled, with date, due date and open amount (debit '
                . 'minus credit: positive is a receivable, negative a payable). Entries without a document form '
                . 'one item per partner.',
                fn(array $args, User $user): array => $this->openItems($args, $user),
                [
                    'account' => ['type' => 'string', 'description' => 'Account code, e.g. 120 or 220; all if empty.'],
                    'partner_id' => ['type' => 'string', 'description' => 'Only this partner.'],
                    'until' => $date('Day; default today'),
                ],
            ),
            $this->tool(
                'add_partner',
                'Add a partner',
                'Makes a contact (search_contacts, or create_contact for a new company) a business partner '
                . 'for booking entries; returns the existing partner when the contact already is one.',
                fn(array $args, User $user): array => $this->addPartner($args, $user),
                [
                    'contact_id' => ['type' => 'string', 'description' => 'Contact id.'],
                    'role' => [
                        'type' => 'string',
                        'enum' => ['buyer', 'seller'],
                        'default' => 'buyer',
                        'description' => 'buyer (customer) or seller (supplier).',
                    ],
                ],
                ['contact_id'],
                false,
            ),
            $this->tool(
                'update_booking_order',
                'Update a booking order',
                'Changes a draft booking order: title, date, bank_statement_id and, when entries are given, '
                . 'replaces all its entries (same form as in create_booking_order).',
                fn(array $args, User $user): array => $this->updateOrder($args, $user),
                [
                    'id' => $id,
                    'title' => ['type' => 'string'],
                    'date' => $date('Booking date'),
                    'bank_statement_id' => [
                        'type' => 'string',
                        'description' => 'Bank statement the order books.',
                    ],
                    'entries' => [
                        'type' => 'array',
                        'description' => 'All entries, as in create_booking_order.',
                        'items' => ['type' => 'object'],
                    ],
                ],
                ['id'],
                false,
            ),
            $this->tool(
                'update_booking_entry',
                'Update a booking entry',
                'Changes one entry of a draft booking order (entry id from get_booking_order). Only the given '
                . 'fields change; an empty partner_id, doc_no or date_due clears it.',
                fn(array $args, User $user): array => $this->updateEntry($args, $user),
                [
                    'entry_id' => ['type' => 'string', 'description' => 'Entry id.'],
                    'account' => ['type' => 'string', 'description' => 'Account code.'],
                    'debit' => ['type' => 'number'],
                    'credit' => ['type' => 'number'],
                    'partner_id' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'doc_no' => ['type' => 'string'],
                    'date_due' => $date('Due date'),
                ],
                ['entry_id'],
                false,
            ),
            $this->tool(
                'delete_booking_entry',
                'Delete a booking entry',
                'Deletes one entry of a draft booking order.',
                fn(array $args, User $user): array => $this->deleteEntry((string)$args['entry_id'], $user),
                ['entry_id' => ['type' => 'string', 'description' => 'Entry id.']],
                ['entry_id'],
                false,
            ),
            $this->tool(
                'book_invoice',
                'Book an invoice',
                'Books an issued or received invoice as propose_invoice_booking proposes it: receivable or '
                . 'payable with the partner, document number and due date (for open items), revenue or cost and '
                . 'VAT. Lines without an account get cost_account. Adds the entries to a draft booking order '
                . '(booking_order_id) or creates one on the invoice date. Refused when already booked.',
                fn(array $args, User $user): array => $this->bookInvoice($args, $user),
                [
                    'invoice_id' => ['type' => 'string', 'description' => 'Invoice id.'],
                    'cost_account' => ['type' => 'string', 'description' => 'Account for lines without one.'],
                    'partner_id' => ['type' => 'string', 'description' => 'Partner, when not found automatically.'],
                    'booking_order_id' => ['type' => 'string', 'description' => 'Add to this draft order.'],
                    'title' => ['type' => 'string', 'description' => 'Title of a new order.'],
                    'date' => $date('Date of a new order; default the invoice date'),
                ],
                ['invoice_id'],
                false,
            ),
            $this->tool(
                'book_bank_transaction',
                'Book a bank transaction',
                'Books a transaction of a bank statement (search_bank_transactions): bank account against '
                . 'the counter account with the partner. Money received closes a receivable (default 120), money '
                . 'paid a payable (default 220). The partner is found by IBAN and the document (doc_no) of an '
                . 'open item by the reference or the amount, so the payment closes the invoice in open items. '
                . 'Adds to a draft order (booking_order_id) or creates one on the transaction date.',
                fn(array $args, User $user): array => $this->bookBankTransaction($args, $user),
                [
                    'transaction_id' => ['type' => 'string', 'description' => 'Bank transaction id.'],
                    'bank_account' => ['type' => 'string', 'default' => '110', 'description' => 'Bank account.'],
                    'counter_account' => ['type' => 'string', 'description' => 'Counter account.'],
                    'partner_id' => ['type' => 'string'],
                    'doc_no' => ['type' => 'string', 'description' => 'Document the payment settles.'],
                    'booking_order_id' => ['type' => 'string', 'description' => 'Add to this draft order.'],
                    'title' => ['type' => 'string', 'description' => 'Title of a new order.'],
                ],
                ['transaction_id'],
                false,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @return array<string, mixed>
     */
    protected function listChart(array $args): array
    {
        $query = $this->fetchTable('Expenses.Accounts')->find()
            ->select(['id', 'code', 'name', 'level'])
            ->orderBy(['lft' => 'ASC']);
        $search = trim((string)($args['search'] ?? ''));
        if ($search !== '') {
            $query->where(['OR' => ['code LIKE' => $search . '%', 'name LIKE' => '%' . $search . '%']]);
        }

        return ['accounts' => $query->disableHydration()->all()->map(fn($a) => [
            'code' => $a['code'],
            'name' => $a['name'],
            'level' => (int)$a['level'],
        ])->toList()];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @return array<string, mixed>
     */
    protected function searchPartners(array $args): array
    {
        $query = $this->fetchTable('Expenses.Partners')->find()
            ->contain(['Contacts'])
            ->orderBy(['Contacts.title' => 'ASC'])
            ->limit($this->limit($args));
        $search = trim((string)($args['search'] ?? ''));
        if ($search !== '') {
            $query->where(['OR' => [
                'Contacts.title LIKE' => '%' . $search . '%',
                'Contacts.tax_no LIKE' => '%' . $search . '%',
            ]]);
        }

        $partners = [];
        foreach ($query->all() as $partner) {
            $partners[] = $this->partner($partner);
        }

        return ['partners' => $partners];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function searchOrders(array $args, User $user): array
    {
        $query = $this->fetchTable('Expenses.BookingOrders')->find()
            ->where(['BookingOrders.owner_id' => $user->company_id])
            ->orderBy(['BookingOrders.date_created' => 'DESC', 'BookingOrders.no' => 'DESC'])
            ->limit($this->limit($args));
        foreach (['status', 'kind'] as $field) {
            if (!empty($args[$field])) {
                $query->where(['BookingOrders.' . $field => (string)$args[$field]]);
            }
        }
        $search = trim((string)($args['search'] ?? ''));
        if ($search !== '') {
            $query->where(['OR' => [
                'BookingOrders.no LIKE' => '%' . $search . '%',
                'BookingOrders.title LIKE' => '%' . $search . '%',
            ]]);
        }
        $start = $this->date($args, 'start');
        $end = $this->date($args, 'end');
        if (is_array($start) || is_array($end)) {
            return is_array($start) ? $start : (array)$end;
        }
        if ($start !== null) {
            $query->where(['BookingOrders.date_created >=' => $start]);
        }
        if ($end !== null) {
            $query->where(['BookingOrders.date_created <=' => $end]);
        }

        $orders = [];
        foreach ($query->all() as $order) {
            /** @var \Expenses\Model\Entity\BookingOrder $order */
            $orders[] = $this->orderSummary($order);
        }

        return ['booking_orders' => $orders, 'count' => count($orders)];
    }

    /**
     * @param string $id Order id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function getOrder(string $id, User $user): array
    {
        $order = $this->findOrder($id, $user);
        if ($order === null) {
            return ['error' => 'Booking order not found.'];
        }

        $entries = $this->fetchTable('Expenses.BookingOrderEntries')->find()
            ->contain(['Accounts', 'Partners' => ['Contacts']])
            ->where(['BookingOrderEntries.booking_order_id' => $order->id])
            ->orderBy(['BookingOrderEntries.no' => 'ASC'])
            ->all();
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = $this->entryRow($entry);
        }
        $debit = round(array_sum(array_column($rows, 'debit')), 2);
        $credit = round(array_sum(array_column($rows, 'credit')), 2);

        return $this->orderSummary($order) + [
            'entries' => $rows,
            'total_debit' => $debit,
            'total_credit' => $credit,
            'balanced' => abs($debit - $credit) < 0.005 && $debit > 0,
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function journal(array $args, User $user): array
    {
        $period = $this->period($args);
        if (isset($period['error'])) {
            return $period;
        }
        $limit = max(1, min(1000, (int)($args['limit'] ?? 200)));
        $entries = (new Ledger((string)$user->company_id))->journal($period['from'], $period['to']);

        $rows = [];
        foreach (array_slice($entries, 0, $limit) as $entry) {
            $rows[] = $this->entryRow($entry) + [
                'date' => $entry->booking_order->date_created->format('Y-m-d'),
                'order_no' => $entry->booking_order->no,
            ];
        }

        return $this->periodInfo($period) + [
            'entries' => $rows,
            'shown' => count($rows),
            'count' => count($entries),
            'total_debit' => round(array_sum(array_map(fn($e) => (float)$e->get('debit'), $entries)), 2),
            'total_credit' => round(array_sum(array_map(fn($e) => (float)$e->get('credit'), $entries)), 2),
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function card(array $args, User $user): array
    {
        $period = $this->period($args);
        if (isset($period['error'])) {
            return $period;
        }
        $accountId = null;
        if (!empty($args['account'])) {
            $accountId = $this->accountId((string)$args['account']);
            if ($accountId === null) {
                return ['error' => sprintf('Account %s does not exist.', $args['account'])];
            }
        }
        $partnerId = empty($args['partner_id']) ? null : (string)$args['partner_id'];
        if ($accountId === null && $partnerId === null) {
            return ['error' => 'Give an account code or a partner_id.'];
        }

        $card = (new Ledger((string)$user->company_id))->card($accountId, $partnerId, $period['from'], $period['to']);
        $balance = round($card['opening']['debit'] - $card['opening']['credit'], 2);
        $rows = [];
        foreach ($card['lines'] as $entry) {
            $balance = round($balance + (float)$entry->get('debit') - (float)$entry->get('credit'), 2);
            $rows[] = $this->entryRow($entry) + [
                'date' => $entry->booking_order->date_created->format('Y-m-d'),
                'order_no' => $entry->booking_order->no,
                'balance' => $balance,
            ];
        }

        return $this->periodInfo($period) + [
            'opening_balance' => round($card['opening']['debit'] - $card['opening']['credit'], 2),
            'entries' => $rows,
            'closing_balance' => $balance,
            'note' => 'Balance is debit minus credit.',
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function trialBalance(array $args, User $user): array
    {
        $period = $this->period($args);
        if (isset($period['error'])) {
            return $period;
        }
        $maxLevel = isset($args['max_level']) && is_numeric($args['max_level']) ? (int)$args['max_level'] : null;

        $rows = [];
        $total = ['debit' => 0.0, 'credit' => 0.0];
        foreach ((new Ledger((string)$user->company_id))->trialBalance($period['from'], $period['to']) as $row) {
            $level = (int)$row['account']->level;
            if ($level === 0) {
                $total['debit'] += $row['debit'];
                $total['credit'] += $row['credit'];
            }
            if ($maxLevel !== null && $level > $maxLevel) {
                continue;
            }
            $rows[] = [
                'code' => $row['account']->code,
                'name' => $row['account']->name,
                'level' => $level,
                'debit' => round($row['debit'], 2),
                'credit' => round($row['credit'], 2),
                'balance' => round($row['debit'] - $row['credit'], 2),
            ];
        }

        return $this->periodInfo($period) + [
            'accounts' => $rows,
            'total_debit' => round($total['debit'], 2),
            'total_credit' => round($total['credit'], 2),
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function partnerBalances(array $args, User $user): array
    {
        $period = $this->period($args);
        if (isset($period['error'])) {
            return $period;
        }
        $accountId = null;
        if (!empty($args['account'])) {
            $accountId = $this->accountId((string)$args['account']);
            if ($accountId === null) {
                return ['error' => sprintf('Account %s does not exist.', $args['account'])];
            }
        }
        $openOnly = ($args['open_only'] ?? true) !== false;

        $rows = [];
        $ledger = new Ledger((string)$user->company_id);
        foreach ($ledger->partnerBalances($accountId, $period['from'], $period['to'], $openOnly) as $row) {
            $rows[] = $this->partner($row['partner']) + [
                'debit' => round($row['debit'], 2),
                'credit' => round($row['credit'], 2),
                'balance' => round($row['debit'] - $row['credit'], 2),
            ];
        }

        return $this->periodInfo($period) + ['partners' => $rows, 'note' => 'Balance is debit minus credit.'];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function incomeStatement(array $args, User $user): array
    {
        $period = $this->period($args);
        if (isset($period['error'])) {
            return $period;
        }
        $statement = (new IncomeStatement((string)$user->company_id))->build($period['from'], $period['to']);

        $items = [];
        foreach ($statement['items'] as $aop => $item) {
            $items[] = ['aop' => $aop, 'label' => $item['label'], 'amount' => $item['amount']];
        }

        return $this->periodInfo($period) + [
            'items' => $items,
            'unmapped_accounts' => $statement['unmapped'],
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function vatSummary(array $args, User $user): array
    {
        try {
            $range = Vat::period((int)$args['year'], (string)$args['period']);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
        $vat = new Vat((string)$user->company_id);
        $ledger = $vat->ledgerSummary($range['from'], $range['to']);
        $settlement = $vat->findSettlement($range['to']);

        return [
            'period' => $range['label'],
            'from' => $range['from']->format('Y-m-d'),
            'to' => $range['to']->format('Y-m-d'),
            'invoices' => $vat->invoiceSummary($range['from'], $range['to']),
            'ledger' => $ledger,
            'payable' => $ledger['balance'] > 0 ? $ledger['balance'] : 0.0,
            'refund' => $ledger['balance'] < 0 ? -$ledger['balance'] : 0.0,
            'settlement' => $settlement === null ? null : $this->orderSummary($settlement),
            'note' => 'Issued invoices by date of service, received by date of issue; ledger from posted orders.',
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function fixedAssets(array $args, User $user): array
    {
        $year = (int)($args['year'] ?? Date::today()->format('Y'));
        try {
            $range = Depreciation::period($year, (string)($args['period'] ?? 'Y'));
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
        $depreciation = new Depreciation((string)$user->company_id);
        $assets = $depreciation->assets();
        $posted = $depreciation->booked($assets, null, true);
        $booking = $depreciation->findBooking($range['to']);
        $due = [];
        foreach ($depreciation->due($range['to'], $booking?->id) as $row) {
            $due[$row['asset']->id] = $row;
        }

        $rows = [];
        foreach ($assets as $asset) {
            $rows[] = [
                'id' => $asset->id,
                'no' => $asset->no,
                'title' => $asset->title,
                'account' => $asset->account?->code,
                'date_in_use' => $asset->date_in_use->format('Y-m-d'),
                'date_disposed' => $asset->date_disposed?->format('Y-m-d'),
                'cost' => (float)$asset->cost,
                'rate' => (float)$asset->rate,
                'depreciation_posted' => $posted[$asset->id] ?? 0.0,
                'net_value' => round((float)$asset->cost - ($posted[$asset->id] ?? 0.0), 2),
                'due_until_period_end' => $due[$asset->id]['accumulated'] ?? null,
                'to_book' => $due[$asset->id]['amount'] ?? null,
            ];
        }

        return [
            'period' => $range['label'],
            'to' => $range['to']->format('Y-m-d'),
            'assets' => $rows,
            'depreciation_order' => $booking === null ? null : $this->orderSummary($booking),
        ];
    }

    /**
     * @param string $invoiceId Invoice id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function proposeInvoice(string $invoiceId, User $user): array
    {
        $invoice = $this->fetchTable('Documents.Invoices')->find()
            ->contain(['DocumentsCounters', 'InvoicesTaxes', 'InvoicesItems', 'Issuers', 'Receivers'])
            ->where(['Invoices.id' => $invoiceId, 'Invoices.owner_id' => $user->company_id])
            ->first();
        if ($invoice === null) {
            return ['error' => 'Invoice not found.'];
        }

        $codes = $this->fetchTable('Expenses.Accounts')->find()
            ->select(['id', 'code'])
            ->all()
            ->combine('id', 'code')
            ->toArray();
        $partner = InvoiceBooking::partner($invoice);
        $lines = [];
        foreach (InvoiceBooking::propose($invoice) as $line) {
            $code = $line['account_id'] === null ? null : ($codes[$line['account_id']] ?? null);
            $lines[] = [
                'account' => $code,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'partner_id' => $code !== null && preg_match('/^(12|22)/', (string)$code) ? $partner?->id : null,
                'invoice_id' => $invoice->id,
            ];
        }

        $booked = $this->fetchTable('Expenses.BookingOrderEntries')->find()
            ->contain(['BookingOrders'])
            ->where(['BookingOrderEntries.model' => 'Invoice', 'BookingOrderEntries.foreign_id' => $invoice->id])
            ->first();

        return [
            'invoice' => [
                'id' => $invoice->id,
                'no' => $invoice->get('no'),
                'title' => $invoice->get('title'),
                'direction' => InvoiceBooking::isReceived($invoice) ? 'received' : 'issued',
                'date_issue' => $invoice->get('dat_issue')?->format('Y-m-d'),
                'date_service' => $invoice->get('dat_service')?->format('Y-m-d'),
                'date_due' => $invoice->get('dat_expire')?->format('Y-m-d'),
                'counterparty' => InvoiceBooking::counterparty($invoice)?->get('title'),
                'market' => InvoiceBooking::market($invoice),
                'amounts' => InvoiceBooking::amounts($invoice),
            ],
            'partner' => $partner === null ? null : $this->partner($partner),
            'lines' => $lines,
            'already_booked_in' => $booked === null ? null : $this->orderSummary($booked->get('booking_order')),
            'note' => 'A line with account null must get an account (e.g. a cost account of class 4) before '
                . 'create_booking_order. Without a partner, add the counterparty as a partner first.',
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function createOrder(array $args, User $user): array
    {
        $date = $this->date($args, 'date');
        if (!$date instanceof Date) {
            return is_array($date) ? $date : ['error' => 'date is required.'];
        }
        $entries = $args['entries'] ?? null;
        if (!is_array($entries) || $entries === []) {
            return ['error' => 'Give at least two entries.'];
        }

        $OrderTable = $this->fetchTable('Expenses.BookingOrders');
        $order = $OrderTable->newEntity([
            'title' => (string)$args['title'],
            'date_created' => $date,
            'status' => BookingOrder::STATUS_DRAFT,
        ]);
        $order->set('owner_id', $user->company_id, ['guard' => false]);
        $order->set('opener_id', $user->id, ['guard' => false]);
        if (!$user->can('edit', $order)) {
            return ['error' => 'You may not create booking orders.'];
        }

        $rows = $this->entryRows($entries, (string)$args['title']);
        if (isset($rows['error'])) {
            return $rows;
        }
        $linkError = $this->bankLinkError($args, $rows, $user, null);
        if ($linkError !== null) {
            return $linkError;
        }
        if (!empty($args['bank_statement_id'])) {
            $order->patch(['model' => 'BankStatement', 'foreign_id' => (string)$args['bank_statement_id']]);
        }

        $Entries = $this->fetchTable('Expenses.BookingOrderEntries');
        // Returning false from the closure rolls the order back when an entry cannot be saved.
        $error = null;
        $OrderTable->getConnection()->transactional(function () use ($OrderTable, $Entries, $order, $rows, &$error) {
            if (!$OrderTable->save($order)) {
                $error = ['error' => 'The booking order could not be saved.', 'errors' => $order->getErrors()];

                return false;
            }
            foreach ($rows as $i => $row) {
                $entity = $Entries->newEntity($row + ['booking_order_id' => $order->id]);
                if (!$Entries->save($entity)) {
                    $error = [
                        'error' => sprintf('Entry %d could not be saved.', $i + 1),
                        'errors' => $entity->getErrors(),
                    ];

                    return false;
                }
            }

            return true;
        });
        if ($error !== null) {
            return $error;
        }

        return $this->getOrder((string)$order->id, $user);
    }

    /**
     * @param string $id Order id.
     * @param string $action "post" or "unpost".
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function setStatus(string $id, string $action, User $user): array
    {
        $order = $this->findOrder($id, $user);
        if ($order === null) {
            return ['error' => 'Booking order not found.'];
        }
        if (!$user->can($action, $order)) {
            return ['error' => $action === 'post'
                ? 'Only a draft booking order of yours (or as admin) can be posted.'
                : 'Only an admin can return a posted (not locked) booking order to draft.'];
        }
        $order->status = $action === 'post' ? BookingOrder::STATUS_POSTED : BookingOrder::STATUS_DRAFT;
        $Orders = $this->fetchTable('Expenses.BookingOrders');
        if (!$Orders->save($order)) {
            return ['error' => $this->firstError($order) ?? 'The status could not be changed.'];
        }

        return $this->getOrder($id, $user);
    }

    /**
     * @param string $id Order id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function deleteOrder(string $id, User $user): array
    {
        $order = $this->findOrder($id, $user);
        if ($order === null) {
            return ['error' => 'Booking order not found.'];
        }
        if (!$user->can('delete', $order)) {
            return ['error' => 'Only an admin can delete a draft booking order.'];
        }
        $Orders = $this->fetchTable('Expenses.BookingOrders');
        $summary = $this->orderSummary($order);
        $this->fetchTable('Expenses.BookingOrderEntries')->deleteAll(['booking_order_id' => $order->id]);
        if (!$Orders->delete($order)) {
            return ['error' => $this->firstError($order) ?? 'The booking order could not be deleted.'];
        }

        return ['deleted' => $summary];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function bookPayroll(array $args, User $user): array
    {
        $date = $this->date($args, 'date');
        if (!$date instanceof Date) {
            return is_array($date) ? $date : ['error' => 'date is required.'];
        }
        $amounts = [];
        foreach (array_keys(Payroll::FIELDS) as $field) {
            $amounts[$field] = round((float)($args[$field] ?? 0), 2);
        }

        return $this->generated(
            $user,
            fn() => (new Payroll((string)$user->company_id, (string)$user->id))
                ->create($date, (string)$args['title'], $amounts),
        );
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function saveAsset(array $args, User $user): array
    {
        if (!$user->hasRole('admin')) {
            return ['error' => 'Only admins may change fixed assets.'];
        }
        /** @var \Expenses\Model\Table\FixedAssetsTable $Assets */
        $Assets = $this->fetchTable('Expenses.FixedAssets');
        if (!empty($args['id'])) {
            $asset = $Assets->find()->where(['id' => (string)$args['id'], 'owner_id' => $user->company_id])->first();
            if ($asset === null) {
                return ['error' => 'Fixed asset not found.'];
            }
        } else {
            $asset = $Assets->newEmptyEntity();
            $asset->owner_id = (string)$user->company_id;
        }

        $data = array_intersect_key($args, array_flip([
            'no', 'title', 'date_acquired', 'date_in_use', 'date_disposed', 'cost', 'rate',
            'opening_depreciation', 'descript',
        ]));
        foreach (
            ['account' => 'account_id', 'correction_account' => 'correction_account_id',
            'expense_account' => 'expense_account_id'] as $arg => $field
        ) {
            if (!empty($args[$arg])) {
                $accountId = $this->accountId((string)$args[$arg]);
                if ($accountId === null) {
                    return ['error' => sprintf('Account %s does not exist.', $args[$arg])];
                }
                $data[$field] = $accountId;
            }
        }
        $asset = $Assets->patchEntity($asset, $data);
        if (!$Assets->save($asset)) {
            return ['error' => 'The fixed asset could not be saved.', 'errors' => $asset->getErrors()];
        }

        return ['saved' => [
            'id' => $asset->id,
            'no' => $asset->no,
            'title' => $asset->title,
            'cost' => (float)$asset->cost,
            'rate' => (float)$asset->rate,
        ]];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function lock(array $args, User $user): array
    {
        if (!$user->hasRole('admin')) {
            return ['error' => 'Only admins may lock the ledger.'];
        }
        $until = $this->date($args, 'until');
        if (is_array($until)) {
            return $until;
        }
        try {
            (new FiscalYear((string)$user->company_id, (string)$user->id))->lock($until);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return ['locked_until' => $until?->format('Y-m-d')];
    }

    /**
     * Checks the bank links of an order: the statement (bank_statement_id) and the transactions of the rows
     * belong to the company, and no transaction is booked in another order already.
     *
     * @param array<string, mixed> $args Arguments.
     * @param array<array<string, mixed>> $rows Entry rows (entryRows()).
     * @param \App\Model\Entity\User $user User.
     * @param string|null $orderId The order being changed; its own entries do not count as booked elsewhere.
     * @return array<string, mixed>|null Error or null.
     */
    protected function bankLinkError(array $args, array $rows, User $user, ?string $orderId): ?array
    {
        if (!empty($args['bank_statement_id'])) {
            $exists = $this->fetchTable('Expenses.BankStatements')->exists([
                'id' => (string)$args['bank_statement_id'],
                'owner_id' => $user->company_id,
            ]);
            if (!$exists) {
                return ['error' => 'Bank statement not found.'];
            }
        }

        $ids = [];
        foreach ($rows as $row) {
            if (($row['model'] ?? null) === 'BankStatementEntry') {
                $ids[(string)$row['foreign_id']] = true;
            }
        }
        if ($ids === []) {
            return null;
        }
        $ids = array_keys($ids);
        $found = $this->fetchTable('Expenses.BankStatementEntries')->find()
            ->innerJoinWith('BankStatements')
            ->where(['BankStatementEntries.id IN' => $ids, 'BankStatements.owner_id' => $user->company_id])
            ->all()
            ->extract('id')
            ->toList();
        $missing = array_diff($ids, array_map('strval', $found));
        if ($missing !== []) {
            return ['error' => 'Bank transaction not found: ' . implode(', ', $missing) . '.'];
        }

        $booked = $this->fetchTable('Expenses.BookingOrderEntries')->find()
            ->contain(['BookingOrders'])
            ->where(['BookingOrderEntries.model' => 'BankStatementEntry', 'BookingOrderEntries.foreign_id IN' => $ids]);
        if ($orderId !== null) {
            $booked->where(['BookingOrderEntries.booking_order_id !=' => $orderId]);
        }
        $booked = $booked->first();
        if ($booked !== null) {
            $other = $booked->get('booking_order');

            return ['error' => sprintf(
                'Bank transaction %s is already booked in %s.',
                $booked->get('foreign_id'),
                $other?->get('no') ?? $other?->get('title') ?? $booked->get('booking_order_id'),
            )];
        }

        return null;
    }

    /**
     * Entry rows from the entries argument of the tools.
     *
     * @param array<mixed> $entries Entries.
     * @param string $default Default description.
     * @return array<mixed> Rows, or an error.
     */
    protected function entryRows(array $entries, string $default): array
    {
        $rows = [];
        foreach (array_values($entries) as $i => $entry) {
            if (!is_array($entry) || empty($entry['account'])) {
                return ['error' => sprintf('Entry %d has no account.', $i + 1)];
            }
            $accountId = $this->accountId((string)$entry['account']);
            if ($accountId === null) {
                return ['error' => sprintf('Entry %d: account %s does not exist.', $i + 1, $entry['account'])];
            }
            $debit = round((float)($entry['debit'] ?? 0), 2);
            $credit = round((float)($entry['credit'] ?? 0), 2);
            if ($debit < 0 || $credit < 0 || ($debit === 0.0 && $credit === 0.0)) {
                return ['error' => sprintf('Entry %d needs a positive debit or credit.', $i + 1)];
            }
            $due = $this->date($entry, 'date_due');
            if (is_array($due)) {
                return $due;
            }
            $row = [
                'account_id' => $accountId,
                'partner_id' => empty($entry['partner_id']) ? null : (string)$entry['partner_id'],
                'no' => $i + 1,
                'descript' => mb_substr((string)($entry['description'] ?? $default), 0, 255),
                'debit' => number_format($debit, 2, '.', ''),
                'credit' => number_format($credit, 2, '.', ''),
                'doc_no' => empty($entry['doc_no']) ? null : mb_substr(trim((string)$entry['doc_no']), 0, 100),
                'date_due' => $due,
            ];
            if (!empty($entry['invoice_id'])) {
                $row['model'] = 'Invoice';
                $row['foreign_id'] = (string)$entry['invoice_id'];
            }
            if (!empty($entry['transaction_id'])) {
                if (!empty($entry['invoice_id'])) {
                    return ['error' => sprintf('Entry %d: give invoice_id or transaction_id, not both.', $i + 1)];
                }
                $row['model'] = 'BankStatementEntry';
                $row['foreign_id'] = (string)$entry['transaction_id'];
            }
            if (!empty($entry['model']) && !empty($entry['foreign_id'])) {
                $row['model'] = (string)$entry['model'];
                $row['foreign_id'] = (string)$entry['foreign_id'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Saves the rows into the order, numbered after its last entry. Everything (with the order when it is
     * new) is rolled back when one cannot be saved.
     *
     * @param \Expenses\Model\Entity\BookingOrder $order Order, new or a draft.
     * @param array<array<string, mixed>> $rows Rows.
     * @param bool $replace Delete the existing entries first.
     * @param array<string, mixed> $orderData Changes of the order.
     * @return array<string, mixed>|null Error or null.
     */
    protected function saveRows(BookingOrder $order, array $rows, bool $replace = false, array $orderData = []): ?array
    {
        $Orders = $this->fetchTable('Expenses.BookingOrders');
        /** @var \Expenses\Model\Table\BookingOrderEntriesTable $Entries */
        $Entries = $this->fetchTable('Expenses.BookingOrderEntries');
        $error = null;
        $Orders->getConnection()->transactional(
            function () use ($Orders, $Entries, $order, $rows, $replace, $orderData, &$error) {
                if ($orderData !== [] || $order->isNew()) {
                    $Orders->patchEntity($order, $orderData);
                    if (!$Orders->save($order)) {
                        $error = ['error' => $this->firstError($order) ?? 'The booking order could not be saved.'];

                        return false;
                    }
                }
                $next = 1;
                if ($replace) {
                    foreach ($Entries->find()->where(['booking_order_id' => $order->id])->all() as $old) {
                        if (!$Entries->delete($old)) {
                            $error = ['error' => $this->firstError($old) ?? 'An entry could not be deleted.'];

                            return false;
                        }
                    }
                } else {
                    $next = $Entries->nextNumber((string)$order->id);
                }
                foreach (array_values($rows) as $i => $row) {
                    $entity = $Entries->newEntity(['no' => $next + $i] + $row + ['booking_order_id' => $order->id]);
                    if (!$Entries->save($entity)) {
                        $error = [
                            'error' => sprintf('Entry %d could not be saved.', $i + 1),
                            'errors' => $entity->getErrors(),
                        ];

                        return false;
                    }
                }

                return true;
            },
        );

        return $error;
    }

    /**
     * A draft order of the company that the user may change, or a new one.
     *
     * @param array<string, mixed> $args Arguments with booking_order_id, or title and date.
     * @param \App\Model\Entity\User $user User.
     * @param string $title Default title.
     * @param \Cake\I18n\Date|null $date Default date.
     * @return \Expenses\Model\Entity\BookingOrder|array<string, mixed> Order or error.
     */
    protected function targetOrder(array $args, User $user, string $title, ?Date $date): BookingOrder|array
    {
        if (!empty($args['booking_order_id'])) {
            $order = $this->findOrder((string)$args['booking_order_id'], $user);
            if ($order === null) {
                return ['error' => 'Booking order not found.'];
            }
            if ($order->status !== BookingOrder::STATUS_DRAFT || !$user->can('edit', $order)) {
                return ['error' => 'Entries can be added only to a draft booking order you may edit.'];
            }

            return $order;
        }
        $given = $this->date($args, 'date');
        if (is_array($given)) {
            return $given;
        }
        $date = $given ?? $date;
        if ($date === null) {
            return ['error' => 'date is required.'];
        }
        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $this->fetchTable('Expenses.BookingOrders')->newEntity([
            'title' => mb_substr(empty($args['title']) ? $title : (string)$args['title'], 0, 255),
            'date_created' => $date,
            'status' => BookingOrder::STATUS_DRAFT,
        ]);
        $order->set('owner_id', $user->company_id, ['guard' => false]);
        $order->set('opener_id', $user->id, ['guard' => false]);
        if (!$user->can('edit', $order)) {
            return ['error' => 'You may not create booking orders.'];
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function openItems(array $args, User $user): array
    {
        $until = $this->date($args, 'until') ?? Date::today();
        if (is_array($until)) {
            return $until;
        }
        $accountId = null;
        if (!empty($args['account'])) {
            $accountId = $this->accountId((string)$args['account']);
            if ($accountId === null) {
                return ['error' => sprintf('Account %s does not exist.', $args['account'])];
            }
        }
        $partnerId = empty($args['partner_id']) ? null : (string)$args['partner_id'];

        $groups = [];
        $total = 0.0;
        foreach ((new Ledger((string)$user->company_id))->openItems($accountId, $until, $partnerId) as $group) {
            $groups[] = [
                'account' => $group['account']->code,
                'account_name' => $group['account']->name,
                'partner' => $this->partner($group['partner']),
                'open' => $group['open'],
                'items' => array_map(fn(array $item): array => [
                    'doc_no' => $item['doc_no'],
                    'booking_order' => $item['order_no'],
                    'date' => $item['date']?->format('Y-m-d'),
                    'date_due' => $item['date_due']?->format('Y-m-d'),
                    'days_overdue' => $item['date_due'] !== null && $item['date_due']->lessThan($until)
                        ? (int)$item['date_due']->diffInDays($until) : null,
                    'amount' => $item['amount'],
                    'open' => $item['open'],
                ], $group['items']),
            ];
            $total += $group['open'];
        }

        return ['until' => $until->format('Y-m-d'), 'groups' => $groups, 'total_open' => round($total, 2)];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function addPartner(array $args, User $user): array
    {
        $contact = $this->fetchTable('Crm.Contacts')->find()
            ->where(['Contacts.id' => (string)$args['contact_id'], 'Contacts.owner_id' => $user->company_id])
            ->first();
        if ($contact === null) {
            return ['error' => 'Contact not found.'];
        }
        $Partners = $this->fetchTable('Expenses.Partners');
        $partner = $Partners->find()
            ->contain(['Contacts'])
            ->where(['Partners.contact_id' => $contact->get('id')])
            ->first();
        if ($partner !== null) {
            return $this->partner($partner) + ['created' => false];
        }
        $partner = $Partners->newEntity([
            'contact_id' => $contact->get('id'),
            'role' => in_array($args['role'] ?? null, ['buyer', 'seller'], true) ? $args['role'] : 'buyer',
        ]);
        if (!$user->can('edit', $partner)) {
            return ['error' => 'You may not add partners.'];
        }
        if (!$Partners->save($partner)) {
            return ['error' => 'The partner could not be saved.', 'errors' => $partner->getErrors()];
        }
        $partner->set('contact', $contact);

        return $this->partner($partner) + ['created' => true];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function updateOrder(array $args, User $user): array
    {
        $order = $this->findOrder((string)$args['id'], $user);
        if ($order === null) {
            return ['error' => 'Booking order not found.'];
        }
        if ($order->status !== BookingOrder::STATUS_DRAFT || !$user->can('edit', $order)) {
            return ['error' => 'Only a draft booking order you may edit can change.'];
        }
        $data = [];
        if (!empty($args['title'])) {
            $data['title'] = (string)$args['title'];
        }
        $date = $this->date($args, 'date');
        if (is_array($date)) {
            return $date;
        }
        if ($date !== null) {
            $data['date_created'] = $date;
        }
        $rows = [];
        $replace = isset($args['entries']) && is_array($args['entries']);
        if ($replace) {
            $rows = $this->entryRows($args['entries'], (string)($data['title'] ?? $order->title));
            if (isset($rows['error'])) {
                return $rows;
            }
        }
        $linkError = $this->bankLinkError($args, $rows, $user, (string)$order->id);
        if ($linkError !== null) {
            return $linkError;
        }
        if (!empty($args['bank_statement_id'])) {
            $data['model'] = 'BankStatement';
            $data['foreign_id'] = (string)$args['bank_statement_id'];
        }
        $error = $this->saveRows($order, $rows, $replace, $data);

        return $error ?? $this->getOrder((string)$order->id, $user);
    }

    /**
     * An entry of the company in a draft order the user may change.
     *
     * @param string $id Entry id.
     * @param \App\Model\Entity\User $user User.
     * @return \Cake\Datasource\EntityInterface|array<string, mixed> Entry or error.
     */
    protected function draftEntry(string $id, User $user): EntityInterface|array
    {
        $entry = $this->fetchTable('Expenses.BookingOrderEntries')->find()
            ->contain(['BookingOrders'])
            ->where(['BookingOrderEntries.id' => $id, 'BookingOrders.owner_id' => $user->company_id])
            ->first();
        if ($entry === null) {
            return ['error' => 'Entry not found.'];
        }
        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $entry->get('booking_order');
        if ($order->status !== BookingOrder::STATUS_DRAFT || !$user->can('edit', $order)) {
            return ['error' => 'Only entries of a draft booking order you may edit can change.'];
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function updateEntry(array $args, User $user): array
    {
        $entry = $this->draftEntry((string)$args['entry_id'], $user);
        if (is_array($entry)) {
            return $entry;
        }
        $data = [];
        if (!empty($args['account'])) {
            $accountId = $this->accountId((string)$args['account']);
            if ($accountId === null) {
                return ['error' => sprintf('Account %s does not exist.', $args['account'])];
            }
            $data['account_id'] = $accountId;
        }
        foreach (['debit', 'credit'] as $field) {
            if (array_key_exists($field, $args)) {
                $data[$field] = number_format(round((float)$args[$field], 2), 2, '.', '');
            }
        }
        if (array_key_exists('description', $args)) {
            $data['descript'] = mb_substr((string)$args['description'], 0, 255);
        }
        foreach (['partner_id', 'doc_no'] as $field) {
            if (array_key_exists($field, $args)) {
                $data[$field] = $args[$field] === '' || $args[$field] === null ? null : (string)$args[$field];
            }
        }
        if (array_key_exists('date_due', $args)) {
            $due = $this->date($args, 'date_due');
            if (is_array($due)) {
                return $due;
            }
            $data['date_due'] = $due;
        }
        $Entries = $this->fetchTable('Expenses.BookingOrderEntries');
        $entry = $Entries->patchEntity($entry, $data);
        if (!$Entries->save($entry)) {
            return ['error' => $this->firstError($entry) ?? 'The entry could not be saved.'];
        }

        return $this->getOrder((string)$entry->get('booking_order_id'), $user);
    }

    /**
     * @param string $id Entry id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function deleteEntry(string $id, User $user): array
    {
        $entry = $this->draftEntry($id, $user);
        if (is_array($entry)) {
            return $entry;
        }
        if (!$this->fetchTable('Expenses.BookingOrderEntries')->delete($entry)) {
            return ['error' => $this->firstError($entry) ?? 'The entry could not be deleted.'];
        }

        return $this->getOrder((string)$entry->get('booking_order_id'), $user);
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function bookInvoice(array $args, User $user): array
    {
        $proposal = $this->proposeInvoice((string)$args['invoice_id'], $user);
        if (isset($proposal['error'])) {
            return $proposal;
        }
        if ($proposal['already_booked_in'] !== null) {
            return ['error' => sprintf('The invoice is already booked in %s.', $proposal['already_booked_in']['no'])];
        }
        $invoice = $proposal['invoice'];
        $partnerId = empty($args['partner_id'])
            ? ($proposal['partner']['partner_id'] ?? null)
            : (string)$args['partner_id'];

        $entries = [];
        foreach ($proposal['lines'] as $line) {
            if ($line['account'] === null) {
                if (empty($args['cost_account'])) {
                    return [
                        'error' => 'A line has no account: give cost_account (e.g. a cost account of class 4).',
                        'errors' => ['lines' => $proposal['lines']],
                    ];
                }
                $line['account'] = (string)$args['cost_account'];
            }
            $isOpenItem = preg_match('/^(12|22)/', (string)$line['account']) === 1;
            if ($isOpenItem && $partnerId === null) {
                return ['error' => 'The invoice has no partner: add the counterparty with add_partner and give '
                    . 'partner_id.'];
            }
            $line['partner_id'] = $isOpenItem ? $partnerId : null;
            $line['description'] = trim(sprintf('%s %s', $invoice['no'], $invoice['counterparty'] ?? ''));
            $line['doc_no'] = $isOpenItem ? $invoice['no'] : null;
            $line['date_due'] = $isOpenItem ? $invoice['date_due'] : null;
            $entries[] = $line;
        }

        $date = $invoice['direction'] === 'received' ? $invoice['date_issue'] : $invoice['date_service'];
        $order = $this->targetOrder(
            $args,
            $user,
            trim(sprintf('%s %s', $invoice['no'], $invoice['counterparty'] ?? '')),
            $date === null ? null : Date::parse((string)$date),
        );
        if (is_array($order)) {
            return $order;
        }
        $rows = $this->entryRows($entries, (string)$invoice['no']);
        if (isset($rows['error'])) {
            return $rows;
        }
        $error = $this->saveRows($order, $rows);

        return $error ?? $this->getOrder((string)$order->id, $user);
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function bookBankTransaction(array $args, User $user): array
    {
        $transaction = $this->fetchTable('Expenses.BankStatementEntries')->find()
            ->contain(['BankStatements'])
            ->where([
                'BankStatementEntries.id' => (string)$args['transaction_id'],
                'BankStatements.owner_id' => $user->company_id,
            ])
            ->first();
        if ($transaction === null) {
            return ['error' => 'Bank transaction not found.'];
        }
        $booked = $this->fetchTable('Expenses.BookingOrderEntries')->find()
            ->contain(['BookingOrders'])
            ->where([
                'BookingOrderEntries.model' => 'BankStatementEntry',
                'BookingOrderEntries.foreign_id' => $transaction->get('id'),
            ])
            ->first();
        if ($booked !== null) {
            return ['error' => sprintf(
                'The transaction is already booked in %s.',
                $booked->get('booking_order')->get('no'),
            )];
        }

        $linker = new BookingLinker();
        if (!empty($args['partner_id'])) {
            $partner = $this->fetchTable('Expenses.Partners')->find()
                ->where(['id' => (string)$args['partner_id']])
                ->first();
            if ($partner === null) {
                return ['error' => 'Partner not found.'];
            }
        } else {
            $partner = $linker->partnerByIban((string)$transaction->get('iban'));
        }
        $docNo = empty($args['doc_no'])
            ? $linker->defaultDocument(
                $transaction,
                'BankStatementEntry',
                (string)$user->company_id,
                $partner,
            )['doc_no']
            : (string)$args['doc_no'];

        $amount = round((float)$transaction->get('credit') - (float)$transaction->get('debit'), 2);
        if ($amount === 0.0) {
            return ['error' => 'The transaction has no amount.'];
        }
        $received = $amount > 0;
        $value = abs($amount);
        $counter = empty($args['counter_account']) ? ($received ? '120' : '220') : (string)$args['counter_account'];
        $bank = empty($args['bank_account']) ? '110' : (string)$args['bank_account'];
        $description = mb_substr(trim(sprintf(
            '%s %s',
            (string)$transaction->get('client'),
            (string)($transaction->get('descript') ?: $transaction->get('ref')),
        )), 0, 255);
        $link = [
            'model' => 'BankStatementEntry',
            'foreign_id' => $transaction->get('id'),
            'description' => $description,
        ];
        $entries = [
            ['account' => $bank, 'debit' => $received ? $value : 0, 'credit' => $received ? 0 : $value] + $link,
            [
                'account' => $counter,
                'debit' => $received ? 0 : $value,
                'credit' => $received ? $value : 0,
                'partner_id' => $partner?->get('id'),
                'doc_no' => $docNo,
            ] + $link,
        ];

        $statement = $transaction->get('bank_statement');
        $date = $transaction->get('dat_issue') ?? $statement->get('dat_issue');
        $order = $this->targetOrder(
            $args,
            $user,
            sprintf('Izpisek %s', (string)$statement->get('no')),
            $date instanceof Date ? $date : null,
        );
        if (is_array($order)) {
            return $order;
        }
        $rows = $this->entryRows($entries, $description);
        if (isset($rows['error'])) {
            return $rows;
        }
        $error = $this->saveRows($order, $rows);
        if ($error !== null) {
            return $error;
        }

        return $this->getOrder((string)$order->id, $user) + [
            'matched' => ['partner_id' => $partner?->get('id'), 'doc_no' => $docNo],
        ];
    }

    /**
     * Runs a generator of a draft booking order (admins only) and returns the order with its entries.
     *
     * @param \App\Model\Entity\User $user User.
     * @param callable(): \Expenses\Model\Entity\BookingOrder $create Generator.
     * @return array<string, mixed>
     */
    protected function generated(User $user, callable $create): array
    {
        if (!$user->hasRole('admin')) {
            return ['error' => 'Only admins may create this booking order.'];
        }
        try {
            $order = $create();
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->getOrder((string)$order->id, $user);
    }

    /**
     * @param string $id Order id.
     * @param \App\Model\Entity\User $user User.
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    protected function findOrder(string $id, User $user): ?BookingOrder
    {
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = $this->fetchTable('Expenses.BookingOrders')->find()
            ->where(['BookingOrders.id' => $id, 'BookingOrders.owner_id' => $user->company_id])
            ->first();

        return $order;
    }

    /**
     * @param \Expenses\Model\Entity\BookingOrder $order Order.
     * @return array<string, mixed>
     */
    protected function orderSummary(BookingOrder $order): array
    {
        return [
            'id' => $order->id,
            'no' => $order->no,
            'date' => $order->date_created?->format('Y-m-d'),
            'title' => $order->title,
            'status' => $order->status,
            'kind' => $order->kind,
            'linked' => $order->model ? $order->model . ':' . $order->foreign_id : null,
        ];
    }

    /**
     * @param \Cake\Datasource\EntityInterface $entry Booking order entry with Accounts and Partners.Contacts.
     * @return array<string, mixed>
     */
    protected function entryRow(EntityInterface $entry): array
    {
        return [
            'id' => $entry->get('id'),
            'no' => $entry->get('no'),
            'account' => $entry->get('account')?->get('code'),
            'account_name' => $entry->get('account')?->get('name'),
            'partner_id' => $entry->get('partner_id'),
            'partner' => $entry->get('partner')?->get('contact')?->get('title'),
            'description' => $entry->get('descript'),
            'debit' => round((float)$entry->get('debit'), 2),
            'credit' => round((float)$entry->get('credit'), 2),
            'doc_no' => $entry->get('doc_no'),
            'date_due' => $entry->get('date_due')?->format('Y-m-d'),
            'linked' => $entry->get('model') ? $entry->get('model') . ':' . $entry->get('foreign_id') : null,
        ];
    }

    /**
     * @param \Cake\Datasource\EntityInterface $partner Partner with Contacts.
     * @return array<string, mixed>
     */
    protected function partner(EntityInterface $partner): array
    {
        return [
            'partner_id' => $partner->get('id'),
            'name' => $partner->get('contact')?->get('title'),
            'tax_no' => $partner->get('contact')?->get('tax_no'),
            'role' => $partner->get('role'),
        ];
    }

    /**
     * @param string $code Account code.
     * @return int|null
     */
    protected function accountId(string $code): ?int
    {
        $id = $this->fetchTable('Expenses.Accounts')->find()
            ->select(['id'])
            ->where(['code' => trim($code)])
            ->disableHydration()
            ->first();

        return $id === null ? null : (int)$id['id'];
    }

    /**
     * Period from the arguments from/to; defaults to 1 January of this year until today.
     *
     * @param array<string, mixed> $args Arguments.
     * @return array{from: \Cake\I18n\Date, to: \Cake\I18n\Date}|array{error: string}
     */
    protected function period(array $args): array
    {
        $from = $this->date($args, 'from');
        $to = $this->date($args, 'to');
        if (is_array($from)) {
            return ['error' => (string)$from['error']];
        }
        if (is_array($to)) {
            return ['error' => (string)$to['error']];
        }
        $to ??= Date::today();
        $from ??= $to->startOfYear();
        if ($from->greaterThan($to)) {
            return ['error' => 'from must not be after to.'];
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * @param array{from: \Cake\I18n\Date, to: \Cake\I18n\Date} $period Period.
     * @return array<string, string>
     */
    protected function periodInfo(array $period): array
    {
        return ['from' => $period['from']->format('Y-m-d'), 'to' => $period['to']->format('Y-m-d')];
    }

    /**
     * First validation or rule error of an entity.
     *
     * @param \Cake\Datasource\EntityInterface $entity Entity.
     * @return string|null
     */
    protected function firstError(EntityInterface $entity): ?string
    {
        foreach ($entity->getErrors() as $errors) {
            foreach ((array)$errors as $error) {
                if (is_string($error)) {
                    return $error;
                }
            }
        }

        return null;
    }
}
