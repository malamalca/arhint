<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use RuntimeException;

/**
 * Monthly payroll booking from the totals of the REK-1 form.
 *
 * Amounts are entered as calculated by the payroll (REK-1); nothing is computed from rates,
 * because contribution rates and caps change. The net pay is the balancing amount:
 *
 *   debit  470 gross pay, 471 wage compensations, 472 holiday allowance and other benefits,
 *          473 reimbursements (meals, commuting), 4740 employer pension contributions,
 *          4741 other employer contributions
 *   credit 251 employee contributions, 252 income tax withheld, 269 other deductions,
 *          262 employer contributions, 253 reimbursements, 250 net pay
 */
class Payroll
{
    /**
     * Booking order kind of a payroll order.
     */
    public const KIND_PAYROLL = 'payroll';

    /**
     * Input fields: debit account and/or credit account.
     *
     * @var array<string, array{debit: string|null, credit: string|null}>
     */
    public const FIELDS = [
        'gross' => ['debit' => '470', 'credit' => null],
        'compensations' => ['debit' => '471', 'credit' => null],
        'benefits' => ['debit' => '472', 'credit' => null],
        'reimbursements' => ['debit' => '473', 'credit' => '253'],
        'employee_contributions' => ['debit' => null, 'credit' => '251'],
        'income_tax' => ['debit' => null, 'credit' => '252'],
        'other_deductions' => ['debit' => null, 'credit' => '269'],
        'employer_pension' => ['debit' => '4740', 'credit' => '262'],
        'employer_contributions' => ['debit' => '4741', 'credit' => '262'],
    ];

    /**
     * Account of the net pay.
     */
    public const NET_ACCOUNT = '250';

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     * @param string $userId Current user id.
     */
    public function __construct(private string $ownerId, private string $userId)
    {
    }

    /**
     * Net pay: taxable pay minus employee contributions, income tax and other deductions.
     *
     * @param array<string, float> $amounts Amounts by field.
     * @return float
     */
    public static function net(array $amounts): float
    {
        return round(
            ($amounts['gross'] ?? 0) + ($amounts['compensations'] ?? 0) + ($amounts['benefits'] ?? 0)
            - ($amounts['employee_contributions'] ?? 0) - ($amounts['income_tax'] ?? 0)
            - ($amounts['other_deductions'] ?? 0),
            2,
        );
    }

    /**
     * Booking lines for the amounts.
     *
     * @param array<string, float> $amounts Amounts by field.
     * @return array<array{code: string, debit: float, credit: float}>
     */
    public static function lines(array $amounts): array
    {
        $lines = [];
        $credits = [];
        foreach (self::FIELDS as $field => $accounts) {
            $amount = round((float)($amounts[$field] ?? 0), 2);
            if ($amount === 0.0) {
                continue;
            }
            if ($accounts['debit'] !== null) {
                $lines[] = ['code' => $accounts['debit'], 'debit' => $amount, 'credit' => 0.0];
            }
            if ($accounts['credit'] !== null) {
                $credits[] = ['code' => $accounts['credit'], 'debit' => 0.0, 'credit' => $amount];
            }
        }
        $credits[] = ['code' => self::NET_ACCOUNT, 'debit' => 0.0, 'credit' => self::net($amounts)];

        return array_merge($lines, $credits);
    }

    /**
     * Creates a draft payroll booking order.
     *
     * @param \Cake\I18n\Date $date Booking date.
     * @param string $title Title, e.g. "Plača 11/2026".
     * @param array<string, float> $amounts Amounts by field.
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When amounts are invalid or accounts are missing.
     */
    public function create(Date $date, string $title, array $amounts): BookingOrder
    {
        foreach ($amounts as $amount) {
            if ($amount < 0) {
                throw new RuntimeException(__d('expenses', 'Amounts must not be negative.'));
            }
        }
        if (($amounts['gross'] ?? 0) + ($amounts['compensations'] ?? 0) + ($amounts['benefits'] ?? 0) <= 0) {
            throw new RuntimeException(__d('expenses', 'Enter the gross pay.'));
        }
        if (self::net($amounts) <= 0) {
            throw new RuntimeException(__d('expenses', 'The net pay must be positive.'));
        }

        $lines = self::lines($amounts);
        $Accounts = TableRegistry::getTableLocator()->get('Expenses.Accounts');
        $accountIds = $Accounts->find()
            ->select(['id', 'code'])
            ->where(['code IN' => array_unique(array_column($lines, 'code'))])
            ->all()
            ->combine('code', 'id')
            ->toArray();
        foreach ($lines as $line) {
            if (!isset($accountIds[$line['code']])) {
                throw new RuntimeException(__d(
                    'expenses',
                    'Account {0} is missing in the chart of accounts.',
                    $line['code'],
                ));
            }
        }

        /** @var \Expenses\Model\Table\BookingOrdersTable $BookingOrders */
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');

        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $BookingOrders->getConnection()->transactional(
            function () use ($BookingOrders, $date, $title, $lines, $accountIds) {
                $order = $BookingOrders->newEntity([
                    'owner_id' => $this->ownerId,
                    'opener_id' => $this->userId,
                    'title' => $title,
                    'date_created' => $date,
                    'status' => BookingOrder::STATUS_DRAFT,
                ]);
                $order->kind = self::KIND_PAYROLL;
                $BookingOrders->saveOrFail($order);

                $entries = [];
                foreach ($lines as $i => $line) {
                    $entries[] = $BookingOrders->BookingOrderEntries->newEntity([
                        'booking_order_id' => $order->id,
                        'account_id' => $accountIds[$line['code']],
                        'no' => $i + 1,
                        'descript' => $title,
                        'debit' => number_format($line['debit'], 2, '.', ''),
                        'credit' => number_format($line['credit'], 2, '.', ''),
                    ]);
                }
                $BookingOrders->BookingOrderEntries->saveManyOrFail($entries);

                return $order;
            },
        );

        return $order;
    }

    /**
     * Amounts of the latest payroll order, to prefill the next month.
     *
     * @return array<string, float>
     */
    public function lastAmounts(): array
    {
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $last = $BookingOrders->find()
            ->contain(['BookingOrderEntries' => ['Accounts']])
            ->where(['BookingOrders.owner_id' => $this->ownerId, 'BookingOrders.kind' => self::KIND_PAYROLL])
            ->orderBy(['BookingOrders.date_created' => 'DESC', 'BookingOrders.created' => 'DESC'])
            ->first();
        if ($last === null) {
            return [];
        }

        $byCode = [];
        foreach ($last->get('booking_order_entries') as $entry) {
            $code = (string)($entry->account->code ?? '');
            $byCode[$code]['debit'] = ($byCode[$code]['debit'] ?? 0.0) + (float)$entry->debit;
            $byCode[$code]['credit'] = ($byCode[$code]['credit'] ?? 0.0) + (float)$entry->credit;
        }

        $sum = fn(string $code, string $side): float => array_key_exists($code, $byCode)
            ? round((float)$byCode[$code][$side], 2)
            : 0.0;

        $amounts = [];
        foreach (self::FIELDS as $field => $accounts) {
            $amounts[$field] = $accounts['debit'] !== null
                ? $sum($accounts['debit'], 'debit')
                : $sum((string)$accounts['credit'], 'credit');
        }

        return $amounts;
    }
}
