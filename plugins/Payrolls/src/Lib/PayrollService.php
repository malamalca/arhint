<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\Database\Exception\QueryException;
use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use DateTimeImmutable;
use DateTimeZone;
use Expenses\Lib\Payroll as PayrollBooking;
use Expenses\Model\Entity\BookingOrder;
use IntlDateFormatter;
use Payrolls\Model\Entity\PayrollEmployee;
use Payrolls\Model\Entity\PayrollRun;
use Payrolls\Model\Entity\PayrollSlip;
use Payrolls\Model\Table\PayrollRunsTable;
use RuntimeException;

/**
 * Payroll runs of a company: creating a month, recalculating slips and booking the totals.
 */
class PayrollService
{
    /**
     * @var \Payrolls\Model\Table\PayrollRunsTable
     */
    private PayrollRunsTable $Runs;

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     * @param string $userId Current user id.
     */
    public function __construct(private string $ownerId, private string $userId)
    {
        /** @var \Payrolls\Model\Table\PayrollRunsTable $runs */
        $runs = TableRegistry::getTableLocator()->get('Payrolls.PayrollRuns');
        $this->Runs = $runs;
    }

    /**
     * Run of the company with slips and employees.
     *
     * @param string $id Run id.
     * @return \Payrolls\Model\Entity\PayrollRun
     * @throws \Cake\Datasource\Exception\RecordNotFoundException
     */
    public function get(string $id): PayrollRun
    {
        /** @var \Payrolls\Model\Entity\PayrollRun $run */
        $run = $this->Runs->find()
            ->where(['PayrollRuns.id' => $id, 'PayrollRuns.owner_id' => $this->ownerId])
            ->contain(['PayrollSlips' => function ($q) {
                return $q->contain(['Employees'])->orderBy(['Employees.name' => 'ASC']);
            }])
            ->firstOrFail();

        return $run;
    }

    /**
     * Creates the payroll of a month with a slip for every employee employed in it, prefilled with
     * the hours of the month (proportional to working time and to the days of employment).
     *
     * @param \Cake\I18n\Date $period Any day of the month.
     * @param \Cake\I18n\Date $paymentDate Payment date.
     * @param string|null $title Title; default "Plača MM/YYYY" or "Zimski regres MESEC YYYY".
     * @param string $kind PayrollRun::KIND_SALARY or KIND_OTHER (winter allowance, performance bonus).
     * @return \Payrolls\Model\Entity\PayrollRun
     * @throws \RuntimeException When the month already has a payroll or no employees.
     */
    public function create(
        Date $period,
        Date $paymentDate,
        ?string $title = null,
        string $kind = PayrollRun::KIND_SALARY,
    ): PayrollRun {
        if (!array_key_exists($kind, PayrollRun::kindLabels())) {
            throw new RuntimeException(__d('payrolls', 'Unknown payroll kind.'));
        }
        $start = $period->startOfMonth();
        $end = $period->endOfMonth();
        $rates = Rates::on($paymentDate);

        if ($this->Runs->exists(['owner_id' => $this->ownerId, 'period' => $start, 'kind' => $kind])) {
            throw new RuntimeException(__d('payrolls', 'The payroll of {0} already exists.', $start->format('m/Y')));
        }

        $other = $kind === PayrollRun::KIND_OTHER;
        $first = $other ? $start->startOfYear() : $start;
        $last = $other ? min($start->endOfYear(), $paymentDate) : $end;
        $query = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees')->find()
            ->where([
                'owner_id' => $this->ownerId,
                'OR' => [['date_start IS' => null], ['date_start <=' => $last]],
            ])
            ->andWhere(['OR' => [['date_end IS' => null], ['date_end >=' => $first]]]);
        if ($other) {
            // A former employee with a known end date can still be entitled for this year.
            $query->andWhere(['OR' => [['active' => true], ['date_end IS NOT' => null]]]);
        } else {
            $query->andWhere(['active' => true]);
        }
        $employees = $query->orderBy(['name' => 'ASC'])->all();
        if ($employees->isEmpty()) {
            throw new RuntimeException(__d('payrolls', 'There are no active employees in {0}.', $start->format('m/Y')));
        }

        $month = WorkCalendar::month($start);
        $hoursPerDay = (float)$rates['hours_per_day'];

        $run = $this->Runs->patchEntity($this->Runs->newEmptyEntity(), [
            'title' => $title ?: ($kind === PayrollRun::KIND_OTHER
                ? __d('payrolls', 'Winter allowance {0}', self::monthName($start))
                : __d('payrolls', 'Payroll {0}', $start->format('m/Y'))),
            'payment_date' => $paymentDate,
            // the payment reference usually stays the same: take it from the last run
            'payment_reference' => $this->Runs->find()
                ->select(['payment_reference'])
                ->where(['owner_id' => $this->ownerId, 'payment_reference IS NOT' => null])
                ->orderBy(['period' => 'DESC', 'created' => 'DESC'])
                ->first()?->get('payment_reference'),
        ]);
        $run->owner_id = $this->ownerId;
        $run->kind = $kind;
        $run->period = $start;
        $run->fund_hours = $month['weekdays'] * $hoursPerDay;
        $run->holiday_hours = $month['holidays'] * $hoursPerDay;
        $run->status = PayrollRun::STATUS_DRAFT;

        $save = function () use ($run, $employees, $start, $end, $hoursPerDay) {
            $this->Runs->saveOrFail($run);
            $history = new OtherIncomeHistory($this->Runs, $run);
            $slips = [];
            foreach ($employees as $employee) {
                /** @var \Payrolls\Model\Entity\PayrollEmployee $employee */
                $from = $employee->date_start !== null && $employee->date_start > $start
                    ? $employee->date_start
                    : $start;
                $to = $employee->date_end !== null && $employee->date_end < $end ? $employee->date_end : $end;
                $days = WorkCalendar::range($from, $to);
                $factor = (float)$employee->weekly_hours / 40;

                $slip = $this->Runs->PayrollSlips->newEntity($run->isOther()
                    ? ['winter_allowance' => max(0.0, round(
                        $this->winterStatutory($run, $employee) - $history->forEmployee($employee->id)['used_winter'],
                        2,
                    ))]
                    : [
                        'sick_pct' => 80,
                        'hours_worked' => round($days['working'] * $hoursPerDay * $factor, 2),
                        'hours_holiday' => round($days['holidays'] * $hoursPerDay * $factor, 2),
                        'meal_days' => $days['working'],
                        'commute_days' => $days['working'],
                    ]);
                $slip->payroll_run_id = $run->id;
                $slip->employee_id = $employee->id;
                $slip->employee = $employee;
                $this->calculate($run, $slip, $history);
                $slips[] = $slip;
            }
            $this->Runs->PayrollSlips->saveManyOrFail($slips);
            $run->payroll_slips = $slips;

            return $run;
        };

        try {
            return $this->Runs->getConnection()->transactional($save);
        } catch (QueryException $e) {
            if (!$this->Runs->exists(['owner_id' => $this->ownerId, 'period' => $start, 'kind' => $kind])) {
                throw $e;
            }

            throw new RuntimeException(__d('payrolls', 'The payroll of {0} already exists.', $start->format('m/Y')));
        }
    }

    /**
     * Re-read after acquiring the lock. Other-income bookings share annual limits, so
     * serialize those transitions for this company before reading any payment history.
     */
    private function locked(PayrollRun $run): PayrollRun
    {
        $scope = $run->isOther() ? ['kind' => PayrollRun::KIND_OTHER] : ['id' => $run->id];
        $this->Runs->find()->select(['id'])
            ->where(['owner_id' => $this->ownerId] + $scope)
            ->orderBy(['id' => 'ASC'])->epilog('FOR UPDATE')->all();

        return $this->get($run->id);
    }

    /**
     * @param array<string, mixed> $data Editable header fields from the form or MCP.
     */
    public function updateRun(PayrollRun $run, array $data): PayrollRun
    {
        return $this->Runs->getConnection()->transactional(function () use ($run, $data) {
            $current = $this->locked($run);
            $this->assertEditable($current);
            if (isset($data['kind']) && $data['kind'] !== $current->kind) {
                throw new RuntimeException(__d('payrolls', 'The payroll kind cannot be changed.'));
            }
            $fields = ['title', 'payment_reference', 'payment_date', 'fund_hours', 'holiday_hours'];
            $this->Runs->patchEntity($current, array_intersect_key($data, array_flip($fields)), [
                'fields' => $fields,
            ]);
            if ((float)$current->holiday_hours > (float)$current->fund_hours) {
                $current->setError('holiday_hours', __d('payrolls', 'Holiday hours exceed the monthly fund.'));
            }
            if ($current->hasErrors()) {
                return $current;
            }
            $recalculate = $current->isDirty('payment_date') || $current->isDirty('fund_hours')
                || $current->isDirty('holiday_hours');
            $this->Runs->saveOrFail($current);
            if ($recalculate) {
                $this->calculateAll($current);
            }

            return $current;
        });
    }

    /**
     * Delete a draft together with its slips while holding the run lock.
     */
    public function delete(PayrollRun $run): void
    {
        $this->Runs->getConnection()->transactional(function () use ($run): void {
            $current = $this->locked($run);
            $this->assertEditable($current);
            $this->Runs->deleteOrFail($current);
        });
    }

    /**
     * Confirm an actual payment separately from creating a draft booking in Expenses.
     */
    public function confirmPayment(PayrollRun $run): void
    {
        $this->Runs->getConnection()->transactional(function () use ($run): void {
            $current = $this->locked($run);
            if (!$current->isOther() || $current->isEditable() || $current->payment_date > Date::today()) {
                throw new RuntimeException(__d('payrolls', 'Only booked payments due by today can be confirmed.'));
            }
            if ($current->paid) {
                return;
            }
            $this->assertReady($current);
            $current->paid = true;
            $this->Runs->saveOrFail($current);
        });
    }

    /**
     * @param array<string, mixed> $data Payslip inputs.
     */
    public function updateSlip(PayrollRun $run, string $slipId, array $data): PayrollSlip
    {
        return $this->Runs->getConnection()->transactional(function () use ($run, $slipId, $data) {
            $current = $this->locked($run);
            $this->assertEditable($current);
            $slip = collection($current->payroll_slips)->firstMatch(['id' => $slipId]);
            if (!$slip instanceof PayrollSlip) {
                throw new RuntimeException(__d('payrolls', 'The payslip does not belong to this payroll.'));
            }
            $fields = $current->isOther() ? PayrollSlip::OTHER_INPUTS : PayrollSlip::INPUTS;
            $inputs = array_intersect_key($data, array_flip($fields));
            $slip = $this->Runs->PayrollSlips->patchEntity($slip, $inputs);
            if (!$slip->hasErrors()) {
                $this->calculate($current, $slip, new OtherIncomeHistory($this->Runs, $current));
                if (!$this->Runs->PayrollSlips->save($slip)) {
                    throw new RuntimeException(__d('payrolls', 'The payslip could not be saved. Please, try again.'));
                }
            }

            return $slip;
        });
    }

    /**
     * Recalculate all slips from the latest persisted inputs.
     */
    public function recalculate(PayrollRun $run): PayrollRun
    {
        return $this->Runs->getConnection()->transactional(function () use ($run) {
            $current = $this->locked($run);
            $this->assertEditable($current);
            $this->calculateAll($current);

            return $current;
        });
    }

    /**
     * Called inside the same transaction as the header update.
     */
    private function calculateAll(PayrollRun $run): void
    {
        $history = new OtherIncomeHistory($this->Runs, $run);
        foreach ($run->payroll_slips as $slip) {
            $this->calculate($run, $slip, $history);
        }
        $this->Runs->PayrollSlips->saveManyOrFail($run->payroll_slips);
    }

    /**
     * Do not silently change a reviewed draft on booking or export. Booked runs use
     * frozen employee data, even if an employee's salary or account later changes.
     */
    public function assertReady(PayrollRun $run): void
    {
        if (empty($run->payroll_slips)) {
            throw new RuntimeException(__d('payrolls', 'The payroll has no payslips.'));
        }
        $history = $run->isEditable() ? new OtherIncomeHistory($this->Runs, $run, true) : null;
        foreach ($run->payroll_slips as $slip) {
            $saved = $slip->resultData();
            if ((float)$slip->payout < 0 || ($saved['payout'] ?? 0) < 0) {
                throw new RuntimeException(__d('payrolls', 'The deductions exceed the pay.'));
            }
            if (
                $run->isOther() && ($saved['performance_total'] ?? 0) > 0
                && empty($saved['input']['performance_eligible'])
            ) {
                throw new RuntimeException(__d('payrolls', 'Confirm eligibility for performance pay before export.'));
            }
            $error = __d('payrolls', 'Inconsistent payroll totals. Recalculate the payroll.');
            if (
                ($saved['rates_date'] ?? null) !== $run->payment_date->format('Y-m-d')
                || ($saved['kind'] ?? PayrollRun::KIND_SALARY) !== $run->kind
            ) {
                throw new RuntimeException($error);
            }
            foreach (['gross', 'net', 'payout', 'employer_cost'] as $field) {
                if (!isset($saved[$field]) || (float)$saved[$field] !== (float)$slip->get($field)) {
                    throw new RuntimeException($error);
                }
            }
            if ($history !== null) {
                $copy = clone $slip;
                $this->calculate($run, $copy, $history);
                $fresh = $copy->resultData();
                unset($fresh['warnings'], $saved['warnings']);
                if ($fresh != $saved) {
                    throw new RuntimeException($error);
                }
            }
        }
    }

    /**
     * Create exactly one Expenses order for the reviewed draft.
     */
    public function book(PayrollRun $run): BookingOrder
    {
        return $this->Runs->getConnection()->transactional(function () use ($run) {
            $current = $this->locked($run);
            $this->assertEditable($current);
            $this->assertReady($current);
            $amounts = SalaryCalculator::bookingAmounts(
                array_map(fn(PayrollSlip $s) => $s->resultData(), $current->payroll_slips),
            );
            $order = (new PayrollBooking($this->ownerId, $this->userId))
                ->create($current->period->endOfMonth(), (string)$current->title, $amounts);

            $current->status = PayrollRun::STATUS_BOOKED;
            $current->booking_order_id = $order->id;
            $this->Runs->saveOrFail($current);

            return $order;
        });
    }

    /**
     * Return an unpaid run to draft only if its booking can be removed.
     */
    public function reopen(PayrollRun $run): void
    {
        $orders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $this->Runs->getConnection()->transactional(function () use ($run, $orders): void {
            $current = $this->locked($run);
            if ($current->isEditable()) {
                return;
            }
            if ($current->paid) {
                throw new RuntimeException(__d('payrolls', 'A confirmed payment cannot be reopened.'));
            }
            /** @var \Expenses\Model\Entity\BookingOrder|null $order */
            $order = $current->booking_order_id
                ? $orders->find()->where(['id' => $current->booking_order_id, 'owner_id' => $this->ownerId])
                    ->epilog('FOR UPDATE')->first()
                : null;
            if ($order !== null && !$orders->delete($order)) {
                throw new RuntimeException(__d(
                    'payrolls',
                    'The booking order {0} is posted; return it to draft or delete it first.',
                    (string)$order,
                ));
            }
            $current->status = PayrollRun::STATUS_DRAFT;
            $current->booking_order_id = null;
            $this->Runs->saveOrFail($current);
        });
    }

    /**
     * Calculates a slip and stores the result with the employee data and the rates used.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @param \Payrolls\Model\Entity\PayrollSlip $slip Slip with its employee.
     * @param \Payrolls\Lib\OtherIncomeHistory $history Prior confirmed payments.
     * @return void
     */
    private function calculate(PayrollRun $run, PayrollSlip $slip, OtherIncomeHistory $history): void
    {
        $employee = $slip->employee;
        if (!$employee instanceof PayrollEmployee) {
            throw new RuntimeException(__d('payrolls', 'The employee of the payslip is missing.'));
        }
        $rates = Rates::on($run->payment_date);
        $input = ['fund_hours' => (float)$run->fund_hours * (float)$employee->weekly_hours / 40];
        // Seniority allowance: completed years of service at the end of the month of the payroll
        $data = $employee->calculationData($run->period->endOfMonth(), (float)($rates['seniority_per_year'] ?? 0.5));

        if ($run->isOther()) {
            $input += [
                'winter_allowance' => (float)$slip->winter_allowance,
                'performance_bonus' => (float)$slip->performance_bonus,
                'tax_rate' => $slip->tax_rate === null || $slip->tax_rate === '' ? null : (float)$slip->tax_rate,
                'deductions' => (float)$slip->deductions,
                'winter_statutory' => $this->winterStatutory($run, $employee),
                'performance_eligible' => (bool)$slip->performance_eligible,
            ] + $history->forEmployee($employee->id);
            $result = SalaryCalculator::calculateOther($data, $input, $rates);
        } else {
            $ozp = (float)Rates::on($run->period->endOfMonth())['ozp'];
            foreach (PayrollSlip::INPUTS as $field) {
                if ($field !== 'deductions_descript') {
                    $input[$field] = (float)$slip->get($field);
                }
            }
            $from = max($run->period, $employee->date_start ?? $run->period);
            $end = $run->period->endOfMonth();
            $to = min($end, $employee->date_end ?? $end);
            $days = WorkCalendar::range($from, $to);
            $regular = $input['hours_worked'] + $input['hours_holiday'] + $input['hours_vacation']
                + $input['hours_sick'];
            $weekdays = WorkCalendar::month($run->period)['weekdays'];
            $available = $input['fund_hours'] * $days['weekdays'] / max(1, $weekdays);
            if (
                $from > $to || $input['fund_hours'] <= 0 || $regular > $available + 0.011
                || $input['hours_holiday'] > (float)$run->holiday_hours * $data['weekly_hours'] / 40 + 0.005
                || max($input['meal_days'], $input['commute_days']) > $days['working']
            ) {
                throw new RuntimeException(__d(
                    'payrolls',
                    'Check hours and reimbursement days for {0}.',
                    $employee->name,
                ));
            }
            $result = SalaryCalculator::calculate($data, $input, $rates, $ozp);
            $result['employment_from'] = $from->format('Y-m-d');
            $result['employment_to'] = $to->format('Y-m-d');
        }
        $result['input'] = $input;
        $result['employee'] = [
            'name' => $employee->name,
            'tax_no' => $employee->tax_no,
            'emso' => $employee->emso,
            'address' => $employee->address(),
            'street' => $employee->street,
            'zip' => $employee->zip,
            'city' => $employee->city,
            'iban' => $employee->iban,
            'bic' => $employee->bic,
            'job_title' => $employee->job_title,
            'service' => self::service($employee->service_start, $run->payment_date),
            'seniority_auto' => $employee->isSeniorityAutomatic(),
        ] + $data;
        $result['rates_date'] = $run->payment_date->format('Y-m-d');
        $result['rates'] = ['employee' => $rates['employee'], 'employer' => $rates['employer']];

        $slip->gross = $result['gross'];
        $slip->net = $result['net'];
        $slip->payout = $result['payout'];
        $slip->employer_cost = $result['employer_cost'];
        $slip->result = json_encode($result, JSON_THROW_ON_ERROR);
    }

    /**
     * Full months count as twelfths. Prorate incomplete months by their actual calendar days.
     */
    public function winterStatutory(PayrollRun $run, PayrollEmployee $employee): float
    {
        $year = $run->period->startOfYear();
        $from = max($year, $employee->date_start ?? $year);
        $to = min($year->endOfYear(), $employee->date_end ?? $year->endOfYear());
        $months = 0.0;
        for ($month = $from->startOfMonth(); $month <= $to; $month = $month->addMonths(1)) {
            $first = max($from, $month);
            $last = min($to, $month->endOfMonth());
            if ($first <= $last) {
                $months += ((int)$last->format('j') - (int)$first->format('j') + 1) / (int)$month->format('t');
            }
        }
        $share = $employee->full_winter_allowance ? 1.0 : min(1.0, (float)$employee->weekly_hours / 40);

        return round((float)Rates::on($run->period)['winter_allowance'] * $share * $months / 12, 2);
    }

    /**
     * Length of service on the date: [years, months, days].
     *
     * @param \Cake\I18n\Date|null $start Start of service.
     * @param \Cake\I18n\Date $on Date.
     * @return array<int>|null
     */
    public static function service(?Date $start, Date $on): ?array
    {
        if ($start === null || $start > $on) {
            return null;
        }
        $diff = $start->diff($on);

        return [(int)$diff->y, (int)$diff->m, (int)$diff->d];
    }

    /**
     * Month in words, upper case, as on the payment orders: "DECEMBER 2026".
     *
     * @param \Cake\I18n\Date $date Date.
     * @return string
     */
    public static function monthName(Date $date): string
    {
        $formatter = new IntlDateFormatter(
            'sl_SI',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            'UTC',
            IntlDateFormatter::GREGORIAN,
            'LLLL yyyy',
        );

        $day = new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));

        return mb_strtoupper((string)$formatter->format($day));
    }

    /**
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @return void
     * @throws \RuntimeException When the run is booked.
     */
    private function assertEditable(PayrollRun $run): void
    {
        if (!$run->isEditable()) {
            throw new RuntimeException(__d('payrolls', 'The payroll is booked; reopen it to change it.'));
        }
    }
}
