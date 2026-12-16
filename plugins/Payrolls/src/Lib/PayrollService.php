<?php
declare(strict_types=1);

namespace Payrolls\Lib;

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
        Rates::on($paymentDate);

        if ($this->Runs->exists(['owner_id' => $this->ownerId, 'period' => $start, 'kind' => $kind])) {
            throw new RuntimeException(__d('payrolls', 'The payroll of {0} already exists.', $start->format('m/Y')));
        }

        $employees = TableRegistry::getTableLocator()->get('Payrolls.PayrollEmployees')->find()
            ->where([
                'owner_id' => $this->ownerId,
                'active' => true,
                'OR' => [['date_start IS' => null], ['date_start <=' => $end]],
            ])
            ->andWhere(['OR' => [['date_end IS' => null], ['date_end >=' => $start]]])
            ->orderBy(['name' => 'ASC'])
            ->all();
        if ($employees->isEmpty()) {
            throw new RuntimeException(__d('payrolls', 'There are no active employees in {0}.', $start->format('m/Y')));
        }

        $month = WorkCalendar::month($start);
        $hoursPerDay = (float)Rates::on($paymentDate)['hours_per_day'];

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
                    ? ['winter_allowance' => $this->winterStatutory($run, $employee)]
                    : [
                        'hours_worked' => round($days['working'] * $hoursPerDay * $factor, 2),
                        'hours_holiday' => round($days['holidays'] * $hoursPerDay * $factor, 2),
                        'meal_days' => $days['working'],
                        'commute_days' => $days['working'],
                    ]);
                $slip->payroll_run_id = $run->id;
                $slip->employee_id = $employee->id;
                $slip->employee = $employee;
                $this->calculate($run, $slip);
                $slips[] = $slip;
            }
            $this->Runs->PayrollSlips->saveManyOrFail($slips);
            $run->payroll_slips = $slips;

            return $run;
        };

        return $this->Runs->getConnection()->transactional($save);
    }

    /**
     * Saves the inputs of a slip and recalculates it.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run (draft) with the slip.
     * @param string $slipId Slip id.
     * @param array<string, mixed> $data Inputs.
     * @return \Payrolls\Model\Entity\PayrollSlip Slip, with errors when not saved.
     * @throws \RuntimeException When the run is booked.
     */
    public function updateSlip(PayrollRun $run, string $slipId, array $data): PayrollSlip
    {
        $this->assertEditable($run);
        $slip = null;
        foreach ($run->payroll_slips as $candidate) {
            if ($candidate->id === $slipId) {
                $slip = $candidate;
            }
        }
        if ($slip === null) {
            throw new RuntimeException(__d('payrolls', 'The payslip does not belong to this payroll.'));
        }

        $inputs = array_intersect_key($data, array_flip(PayrollSlip::INPUTS));
        if ($run->isOther()) {
            $inputs = array_intersect_key($data, array_flip(PayrollSlip::OTHER_INPUTS));
        }
        $slip = $this->Runs->PayrollSlips->patchEntity($slip, $inputs);
        if (!$slip->getErrors()) {
            $this->calculate($run, $slip);
            $this->Runs->PayrollSlips->save($slip);
        }

        return $slip;
    }

    /**
     * Recalculates all slips with the current employee data and rates.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run (draft) with slips.
     * @return void
     */
    public function recalculate(PayrollRun $run): void
    {
        $this->assertEditable($run);
        foreach ($run->payroll_slips as $slip) {
            $this->calculate($run, $slip);
        }
        $this->Runs->PayrollSlips->saveManyOrFail($run->payroll_slips);
    }

    /**
     * Recalculates the run and creates the draft payroll booking order in Expenses.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run (draft) with slips.
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When the run cannot be booked.
     */
    public function book(PayrollRun $run): BookingOrder
    {
        $this->assertEditable($run);
        if (empty($run->payroll_slips)) {
            throw new RuntimeException(__d('payrolls', 'The payroll has no payslips.'));
        }

        return $this->Runs->getConnection()->transactional(function () use ($run) {
            $this->recalculate($run);
            $amounts = SalaryCalculator::bookingAmounts(
                array_map(fn(PayrollSlip $s) => $s->resultData(), $run->payroll_slips),
            );
            $order = (new PayrollBooking($this->ownerId, $this->userId))
                ->create($run->period->endOfMonth(), (string)$run->title, $amounts);

            $run->status = PayrollRun::STATUS_BOOKED;
            $run->booking_order_id = $order->id;
            $this->Runs->saveOrFail($run);

            return $order;
        });
    }

    /**
     * Returns a booked run to draft. Its booking order is deleted when it is still a draft;
     * a posted order must first be returned to draft or deleted in Expenses.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Booked run.
     * @return void
     * @throws \RuntimeException When the booking order is posted.
     */
    public function reopen(PayrollRun $run): void
    {
        if ($run->isEditable()) {
            return;
        }
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');
        $this->Runs->getConnection()->transactional(function () use ($run, $BookingOrders): void {
            /** @var \Expenses\Model\Entity\BookingOrder|null $order */
            $order = $run->booking_order_id
                ? $BookingOrders->find()->where(['id' => $run->booking_order_id])->first()
                : null;
            if ($order !== null && !$BookingOrders->delete($order)) {
                throw new RuntimeException(__d(
                    'payrolls',
                    'The booking order {0} is posted; return it to draft or delete it first.',
                    (string)$order,
                ));
            }
            $run->status = PayrollRun::STATUS_DRAFT;
            $run->booking_order_id = null;
            $this->Runs->saveOrFail($run);
        });
    }

    /**
     * Calculates a slip and stores the result with the employee data and the rates used.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @param \Payrolls\Model\Entity\PayrollSlip $slip Slip with its employee.
     * @return void
     */
    private function calculate(PayrollRun $run, PayrollSlip $slip): void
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
                'used_tax_free' => $this->usedTaxFree($run, $employee),
            ];
            $result = SalaryCalculator::calculateOther($data, $input, $rates);
        } else {
            $ozp = (float)Rates::on($run->period->endOfMonth())['ozp'];
            foreach (PayrollSlip::INPUTS as $field) {
                if ($field !== 'deductions_descript') {
                    $input[$field] = (float)$slip->get($field);
                }
            }
            $result = SalaryCalculator::calculate($data, $input, $rates, $ozp);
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
        $slip->result = (string)json_encode($result);
    }

    /**
     * Statutory winter allowance of the employee: half of the minimum wage, proportional to working
     * time and to the months of employment in the calendar year.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @param \Payrolls\Model\Entity\PayrollEmployee $employee Employee.
     * @return float
     */
    public function winterStatutory(PayrollRun $run, PayrollEmployee $employee): float
    {
        $year = (int)$run->period->format('Y');
        $first = $employee->date_start !== null && (int)$employee->date_start->format('Y') === $year
            ? (int)$employee->date_start->format('n') : 1;
        $last = $employee->date_end !== null && (int)$employee->date_end->format('Y') === $year
            ? (int)$employee->date_end->format('n') : 12;
        $months = max(0, $last - $first + 1);

        return round(
            (float)Rates::on($run->payment_date)['winter_allowance']
            * min(1.0, (float)$employee->weekly_hours / 40) * $months / 12,
            2,
        );
    }

    /**
     * Tax-free other income already paid to the employee in the year of the run (other runs).
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @param \Payrolls\Model\Entity\PayrollEmployee $employee Employee.
     * @return float
     */
    private function usedTaxFree(PayrollRun $run, PayrollEmployee $employee): float
    {
        $year = (int)$run->period->format('Y');
        $slips = $this->Runs->PayrollSlips->find()
            ->innerJoinWith('PayrollRuns')
            ->where([
                'PayrollSlips.employee_id' => $employee->id,
                'PayrollRuns.owner_id' => $this->ownerId,
                'PayrollRuns.kind' => PayrollRun::KIND_OTHER,
                'PayrollRuns.period >=' => new Date($year . '-01-01'),
                'PayrollRuns.period <=' => new Date($year . '-12-31'),
            ])
            ->all();
        $used = 0.0;
        foreach ($slips as $other) {
            /** @var \Payrolls\Model\Entity\PayrollSlip $other */
            if ($other->payroll_run_id !== $run->id) {
                $used += (float)($other->resultData()['tax_free'] ?? 0);
            }
        }

        return round($used, 2);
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
