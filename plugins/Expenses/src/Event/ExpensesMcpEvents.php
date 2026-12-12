<?php
declare(strict_types=1);

namespace Expenses\Event;

use App\Mcp\Tool\CallbackTool;
use App\Mcp\Tool\ToolInterface;
use App\Model\Entity\User;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Routing\Exception\MissingRouteException;
use Cake\Routing\Router;
use Expenses\Lib\BankStatementImport;
use Expenses\Model\Entity\BankStatement;
use RuntimeException;
use Throwable;

/**
 * Tools of the MCP server for the Expenses module: bank accounts and statements, their transactions, the
 * import of a camt.053 bank statement and the list of expenses. The module has no AI assistant tools, so the
 * logic is here (`CallbackTool`); the import is that of the web form (`BankStatementImport`).
 */
class ExpensesMcpEvents implements EventListenerInterface
{
    use LocatorAwareTrait;

    /**
     * Largest bank statement accepted, in bytes.
     */
    public const MAX_STATEMENT_BYTES = 10 * 1024 * 1024;

    /**
     * Most rows of a list.
     */
    protected const MAX_LIMIT = 200;

    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.Mcp.tools' => 'mcpTools',
            'App.Mcp.instructions' => 'mcpInstructions',
        ];
    }

    /**
     * Guidance for the model about the Expenses module.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $instructions Lines of the instructions.
     * @return void
     */
    public function mcpInstructions(Event $event, ArrayObject $instructions): void
    {
        $instructions->append(
            '- Expenses: bank statements are imported from ISO 20022 camt.053 XML files (import_bank_statement); '
            . 'pass the file unchanged, never a statement you composed or converted yourself. Amounts are in the '
            . 'currency of the statement; credit is money received, debit money paid. To find a payment use '
            . 'search_bank_transactions.',
        );
    }

    /**
     * Add the tools.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $tools List of tools.
     * @return void
     */
    public function mcpTools(Event $event, ArrayObject $tools): void
    {
        foreach ($this->definitions() as $tool) {
            $tools->append($tool);
        }
    }

    /**
     * @return array<int, \App\Mcp\Tool\ToolInterface>
     */
    public function definitions(): array
    {
        $date = fn(string $what): array => ['type' => 'string', 'description' => $what . ' (YYYY-MM-DD).'];
        $limit = ['type' => 'integer', 'default' => 50, 'description' => 'Most rows, at most 200.'];
        $iban = ['type' => 'string', 'description' => 'IBAN of the account (list_bank_accounts).'];

        return [
            $this->tool(
                'list_bank_accounts',
                'List bank accounts',
                'Lists the bank accounts (IBAN) of the company that have imported statements, with the last '
                . 'statement of each: number, date and closing balance.',
                fn(array $args, User $user): array => $this->listAccounts($user),
            ),
            $this->tool(
                'search_bank_statements',
                'Search bank statements',
                'Lists imported bank statements, newest first: id, no, iban, date, currency, credit and debit '
                . 'totals, number of transactions and view_url.',
                fn(array $args, User $user): array => $this->searchStatements($args, $user),
                [
                    'iban' => $iban,
                    'start' => $date('Statements issued on or after'),
                    'end' => $date('Statements issued on or before'),
                    'search' => ['type' => 'string', 'description' => 'Part of the statement number or IBAN.'],
                    'limit' => $limit,
                ],
            ),
            $this->tool(
                'get_bank_statement',
                'Get a bank statement',
                'A bank statement with all its transactions: date, counterparty, IBAN, reference, description, '
                . 'credit, debit, and whether the transaction is already booked.',
                fn(array $args, User $user): array => $this->getStatement((string)$args['id'], $user),
                ['id' => ['type' => 'string', 'description' => 'Bank statement id.']],
                ['id'],
            ),
            $this->tool(
                'search_bank_transactions',
                'Search bank transactions',
                'Finds transactions across the imported bank statements by counterparty, IBAN, reference, '
                . 'description, date and amount. Use it to check whether an invoice was paid.',
                fn(array $args, User $user): array => $this->searchTransactions($args, $user),
                [
                    'search' => [
                        'type' => 'string',
                        'description' => 'Part of the counterparty name, IBAN, reference or description.',
                    ],
                    'iban' => $iban,
                    'direction' => [
                        'type' => 'string',
                        'enum' => ['credit', 'debit'],
                        'description' => 'credit = received, debit = paid; omit for both.',
                    ],
                    'min_amount' => ['type' => 'number', 'description' => 'Smallest amount.'],
                    'max_amount' => ['type' => 'number', 'description' => 'Largest amount.'],
                    'start' => $date('On or after'),
                    'end' => $date('On or before'),
                    'limit' => $limit,
                ],
            ),
            $this->tool(
                'import_bank_statement',
                'Import a bank statement',
                'Imports a bank statement from an ISO 20022 camt.053 XML file, as the import form of the '
                . 'application does. Pass the XML text in xml, or the file as base64 in xml_base64; a ZIP archive '
                . 'of statements (base64) imports each of its XML files and skips the ones already imported. '
                . 'A single statement already imported (same number) is refused. The dry run parses and checks the file and shows '
                . 'the statement and its transactions. Needs the editor role.',
                fn(array $args, User $user): array => $this->importStatement($args, $user),
                [
                    'xml' => ['type' => 'string', 'description' => 'Content of the camt.053 XML file.'],
                    'xml_base64' => [
                        'type' => 'string',
                        'description' => 'The XML file or a ZIP archive of XML files as base64, instead of xml.',
                    ],
                ],
                [],
                false,
            ),
            $this->tool(
                'search_expenses',
                'Search expenses',
                'Lists income and expenses (received and issued invoices and other records) with date, title, '
                . 'net total and total; a negative total is an expense. Also returns the sum.',
                fn(array $args, User $user): array => $this->searchExpenses($args, $user),
                [
                    'type' => ['type' => 'string', 'enum' => ['income', 'expenses'], 'description' => 'Omit for both.'],
                    'start' => $date('On or after'),
                    'end' => $date('On or before'),
                    'search' => ['type' => 'string', 'description' => 'Part of the title.'],
                    'limit' => $limit,
                ],
            ),
        ];
    }

    /**
     * A tool of the Expenses module.
     *
     * @param string $name Name.
     * @param string $title Title.
     * @param string $description Description.
     * @param callable $callback Logic, `(array $args, User $user)`.
     * @param array<string, array<string, mixed>> $properties Arguments.
     * @param array<int, string> $required Required arguments.
     * @param bool $readOnly Whether it never changes data.
     * @return \App\Mcp\Tool\ToolInterface
     */
    protected function tool(
        string $name,
        string $title,
        string $description,
        callable $callback,
        array $properties = [],
        array $required = [],
        bool $readOnly = true,
    ): ToolInterface {
        return new CallbackTool(
            $name,
            'Expenses.' . $name,
            $title,
            $description,
            $callback(...),
            $properties,
            $required,
            $readOnly,
        );
    }

    /**
     * Bank accounts with their last statement.
     *
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function listAccounts(User $user): array
    {
        /** @var \Expenses\Model\Table\BankStatementsTable $Statements */
        $Statements = $this->fetchTable('Expenses.BankStatements');
        $accounts = [];
        foreach ($Statements->ibanList((string)$user->company_id) as $iban) {
            /** @var \Expenses\Model\Entity\BankStatement|null $last */
            $last = $Statements->find()
                ->where(['BankStatements.owner_id' => $user->company_id, 'BankStatements.iban' => $iban])
                ->orderBy(['BankStatements.dat_issue' => 'DESC', 'BankStatements.no' => 'DESC'])
                ->first();
            $accounts[] = [
                'iban' => $iban,
                'statements' => $Statements->find()
                    ->where(['BankStatements.owner_id' => $user->company_id, 'BankStatements.iban' => $iban])
                    ->count(),
                'last_statement' => $last === null ? null : $this->statementSummary($last),
            ];
        }

        return ['accounts' => $accounts];
    }

    /**
     * Statements by filters.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function searchStatements(array $args, User $user): array
    {
        $query = $this->fetchTable('Expenses.BankStatements')->find()
            ->where(['BankStatements.owner_id' => $user->company_id])
            ->orderBy(['BankStatements.dat_issue' => 'DESC', 'BankStatements.no' => 'DESC'])
            ->limit($this->limit($args));
        if (!empty($args['iban'])) {
            $query->where(['BankStatements.iban' => $this->normalizeIban((string)$args['iban'])]);
        }
        if (!empty($args['search'])) {
            $search = '%' . trim((string)$args['search']) . '%';
            $query->where(['OR' => ['BankStatements.no LIKE' => $search, 'BankStatements.iban LIKE' => $search]]);
        }
        $start = $this->date($args, 'start');
        $end = $this->date($args, 'end');
        if (is_array($start) || is_array($end)) {
            return is_array($start) ? $start : (array)$end;
        }
        if ($start !== null) {
            $query->where(['BankStatements.dat_issue >=' => $start]);
        }
        if ($end !== null) {
            $query->where(['BankStatements.dat_issue <=' => $end]);
        }

        $statements = [];
        foreach ($query->all() as $statement) {
            /** @var \Expenses\Model\Entity\BankStatement $statement */
            $statements[] = $this->statementSummary($statement);
        }

        return ['statements' => $statements, 'count' => count($statements)];
    }

    /**
     * One statement with its entries.
     *
     * @param string $id Statement id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function getStatement(string $id, User $user): array
    {
        /** @var \Expenses\Model\Entity\BankStatement|null $statement */
        $statement = $this->fetchTable('Expenses.BankStatements')->find()
            ->where(['BankStatements.id' => $id])
            ->contain(['BankStatementEntries' => fn($q) => $q->orderBy(['BankStatementEntries.dat_issue' => 'ASC'])])
            ->first();
        if ($statement === null || !$user->can('view', $statement)) {
            return ['error' => 'Bank statement not found.'];
        }

        $entryIds = array_column($statement->bank_statement_entries ?? [], 'id');
        $booked = [];
        if ($entryIds !== []) {
            $booked = array_flip($this->fetchTable('Expenses.BookingOrderEntries')->find()
                ->select(['foreign_id'])
                ->where(['model' => 'BankStatementEntry', 'foreign_id IN' => $entryIds])
                ->disableHydration()
                ->all()
                ->extract('foreign_id')
                ->filter()
                ->toList());
        }

        $entries = [];
        foreach ($statement->bank_statement_entries ?? [] as $entry) {
            $entries[] = $this->entry($entry) + ['booked' => isset($booked[$entry->id])];
        }

        return $this->statementSummary($statement) + ['transactions' => $entries];
    }

    /**
     * Entries by filters.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function searchTransactions(array $args, User $user): array
    {
        $query = $this->fetchTable('Expenses.BankStatementEntries')->find()
            ->contain(['BankStatements' => fn($q) => $q->select(['id', 'no', 'iban', 'currency', 'owner_id'])])
            ->where(['BankStatements.owner_id' => $user->company_id])
            ->orderBy(['BankStatementEntries.dat_issue' => 'DESC'])
            ->limit($this->limit($args));
        if (!empty($args['iban'])) {
            $query->where(['BankStatements.iban' => $this->normalizeIban((string)$args['iban'])]);
        }
        if (!empty($args['search'])) {
            $search = '%' . trim((string)$args['search']) . '%';
            $compact = '%' . $this->normalizeIban((string)$args['search']) . '%';
            $query->where(['OR' => [
                'BankStatementEntries.client LIKE' => $search,
                'BankStatementEntries.descript LIKE' => $search,
                'BankStatementEntries.ref LIKE' => $search,
                'BankStatementEntries.no LIKE' => $search,
                'BankStatementEntries.iban LIKE' => $compact,
            ]]);
        }
        $direction = $args['direction'] ?? null;
        if ($direction !== null && !in_array($direction, ['credit', 'debit'], true)) {
            return ['error' => 'direction must be credit or debit.'];
        }
        // An entry has either a credit or a debit; the amount filter applies to the one it has.
        $amountFields = match ($direction) {
            'credit' => ['BankStatementEntries.credit'],
            'debit' => ['BankStatementEntries.debit'],
            default => ['BankStatementEntries.credit', 'BankStatementEntries.debit'],
        };
        if ($direction !== null) {
            $query->where([$amountFields[0] . ' >' => 0]);
        }
        $min = isset($args['min_amount']) && is_numeric($args['min_amount']) ? (float)$args['min_amount'] : null;
        $max = isset($args['max_amount']) && is_numeric($args['max_amount']) ? (float)$args['max_amount'] : null;
        if ($min !== null || $max !== null) {
            $or = [];
            foreach ($amountFields as $field) {
                $cond = [$field . ' >' => 0];
                if ($min !== null) {
                    $cond[$field . ' >='] = $min;
                }
                if ($max !== null) {
                    $cond[$field . ' <='] = $max;
                }
                $or[] = $cond;
            }
            $query->where(['OR' => $or]);
        }
        $start = $this->date($args, 'start');
        $end = $this->date($args, 'end');
        if (is_array($start) || is_array($end)) {
            return is_array($start) ? $start : (array)$end;
        }
        if ($start !== null) {
            $query->where(['BankStatementEntries.dat_issue >=' => $start]);
        }
        if ($end !== null) {
            $query->where(['BankStatementEntries.dat_issue <=' => $end]);
        }

        $rows = [];
        foreach ($query->all() as $entry) {
            /** @var \Expenses\Model\Entity\BankStatementEntry $entry */
            $rows[] = $this->entry($entry) + [
                'statement_id' => $entry->statement_id,
                'statement_no' => $entry->bank_statement->no ?? null,
                'account_iban' => $entry->bank_statement->iban ?? null,
                'currency' => $entry->bank_statement->currency ?? null,
            ];
        }

        return ['transactions' => $rows, 'count' => count($rows)];
    }

    /**
     * Import a camt.053 statement, as `BankStatementsController::import()` does.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function importStatement(array $args, User $user): array
    {
        $xml = isset($args['xml']) && is_string($args['xml']) && trim($args['xml']) !== '' ? $args['xml'] : null;
        if ($xml === null && !empty($args['xml_base64'])) {
            $decoded = base64_decode(preg_replace('/\s+/', '', (string)$args['xml_base64']) ?? '', true);
            if ($decoded === false || $decoded === '') {
                return ['error' => 'xml_base64 is not valid base64.'];
            }
            $xml = $decoded;
        }
        if ($xml === null) {
            return ['error' => 'Give the content of the camt.053 file in xml or xml_base64.'];
        }
        $isZip = BankStatementImport::isZip($xml);
        if (strlen($xml) > self::MAX_STATEMENT_BYTES * ($isZip ? 5 : 1)) {
            return ['error' => sprintf('The file is larger than %d MB.', $isZip ? 50 : 10)];
        }

        /** @var \Expenses\Model\Table\BankStatementsTable $Statements */
        $Statements = $this->fetchTable('Expenses.BankStatements');
        $statement = $Statements->newEmptyEntity();
        if (!$user->can('import', $statement)) {
            return ['error' => 'You may not import bank statements (editor role needed).'];
        }

        if ($isZip) {
            return $this->importArchive($xml, $user);
        }

        try {
            $parsed = (new BankStatementImport())->parse($xml);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            return ['error' => 'The file is not a readable camt.053 statement: ' . $e->getMessage()];
        }

        $existing = $Statements->find()
            ->select(['id', 'no', 'dat_issue'])
            ->where(['BankStatements.owner_id' => $user->company_id, 'BankStatements.no' => $parsed['statement']['no']])
            ->first();
        if ($existing !== null) {
            return [
                'error' => sprintf('Statement %s has already been imported.', $parsed['statement']['no']),
                'errors' => ['existing_id' => $existing->id, 'view_url' => $this->viewUrl((string)$existing->id)],
            ];
        }
        $knownAccount = in_array($parsed['statement']['iban'], $Statements->ibanList((string)$user->company_id), true);

        $statement = $Statements->patchEntity($statement, array_merge($parsed['statement'], [
            'owner_id' => $user->company_id,
            'user_id' => $user->id,
            'dat_import' => DateTime::now(),
            'bank_statement_entries' => $parsed['entries'],
        ]), ['associated' => ['BankStatementEntries']]);
        if (!$Statements->save($statement, ['associated' => ['BankStatementEntries']])) {
            $errors = $statement->getErrors();
            foreach ($statement->bank_statement_entries ?? [] as $i => $entry) {
                if ($entry->getErrors() !== []) {
                    $errors['transactions'][$i] = $entry->getErrors();
                }
            }

            return ['error' => 'The statement could not be saved.', 'errors' => $errors];
        }

        $entries = array_map(fn($entry): array => $this->entry($entry), $statement->bank_statement_entries ?? []);

        return $this->statementSummary($statement) + [
            'new_account' => !$knownAccount,
            'transactions' => array_slice($entries, 0, 100),
            'transactions_shown' => min(100, count($entries)),
        ];
    }

    /**
     * Import the camt.053 statements of a ZIP archive; ones already imported are skipped.
     *
     * @param string $zip ZIP content.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function importArchive(string $zip, User $user): array
    {
        $importer = new BankStatementImport();
        try {
            $files = $importer->xmlFiles($zip);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
        $result = $importer->importFiles($files, (string)$user->company_id, (string)$user->id);

        return [
            'files' => count($files),
            'imported' => array_map(fn($statement): array => $this->statementSummary($statement), $result['imported']),
            'skipped' => array_map(fn(array $skip): array => $skip + [
                'view_url' => $this->viewUrl($skip['id']),
            ], $result['skipped']),
            'errors' => $result['errors'],
        ];
    }

    /**
     * Expenses by filters.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function searchExpenses(array $args, User $user): array
    {
        $query = $this->fetchTable('Expenses.Expenses')->find()
            ->where(['Expenses.owner_id' => $user->company_id])
            ->orderBy(['Expenses.dat_happened' => 'DESC']);
        $type = $args['type'] ?? null;
        if ($type === 'income') {
            $query->where(['Expenses.total >=' => 0]);
        } elseif ($type === 'expenses') {
            $query->where(['Expenses.total <' => 0]);
        } elseif ($type !== null) {
            return ['error' => 'type must be income or expenses.'];
        }
        if (!empty($args['search'])) {
            $query->where(['Expenses.title LIKE' => '%' . trim((string)$args['search']) . '%']);
        }
        $start = $this->date($args, 'start');
        $end = $this->date($args, 'end');
        if (is_array($start) || is_array($end)) {
            return is_array($start) ? $start : (array)$end;
        }
        if ($start !== null) {
            $query->where(['Expenses.dat_happened >=' => $start]);
        }
        if ($end !== null) {
            $query->where(['Expenses.dat_happened <=' => $end]);
        }

        $sum = (clone $query)->select([
            'net_total' => $query->func()->sum('Expenses.net_total'),
            'total' => $query->func()->sum('Expenses.total'),
            'count' => $query->func()->count('*'),
        ])->orderBy([], true)->disableHydration()->first();

        $rows = [];
        foreach ($query->limit($this->limit($args))->all() as $expense) {
            /** @var \Expenses\Model\Entity\Expense $expense */
            $rows[] = [
                'id' => $expense->id,
                'date' => $expense->dat_happened?->format('Y-m-d'),
                'title' => $expense->title,
                'net_total' => $expense->net_total,
                'total' => $expense->total,
                'source' => $expense->model,
                'source_id' => $expense->foreign_id,
            ];
        }

        return [
            'expenses' => $rows,
            'shown' => count($rows),
            'count' => (int)($sum['count'] ?? 0),
            'sum_net_total' => round((float)($sum['net_total'] ?? 0), 2),
            'sum_total' => round((float)($sum['total'] ?? 0), 2),
        ];
    }

    /**
     * Summary of a statement.
     *
     * @param \Expenses\Model\Entity\BankStatement $statement Statement.
     * @return array<string, mixed>
     */
    protected function statementSummary(BankStatement $statement): array
    {
        return [
            'id' => $statement->id,
            'no' => $statement->no,
            'seq_no' => $statement->seq_no,
            'iban' => $statement->iban,
            'date' => $statement->dat_issue?->format('Y-m-d'),
            'currency' => $statement->currency,
            'opening_balance' => $statement->balance,
            'total_credit' => $statement->total_credit,
            'total_debit' => $statement->total_debit,
            'count_credit' => $statement->count_credit,
            'count_debit' => $statement->count_debit,
            'view_url' => $statement->id ? $this->viewUrl((string)$statement->id) : null,
        ];
    }

    /**
     * One entry.
     *
     * @param \Expenses\Model\Entity\BankStatementEntry $entry Entry.
     * @return array<string, mixed>
     */
    protected function entry(mixed $entry): array
    {
        return [
            'id' => $entry->id,
            'date' => $entry->dat_issue instanceof Date ? $entry->dat_issue->format('Y-m-d') : $entry->dat_issue,
            'counterparty' => $entry->client,
            'iban' => $entry->iban,
            'reference' => $entry->ref,
            'description' => $entry->descript,
            'purpose' => $entry->purpose,
            'credit' => $entry->credit,
            'debit' => $entry->debit,
            'bank_ref' => $entry->no,
        ];
    }

    /**
     * Link to the statement in the web application.
     *
     * @param string $id Statement id.
     * @return string|null Null when the routes are not loaded.
     */
    protected function viewUrl(string $id): ?string
    {
        try {
            return Router::url(
                ['plugin' => 'Expenses', 'controller' => 'BankStatements', 'action' => 'view', $id],
                true,
            );
        } catch (MissingRouteException) {
            return null;
        }
    }

    /**
     * Limit of a list.
     *
     * @param array<string, mixed> $args Arguments.
     * @return int
     */
    protected function limit(array $args): int
    {
        $limit = isset($args['limit']) && is_numeric($args['limit']) ? (int)$args['limit'] : 50;

        return max(1, min(self::MAX_LIMIT, $limit));
    }

    /**
     * A date argument: null when absent, an error array when malformed.
     *
     * @param array<string, mixed> $args Arguments.
     * @param string $name Argument.
     * @return \Cake\I18n\Date|array<string, string>|null
     */
    protected function date(array $args, string $name): Date|array|null
    {
        $value = $args[$name] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return ['error' => sprintf('%s must be a date YYYY-MM-DD.', $name)];
        }

        return Date::parse($value);
    }

    /**
     * An IBAN without spaces, upper case.
     *
     * @param string $iban IBAN as typed.
     * @return string
     */
    protected function normalizeIban(string $iban): string
    {
        return strtoupper(preg_replace('/\s+/', '', $iban) ?? $iban);
    }
}
