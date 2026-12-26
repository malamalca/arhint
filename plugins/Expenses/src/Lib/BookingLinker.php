<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\Collection\CollectionInterface;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Service\BookingRuleMatcher;

/**
 * Encapsulates cross-model logic for the BookingOrders/links action:
 * model resolution, ownership checks, entity display info, and
 * display-entry row building (prefill or propose from rule).
 */
class BookingLinker
{
    /**
     * Where the rows of the last buildDisplayEntries() call came from: type is existing (saved entries),
     * rule (a booking rule, given in rule), invoice (built-in invoice proposal) or empty (one empty row).
     *
     * @var array{type: string, rule: \Expenses\Model\Entity\BookingRule|null}
     */
    public array $proposalSource = ['type' => 'empty', 'rule' => null];

    /**
     * Whitelisted source models and their ORM table alias + contains.
     *
     * @var array<string, array{0: string, 1: array<string>}>
     */
    private const SUPPORTED_MODELS = [
        'BankStatementEntry' => ['Expenses.BankStatementEntries', ['BankStatements']],
        'Invoice' => [
            'Documents.Invoices',
            ['DocumentsCounters', 'InvoicesTaxes', 'InvoicesItems', 'Issuers', 'Receivers'],
        ],
        'TravelOrder' => ['Documents.TravelOrders', []],
    ];

    /**
     * Returns true when the given model name is on the whitelist.
     *
     * @param string $model Model class name.
     * @return bool
     */
    public function isSupportedModel(string $model): bool
    {
        return isset(self::SUPPORTED_MODELS[$model]);
    }

    /**
     * Returns [ORM Table instance, contain array] for a whitelisted model name,
     * or [null, []] when the model is unknown / not allowed.
     *
     * @param string $model Model class name from the request query param.
     * @return array{0: \Cake\ORM\Table|null, 1: array<string>}
     */
    public function resolveSourceTable(string $model): array
    {
        if (!isset(self::SUPPORTED_MODELS[$model])) {
            return [null, []];
        }
        [$tableAlias, $contain] = self::SUPPORTED_MODELS[$model];

        return [TableRegistry::getTableLocator()->get($tableAlias), $contain];
    }

    /**
     * Verifies the entity belongs to the current company.
     * Throws ForbiddenException when the check fails.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @param string $ownerId Current company id.
     * @return void
     * @throws \Cake\Http\Exception\ForbiddenException
     */
    public function assertOwnership(EntityInterface $entity, string $model, string $ownerId): void
    {
        $entityOwnerId = match ($model) {
            'BankStatementEntry' => $entity->bank_statement->owner_id ?? null,
            default => $entity->get('owner_id') ?? null,
        };
        if ($entityOwnerId !== null && $entityOwnerId !== $ownerId) {
            throw new ForbiddenException();
        }
    }

    /**
     * Returns a human-readable name for the entity.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @return string
     */
    public static function entityName(EntityInterface $entity, string $model): string
    {
        return match ($model) {
            'BankStatementEntry' => __d('expenses', 'Bank Statement Entry #{0}', (string)$entity->get('no')),
            'Invoice' => __d('expenses', 'Invoice #{0}', (string)$entity->get('no')),
            'TravelOrder' => __d('expenses', 'Travel Order #{0}', (string)$entity->get('no')),
            default => (string)$entity->get('id'),
        };
    }

    /**
     * Builds a label→value display array for the source entity info panel.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @return array<string, string>
     */
    public function entityInfo(EntityInterface $entity, string $model): array
    {
        return match ($model) {
            'BankStatementEntry' => [
                __d('expenses', 'Date') => h((string)$entity->get('dat_issue')),
                __d('expenses', 'Ref#') => h((string)$entity->get('no')),
                __d('expenses', 'Client') => h((string)$entity->get('client')),
                __d('expenses', 'Description') => h((string)$entity->get('descript')),
                __d('expenses', 'Debit') => (string)$entity->get('debit'),
                __d('expenses', 'Credit') => (string)$entity->get('credit'),
            ],
            'Invoice' => [
                __d('expenses', 'No') => h((string)$entity->get('no')),
                __d('expenses', 'Kind') => InvoiceBooking::isReceived($entity)
                    ? __d('expenses', 'Received invoice') : __d('expenses', 'Issued invoice'),
                __d('expenses', 'Date') => h((string)$entity->get('dat_issue')),
                __d('expenses', 'Client') => h((string)(InvoiceBooking::counterparty($entity)?->get('title') ?? '')),
                __d('expenses', 'Title') => h((string)($entity->get('title') ?? '')),
                __d('expenses', 'Net total') => number_format((float)$entity->get('net_total'), 2, ',', '.'),
                __d('expenses', 'Total') => number_format((float)$entity->get('total'), 2, ',', '.'),
            ],
            'TravelOrder' => [
                __d('expenses', 'No') => h((string)$entity->get('no')),
                __d('expenses', 'Date') => h((string)$entity->get('dat_issue')),
                __d('expenses', 'Title') => h((string)($entity->get('title') ?? '')),
            ],
            default => ['ID' => h((string)$entity->get('id'))],
        };
    }

    /**
     * Returns the description string to stamp on every booking entry row.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @return string
     */
    public function entityDescript(EntityInterface $entity, string $model): string
    {
        $descript = match ($model) {
            'Invoice' => trim(sprintf(
                '%s %s %s',
                (string)$entity->get('no'),
                (string)(InvoiceBooking::counterparty($entity)?->get('title') ?? ''),
                (string)($entity->get('title') ?? ''),
            )),
            default => (string)($entity->get('descript') ?? ''),
        };

        return mb_substr($descript, 0, 255);
    }

    /**
     * Returns the partner to preselect for the entity, when one can be derived.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @return \Cake\Datasource\EntityInterface|null
     */
    public function defaultPartner(EntityInterface $entity, string $model): ?EntityInterface
    {
        if ($model === 'Invoice') {
            return InvoiceBooking::partner($entity);
        }
        if ($model === 'BankStatementEntry') {
            return $this->partnerByIban((string)$entity->get('iban'));
        }

        return null;
    }

    /**
     * Partner whose contact has the bank account with the given IBAN.
     *
     * @param string $iban IBAN.
     * @return \Cake\Datasource\EntityInterface|null
     */
    public function partnerByIban(string $iban): ?EntityInterface
    {
        $iban = strtoupper((string)preg_replace('/\s+/', '', $iban));
        if ($iban === '') {
            return null;
        }
        $contactIds = TableRegistry::getTableLocator()->get('Crm.ContactsAccounts')->find()
            ->select(['contact_id'])
            ->where(['iban IN' => [$iban, trim(chunk_split($iban, 4, ' '))]])
            ->all()
            ->extract('contact_id')
            ->toList();
        if (empty($contactIds)) {
            return null;
        }

        return TableRegistry::getTableLocator()->get('Expenses.Partners')->find()
            ->contain(['Contacts'])
            ->where(['Partners.contact_id IN' => $contactIds])
            ->first();
    }

    /**
     * Document number and due date to put on the entries of the source: the number and due date
     * of an invoice; for a bank transaction the open document of the partner that its reference
     * or description names, or the only open document with the same amount.
     *
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @param string $ownerId Company id.
     * @param \Cake\Datasource\EntityInterface|null $partner Partner of the entries.
     * @return array{doc_no: string|null, date_due: \Cake\I18n\Date|null}
     */
    public function defaultDocument(
        EntityInterface $entity,
        string $model,
        string $ownerId,
        ?EntityInterface $partner,
    ): array {
        if ($model === 'Invoice') {
            $due = $entity->get('dat_expire');

            return [
                'doc_no' => $entity->get('no') ? (string)$entity->get('no') : null,
                'date_due' => $due instanceof Date ? $due : null,
            ];
        }
        if ($model !== 'BankStatementEntry' || $partner === null) {
            return ['doc_no' => null, 'date_due' => null];
        }

        $normalize = fn(string $text): string => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $text));
        $text = $normalize($entity->get('ref') . ' ' . $entity->get('descript'));
        $amount = round((float)$entity->get('credit') - (float)$entity->get('debit'), 2);

        $byAmount = [];
        $groups = (new Ledger($ownerId))->openItems(null, Date::today(), (string)$partner->get('id'));
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                if ($item['doc_no'] === null) {
                    continue;
                }
                $docNo = $normalize($item['doc_no']);
                if ($docNo !== '' && strlen($docNo) >= 3 && str_contains($text, $docNo)) {
                    return ['doc_no' => $item['doc_no'], 'date_due' => null];
                }
                // Money received closes a debit (receivable), money paid a credit (payable).
                if (abs(abs($item['open']) - abs($amount)) < 0.005 && ($item['open'] > 0) === ($amount > 0)) {
                    $byAmount[] = $item['doc_no'];
                }
            }
        }

        return ['doc_no' => count($byAmount) === 1 ? $byAmount[0] : null, 'date_due' => null];
    }

    /**
     * Builds the editable form-row data for the booking entries form.
     *
     * Tries in order:
     * 1. Prefill from existing draft entries (when present and not locked).
     * 2. Propose entries from the first matching BookingRule.
     * 3. Fall back to a single empty row.
     *
     * Returns an empty array when all existing entries are already in a
     * locked/posted order (caller should not show the edit form).
     *
     * @param \Cake\Collection\CollectionInterface<array-key, \Cake\Datasource\EntityInterface> $existing Existing entries.
     * @param bool $hasLocked Whether any existing entry belongs to a locked/posted order.
     * @param \Cake\Datasource\EntityInterface $entity Source entity.
     * @param string $model Model name.
     * @param string $ownerId Current company id.
     * @return array<int, \Cake\Datasource\EntityInterface|array<string, mixed>>
     */
    public function buildDisplayEntries(
        CollectionInterface $existing,
        bool $hasLocked,
        EntityInterface $entity,
        string $model,
        string $ownerId,
        int $nextNo = 1,
    ): array {
        // Prefill from existing entries (draft or locked).
        if (!$existing->isEmpty()) {
            $this->proposalSource = ['type' => 'existing', 'rule' => null];

            return $existing->map(fn($e) => [
                'id' => (string)$e->id,
                'no' => (int)$e->no,
                'account_id' => (string)$e->account_id,
                'account_label' => $e->account ? (string)$e->account : '',
                'debit' => (string)$e->debit,
                'credit' => (string)$e->credit,
            ])->toList();
        }

        // Without a selected booking order ($nextNo 0) new rows are numbered from 1; the form
        // renumbers them from the order's next free position once an order is chosen.
        $nextNo = max(1, $nextNo);

        if ($model === 'Invoice') {
            InvoiceBooking::applyAmounts($entity);
        }

        // Propose from a matching BookingRule.
        $matcher = new BookingRuleMatcher();
        $rule = $matcher->findMatchingRule($entity, $model, $ownerId);
        if ($rule) {
            $proposed = $matcher->buildProposedEntries($rule, $entity);
            if (!empty($proposed)) {
                $this->proposalSource = ['type' => 'rule', 'rule' => $rule];
                $accountIds = array_unique(array_column($proposed, 'account_id'));
                /** @var \Expenses\Model\Table\AccountsTable $acctTable */
                $acctTable = TableRegistry::getTableLocator()->get('Expenses.Accounts');
                $accounts = $acctTable->find()
                    ->where(['id IN' => $accountIds])
                    ->all()
                    ->indexBy('id')
                    ->toArray();

                $result = [];
                $position = $nextNo;
                foreach ($proposed as $pe) {
                    $result[] = [
                        'id' => null,
                        'no' => $position++,
                        'account_id' => (string)$pe['account_id'],
                        'account_label' => isset($accounts[$pe['account_id']])
                            ? (string)$accounts[$pe['account_id']] : '',
                        'debit' => $pe['debit'],
                        'credit' => $pe['credit'],
                    ];
                }

                return $result;
            }
        }

        // Invoices: debit/credit by VAT rate and counterparty.
        if ($model === 'Invoice') {
            $proposed = InvoiceBooking::propose($entity);
            $accountIds = array_filter(array_column($proposed, 'account_id'));
            $accounts = empty($accountIds) ? [] : TableRegistry::getTableLocator()->get('Expenses.Accounts')
                ->find()
                ->where(['id IN' => $accountIds])
                ->all()
                ->indexBy('id')
                ->toArray();

            $this->proposalSource = ['type' => 'invoice', 'rule' => null];
            $result = [];
            $position = $nextNo;
            foreach ($proposed as $pe) {
                $result[] = [
                    'id' => null,
                    'no' => $position++,
                    'account_id' => (string)$pe['account_id'],
                    'account_label' => $pe['account_id'] !== null && isset($accounts[$pe['account_id']])
                        ? (string)$accounts[$pe['account_id']] : '',
                    'debit' => number_format($pe['debit'], 2, '.', ''),
                    'credit' => number_format($pe['credit'], 2, '.', ''),
                ];
            }

            return $result;
        }

        // Default: one empty row.
        $this->proposalSource = ['type' => 'empty', 'rule' => null];

        return [[
            'id' => null,
            'no' => $nextNo,
            'account_id' => '',
            'account_label' => '',
            'debit' => '0.00',
            'credit' => '0.00',
        ]];
    }
}
