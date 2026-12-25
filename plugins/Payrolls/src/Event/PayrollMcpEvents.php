<?php
declare(strict_types=1);

namespace Payrolls\Event;

use App\AppPluginsEnum;
use App\Mcp\Tool\CallbackTool;
use App\Mcp\Tool\ToolInterface;
use App\Model\Entity\User;
use ArrayObject;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\Routing\Exception\MissingRouteException;
use Cake\Routing\Router;
use Payrolls\Lib\PayrollService;
use Payrolls\Model\Entity\PayrollEmployee;
use Payrolls\Model\Entity\PayrollRun;
use Payrolls\Model\Entity\PayrollSlip;
use RuntimeException;

/**
 * Tools of the MCP server for the payroll module: employees, monthly payroll runs, payslips and booking
 * to Expenses. The module has no AI assistant tools, so the logic is here (`CallbackTool`); writing goes
 * through `PayrollService`, the same as the web forms. Like the web application the tools are for admins
 * with access to accounting.
 */
class PayrollMcpEvents implements EventListenerInterface
{
    use LocatorAwareTrait;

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
     * Guidance for the model about the Payroll module.
     *
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $instructions Lines of the instructions.
     * @return void
     */
    public function mcpInstructions(Event $event, ArrayObject $instructions): void
    {
        $instructions->append(
            '- Payroll: monthly pay under Slovenian law. create_payroll_run prefills every active employee '
            . 'with the hours of the month from the work calendar; check the payslips (get_payroll_run), '
            . 'correct them with update_payslip if needed and book_payroll_run then creates a draft booking '
            . 'order in Expenses for the user to check and post. A month can have only one payroll of a kind.',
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
        $runId = ['type' => 'string', 'description' => 'Payroll run id (list_payroll_runs).'];
        $hours = ['type' => 'number', 'description' => 'Hours.'];

        return [
            $this->tool(
                'list_payroll_runs',
                'List payroll runs',
                'Lists the payroll runs of the company, newest period first: id, title, kind, period, payment '
                . 'date, status (draft or booked), number of employees and the totals of gross, net, payout '
                . 'and employer cost.',
                fn(array $args, User $user): array => $this->listRuns($args, $user),
                [
                    'status' => ['type' => 'string', 'enum' => ['draft', 'booked'], 'description' => 'Omit for both.'],
                    'kind' => [
                        'type' => 'string',
                        'enum' => ['salary', 'other'],
                        'description' => 'salary = monthly pay, other = winter allowance and performance '
                            . 'bonus; omit for both.',
                    ],
                    'start' => $date('Period on or after'),
                    'end' => $date('Period on or before'),
                    'limit' => $limit,
                ],
            ),
            $this->tool(
                'get_payroll_run',
                'Get a payroll run',
                'A payroll run with its payslips: per employee the hours (worked, holiday, vacation, sick, '
                . 'overtime), bonus, meal and commute days, deductions and the amounts (gross, net, payout, '
                . 'employer cost) with any warnings, plus the run totals and the booking order.',
                fn(array $args, User $user): array => $this->getRun((string)$args['id'], $user),
                ['id' => $runId],
                ['id'],
            ),
            $this->tool(
                'list_payroll_employees',
                'List payroll employees',
                'Lists the employees of the payroll: id, name, job title, contract gross pay, weekly hours, '
                . 'employment dates and whether the employee is active; get_payroll_employee has every field.',
                fn(array $args, User $user): array => $this->listEmployees($args, $user),
                [
                    'active' => ['type' => 'string', 'enum' => ['true', 'false', 'all'], 'default' => 'true'],
                    'search' => ['type' => 'string', 'description' => 'Part of the name.'],
                    'limit' => $limit,
                ],
            ),
            $this->tool(
                'get_payroll_employee',
                'Get a payroll employee',
                'One employee of the payroll with all the data: name, tax number, EMSO, address, IBAN, BIC, '
                . 'job title, employment and service dates, contract gross pay, weekly hours, seniority '
                . 'allowance, increased allowance, dependants, meal rate and commuting; also an inactive '
                . 'employee, null when there is no such employee.',
                fn(array $args, User $user): array => $this->getEmployee((string)$args['id'], $user),
                ['id' => ['type' => 'string', 'description' => 'Employee id (list_payroll_employees).']],
                ['id'],
            ),
            $this->tool(
                'create_payroll_run',
                'Create a payroll run',
                'Creates the payroll of a month with a payslip for every employee employed in it, prefilled '
                . 'with the hours of the month (proportional to the working time and to the days of '
                . 'employment). kind salary is the monthly pay, other is the winter allowance and performance '
                . 'bonus. The month can have only one payroll of a kind. Needs the admin role.',
                fn(array $args, User $user): array => $this->createRun($args, $user),
                [
                    'period' => ['type' => 'string', 'description' => 'The month, YYYY-MM.'],
                    'payment_date' => $date('Payment date'),
                    'kind' => [
                        'type' => 'string',
                        'enum' => ['salary', 'other'],
                        'default' => 'salary',
                    ],
                    'title' => ['type' => 'string', 'description' => 'Title; default "Payroll MM/YYYY".'],
                ],
                ['period', 'payment_date'],
                false,
            ),
            $this->tool(
                'update_payroll_run',
                'Update a payroll run',
                'Changes the title, payment date, payment reference or the hours of the month of a draft '
                . 'payroll run (only the given fields). Needs the admin role.',
                fn(array $args, User $user): array => $this->updateRun($args, $user),
                [
                    'id' => $runId,
                    'title' => ['type' => 'string', 'description' => 'Title.'],
                    'payment_date' => $date('Payment date'),
                    'payment_reference' => [
                        'type' => 'string',
                        'description' => 'Payment reference (SI00 ...), at most 35 characters.',
                    ],
                    'fund_hours' => ['type' => 'number', 'description' => 'Hours of the month for full time.'],
                    'holiday_hours' => [
                        'type' => 'number',
                        'description' => 'Public holidays on weekdays, in hours for full time.',
                    ],
                ],
                ['id'],
                false,
            ),
            $this->tool(
                'update_payslip',
                'Update a payslip',
                'Changes the inputs of one payslip of a draft payroll run and recalculates it: hours '
                . '(worked, holiday, vacation, sick, overtime), sick leave percent, bonus, meal and commute '
                . 'days, deductions; for a run of other income also the winter allowance, performance bonus '
                . 'and tax rate. Needs the admin role.',
                fn(array $args, User $user): array => $this->updateSlip($args, $user),
                [
                    'run_id' => $runId,
                    'slip_id' => ['type' => 'string', 'description' => 'Payslip id (get_payroll_run).'],
                    'hours_worked' => $hours,
                    'hours_holiday' => $hours,
                    'hours_vacation' => $hours,
                    'hours_sick' => $hours,
                    'sick_pct' => ['type' => 'number', 'description' => 'Percent of the sick pay, default 80.'],
                    'hours_overtime' => $hours,
                    'bonus' => ['type' => 'number', 'description' => 'Taxable bonus.'],
                    'meal_days' => ['type' => 'number', 'description' => 'Meal allowance days.'],
                    'commute_days' => ['type' => 'number', 'description' => 'Commuting reimbursement days.'],
                    'deductions' => ['type' => 'number', 'description' => 'Deductions from the net pay.'],
                    'deductions_descript' => ['type' => 'string', 'description' => 'Description of the deductions.'],
                    'winter_allowance' => [
                        'type' => 'number',
                        'description' => 'Winter allowance (run of other income).',
                    ],
                    'performance_eligible' => [
                        'type' => 'boolean',
                        'description' => 'Confirm performance pay eligibility for the bonus and any excess.',
                    ],
                    'performance_bonus' => [
                        'type' => 'number',
                        'description' => 'Performance bonus (run of other income).',
                    ],
                    'tax_rate' => [
                        'type' => 'number',
                        'description' => 'Withholding rate in % (run of other income); empty: marginal rate '
                            . 'of the regular pay.',
                    ],
                ],
                ['run_id', 'slip_id'],
                false,
            ),
            $this->tool(
                'recalculate_payroll_run',
                'Recalculate a payroll run',
                'Recalculates all payslips of a draft payroll run with the current employee data and rates. '
                . 'Needs the admin role.',
                fn(array $args, User $user): array => $this->recalculate($args, $user),
                ['id' => $runId],
                ['id'],
                false,
            ),
            $this->tool(
                'book_payroll_run',
                'Book a payroll run',
                'Checks that the draft calculation is current and creates a draft booking in Expenses '
                . 'from its totals (the user checks and posts it there); the run becomes booked and its '
                . 'payslips cannot change until it is reopened. Needs the admin role and the payroll accounts '
                . 'in the chart of accounts.',
                fn(array $args, User $user): array => $this->book($args, $user),
                ['id' => $runId],
                ['id'],
                false,
            ),
            $this->tool(
                'confirm_payroll_payment',
                'Confirm payment of other income',
                'Confirms that a booked winter allowance or bonus was paid on its payment date. '
                . 'Locks the payroll and counts the payment toward the annual limits. Cannot be undone.',
                fn(array $args, User $user): array => $this->confirmPayment($args, $user),
                ['id' => $runId],
                ['id'],
                false,
                true,
            ),
            $this->tool(
                'reopen_payroll_run',
                'Reopen a payroll run',
                'Returns a booked payroll run to draft and deletes its draft booking order; a posted booking '
                . 'order must first be returned to draft or deleted in Expenses. Needs the admin role.',
                fn(array $args, User $user): array => $this->reopen($args, $user),
                ['id' => $runId],
                ['id'],
                false,
            ),
            $this->tool(
                'delete_payroll_run',
                'Delete a payroll run',
                'Deletes a draft payroll run with its payslips. A booked run is refused; reopen it first. '
                . 'Cannot be undone. Needs the admin role.',
                fn(array $args, User $user): array => $this->deleteRun($args, $user),
                ['id' => $runId],
                ['id'],
                false,
                true,
            ),
            $this->tool(
                'save_payroll_employee',
                'Save a payroll employee',
                'Adds an employee to the payroll or changes an existing one (only the given fields): name, '
                . 'tax number, EMSO, address, IBAN, BIC, start of service, job title, employment dates, '
                . 'contract gross pay, weekly hours, seniority allowance, dependants, meal rate and commuting. '
                . 'Needs the admin role.',
                fn(array $args, User $user): array => $this->saveEmployee($args, $user),
                [
                    'id' => [
                        'type' => 'string',
                        'description' => 'Employee id to change (get_payroll_employee); omit to add.',
                    ],
                    'name' => ['type' => 'string', 'description' => 'Name.'],
                    'tax_no' => ['type' => 'string', 'description' => 'Tax number, 8 digits.'],
                    'emso' => ['type' => 'string', 'description' => 'EMSO, 13 digits.'],
                    'street' => ['type' => 'string'],
                    'zip' => ['type' => 'string'],
                    'city' => ['type' => 'string'],
                    'iban' => ['type' => 'string', 'description' => 'IBAN of the employee.'],
                    'bic' => ['type' => 'string', 'description' => 'BIC of the employee.'],
                    'service_start' => $date('Start of total service (seniority)'),
                    'job_title' => ['type' => 'string'],
                    'date_start' => $date('Start of employment'),
                    'date_end' => $date('End of employment'),
                    'base_gross' => [
                        'type' => 'number',
                        'description' => 'Monthly contract gross pay for a full month.',
                    ],
                    'full_winter_allowance' => [
                        'type' => 'boolean',
                        'description' => 'Statutory exception to prorating for part-time work.',
                    ],
                    'weekly_hours' => ['type' => 'number', 'description' => 'Weekly working hours, at most 40.'],
                    'seniority_pct' => [
                        'type' => 'number',
                        'description' => 'Seniority allowance in %; empty: from the start of service.',
                    ],
                    'increased_allowance' => [
                        'type' => 'boolean',
                        'description' => 'Whether the employee accepts the increased general allowance.',
                    ],
                    'children' => ['type' => 'integer', 'description' => 'Dependent children.'],
                    'children_special' => ['type' => 'integer', 'description' => 'Children with special needs.'],
                    'other_dependents' => ['type' => 'integer', 'description' => 'Other dependants.'],
                    'meal_rate' => [
                        'type' => 'number',
                        'description' => 'Meal allowance per day; empty: statutory amount.',
                    ],
                    'commute_daily' => [
                        'type' => 'number',
                        'description' => 'Commuting reimbursement per working day; '
                            . 'empty: 2 x full km of distance x statutory rate per km.',
                    ],
                    'commute_km' => [
                        'type' => 'number',
                        'description' => 'One-way distance from residence to work in km.',
                    ],
                    'active' => ['type' => 'boolean', 'description' => 'Whether the employee is active.'],
                ],
                [],
                false,
            ),
            $this->tool(
                'delete_payroll_employee',
                'Delete a payroll employee',
                'Deletes an employee of the payroll; an employee with payslips is refused, deactivate them '
                . 'instead. Cannot be undone. Needs the admin role.',
                fn(array $args, User $user): array => $this->deleteEmployee($args, $user),
                ['id' => ['type' => 'string', 'description' => 'Employee id.']],
                ['id'],
                false,
                true,
            ),
        ];
    }

    /**
     * A tool of the Payroll module.
     *
     * @param string $name Name.
     * @param string $title Title.
     * @param string $description Description.
     * @param callable $callback Logic, `(array $args, User $user)`.
     * @param array<string, array<string, mixed>> $properties Arguments.
     * @param array<int, string> $required Required arguments.
     * @param bool $readOnly Whether it never changes data.
     * @param bool $destructive Whether it has effects a rollback cannot undo.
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
        bool $destructive = false,
    ): ToolInterface {
        return new CallbackTool(
            $name,
            'Payrolls.' . $name,
            $title,
            $description,
            $callback(...),
            $properties,
            $required,
            $readOnly,
            $destructive,
        );
    }

    /**
     * Payroll runs by filters.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function listRuns(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        /** @var \Payrolls\Model\Table\PayrollRunsTable $Runs */
        $Runs = $this->fetchTable('Payrolls.PayrollRuns');
        $query = $Runs->find()
            ->contain(['PayrollSlips' => fn($q) => $q->select(['id', 'gross', 'net', 'payout', 'employer_cost'])])
            ->where(['PayrollRuns.owner_id' => $user->company_id])
            ->orderBy(['PayrollRuns.period' => 'DESC', 'PayrollRuns.created' => 'DESC'])
            ->limit($this->limit($args));
        if (!empty($args['status'])) {
            if (!in_array($args['status'], [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_BOOKED], true)) {
                return ['error' => 'status must be draft or booked.'];
            }
            $query->where(['PayrollRuns.status' => $args['status']]);
        }
        if (!empty($args['kind'])) {
            if (!array_key_exists($args['kind'], PayrollRun::kindLabels())) {
                return ['error' => 'kind must be salary or other.'];
            }
            $query->where(['PayrollRuns.kind' => $args['kind']]);
        }
        $error = $this->period($query, 'PayrollRuns.period', $args);
        if ($error !== null) {
            return $error;
        }

        $runs = [];
        foreach ($query->all() as $run) {
            /** @var \Payrolls\Model\Entity\PayrollRun $run */
            $runs[] = $this->runSummary($run);
        }

        return ['runs' => $runs, 'count' => count($runs)];
    }

    /**
     * One run with its payslips.
     *
     * @param string $id Run id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function getRun(string $id, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        try {
            $run = $this->service($user)->get($id);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        }

        $slips = [];
        foreach ($run->payroll_slips ?? [] as $slip) {
            /** @var \Payrolls\Model\Entity\PayrollSlip $slip */
            $slips[] = $this->slip($slip);
        }

        $booking = null;
        if ($run->booking_order_id) {
            /** @var \Expenses\Model\Entity\BookingOrder|null $order */
            $order = $this->fetchTable('Expenses.BookingOrders')
                ->find()->where(['id' => $run->booking_order_id, 'owner_id' => $user->company_id])->first();
            $booking = $order === null ? null : [
                'id' => $order->id,
                'status' => $order->status,
                'view_url' => $this->orderUrl((string)$order->id),
            ];
        }

        return $this->runSummary($run) + ['payslips' => $slips, 'booking_order' => $booking];
    }

    /**
     * Employees by filters.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function listEmployees(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $active = $args['active'] ?? 'true';
        if (!in_array($active, ['true', 'false', 'all'], true)) {
            return ['error' => 'active must be true, false or all.'];
        }
        /** @var \Payrolls\Model\Table\PayrollEmployeesTable $Employees */
        $Employees = $this->fetchTable('Payrolls.PayrollEmployees');
        $query = $Employees->find()
            ->where(['owner_id' => $user->company_id])
            ->orderBy(['active' => 'DESC', 'name' => 'ASC'])
            ->limit($this->limit($args));
        if ($active !== 'all') {
            $query->where(['active' => $active === 'true']);
        }
        if (!empty($args['search'])) {
            $query->where(['name LIKE' => '%' . trim((string)$args['search']) . '%']);
        }

        $employees = [];
        foreach ($query->all() as $employee) {
            /** @var \Payrolls\Model\Entity\PayrollEmployee $employee */
            $employees[] = [
                'id' => $employee->id,
                'name' => $employee->name,
                'job_title' => $employee->job_title,
                'base_gross' => $employee->base_gross,
                'weekly_hours' => $employee->weekly_hours,
                'date_start' => $employee->date_start?->format('Y-m-d'),
                'date_end' => $employee->date_end?->format('Y-m-d'),
                'full_winter_allowance' => (bool)$employee->full_winter_allowance,
                'active' => $employee->active,
            ];
        }

        return ['employees' => $employees, 'count' => count($employees)];
    }

    /**
     * One employee with all the fields.
     *
     * @param string $id Employee id.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function getEmployee(string $id, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        /** @var \Payrolls\Model\Table\PayrollEmployeesTable $Employees */
        $Employees = $this->fetchTable('Payrolls.PayrollEmployees');
        /** @var \Payrolls\Model\Entity\PayrollEmployee|null $employee */
        $employee = $Employees->find()
            ->where(['id' => $id, 'owner_id' => $user->company_id])->first();
        if ($employee === null) {
            return ['error' => 'Employee not found.'];
        }

        return $this->employeeRecord($employee);
    }

    /**
     * The whole record of an employee for reading.
     *
     * @param \Payrolls\Model\Entity\PayrollEmployee $employee Employee.
     * @return array<string, mixed>
     */
    protected function employeeRecord(PayrollEmployee $employee): array
    {
        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'tax_no' => $employee->tax_no,
            'emso' => $employee->emso,
            'street' => $employee->street,
            'zip' => $employee->zip,
            'city' => $employee->city,
            'iban' => $employee->iban,
            'bic' => $employee->bic,
            'service_start' => $employee->service_start?->format('Y-m-d'),
            'job_title' => $employee->job_title,
            'date_start' => $employee->date_start?->format('Y-m-d'),
            'date_end' => $employee->date_end?->format('Y-m-d'),
            'base_gross' => $employee->base_gross,
            'weekly_hours' => $employee->weekly_hours,
            'seniority_pct' => $employee->seniority_pct,
            'increased_allowance' => $employee->increased_allowance,
            'children' => $employee->children,
            'children_special' => $employee->children_special,
            'other_dependents' => $employee->other_dependents,
            'meal_rate' => $employee->meal_rate,
            'commute_daily' => $employee->commute_daily,
            'commute_km' => $employee->commute_km,
            'full_winter_allowance' => (bool)$employee->full_winter_allowance,
            'active' => $employee->active,
        ];
    }

    /**
     * Creates the payroll of a month.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function createRun(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $period = $args['period'] ?? null;
        if (!is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            return ['error' => 'period must be a month YYYY-MM.'];
        }
        $paymentDate = $this->date($args, 'payment_date');
        if (!$paymentDate instanceof Date) {
            return is_array($paymentDate) ? $paymentDate : ['error' => 'payment_date must be a date YYYY-MM-DD.'];
        }
        $kind = (string)($args['kind'] ?? PayrollRun::KIND_SALARY);
        if (!array_key_exists($kind, PayrollRun::kindLabels())) {
            return ['error' => 'kind must be salary or other.'];
        }
        $title = isset($args['title']) ? trim((string)$args['title']) : null;

        try {
            $run = $this->service($user)->create(
                Date::parse($period . '-01'),
                $paymentDate,
                $title === '' ? null : $title,
                $kind,
            );
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->runSummary($run);
    }

    /**
     * Changes the properties of a draft run.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function updateRun(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        try {
            $run = $this->service($user)->get((string)$args['id']);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        }
        if (!$run->isEditable()) {
            return ['error' => __d('payrolls', 'The payroll is booked; reopen it to change it.')];
        }

        $data = array_intersect_key($args, array_flip(['fund_hours', 'holiday_hours', 'kind']));
        if (array_key_exists('title', $args)) {
            $data['title'] = trim((string)$args['title']);
        }
        if (array_key_exists('payment_reference', $args)) {
            $data['payment_reference'] = trim((string)$args['payment_reference']) ?: null;
        }
        if (array_key_exists('payment_date', $args)) {
            $paymentDate = $this->date($args, 'payment_date');
            if (!$paymentDate instanceof Date) {
                return is_array($paymentDate) ? $paymentDate : ['error' => 'payment_date must be a date YYYY-MM-DD.'];
            }
            $data['payment_date'] = $paymentDate;
        }
        try {
            $updated = $this->service($user)->updateRun($run, $data);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
        if ($updated->hasErrors()) {
            return ['error' => 'The payroll run could not be saved.', 'errors' => $updated->getErrors()];
        }

        return $this->runSummary($updated);
    }

    /**
     * Changes the inputs of a payslip and recalculates it.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function updateSlip(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $service = $this->service($user);
        try {
            $run = $service->get((string)$args['run_id']);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        }
        $slipId = (string)$args['slip_id'];
        $slip = null;
        foreach ($run->payroll_slips ?? [] as $candidate) {
            if ($candidate->id === $slipId) {
                $slip = $candidate;
            }
        }
        if ($slip === null) {
            return ['error' => 'The payslip does not belong to this payroll.'];
        }

        // Only the slip inputs survive the intersection; ids and other arguments cannot reach the entity.
        $data = array_intersect_key($args, array_flip(array_merge(PayrollSlip::INPUTS, PayrollSlip::OTHER_INPUTS)));
        try {
            $slip = $service->updateSlip($run, $slipId, $data);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
        if ($slip->getErrors()) {
            return ['error' => 'The payslip could not be saved.', 'errors' => $slip->getErrors()];
        }

        return $this->slip($slip);
    }

    /**
     * Recalculates the runs slips.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function recalculate(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $service = $this->service($user);
        try {
            $run = $service->get((string)$args['id']);
            $run = $service->recalculate($run);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->runSummary($run);
    }

    /**
     * Creates the draft payroll booking order.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function book(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $service = $this->service($user);
        try {
            $run = $service->get((string)$args['id']);
            $order = $service->book($run);
            $run = $service->get($run->id);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->runSummary($run) + [
            'booking_order' => [
                'id' => $order->id,
                'status' => $order->status,
                'view_url' => $this->orderUrl((string)$order->id),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args Arguments.
     * @return array<string, mixed>
     */
    protected function confirmPayment(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $service = $this->service($user);
        try {
            $run = $service->get((string)$args['id']);
            $service->confirmPayment($run);

            return $this->runSummary($service->get($run->id));
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Returns a booked run to draft.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function reopen(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        $service = $this->service($user);
        try {
            $run = $service->get((string)$args['id']);
            $service->reopen($run);
            $run = $service->get($run->id);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->runSummary($run);
    }

    /**
     * Deletes a draft run.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function deleteRun(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        try {
            $run = $this->service($user)->get((string)$args['id']);
        } catch (RecordNotFoundException) {
            return ['error' => 'Payroll run not found.'];
        }
        try {
            $this->service($user)->delete($run);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return ['deleted' => true, 'id' => $run->id];
    }

    /**
     * Adds or changes an employee.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function saveEmployee(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        /** @var \Payrolls\Model\Table\PayrollEmployeesTable $Employees */
        $Employees = $this->fetchTable('Payrolls.PayrollEmployees');
        if (!empty($args['id'])) {
            $employee = $Employees->find()
                ->where(['id' => (string)$args['id'], 'owner_id' => $user->company_id])->first();
            if ($employee === null) {
                return ['error' => 'Employee not found.'];
            }
        } else {
            $employee = $Employees->newEmptyEntity();
            $employee->owner_id = (string)$user->company_id;
        }

        $data = array_intersect_key($args, array_flip([
            'name', 'tax_no', 'emso', 'street', 'zip', 'city', 'iban', 'bic', 'service_start', 'job_title',
            'date_start', 'date_end', 'base_gross', 'weekly_hours', 'seniority_pct', 'increased_allowance',
            'children', 'children_special', 'other_dependents', 'meal_rate', 'commute_daily', 'commute_km',
            'active', 'full_winter_allowance',
        ]));
        $employee = $Employees->patchEntity($employee, $data);
        if (!$Employees->save($employee)) {
            return ['error' => 'The employee could not be saved.', 'errors' => $employee->getErrors()];
        }

        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'job_title' => $employee->job_title,
            'base_gross' => $employee->base_gross,
            'weekly_hours' => $employee->weekly_hours,
            'date_start' => $employee->date_start?->format('Y-m-d'),
            'date_end' => $employee->date_end?->format('Y-m-d'),
            'active' => $employee->active,
        ];
    }

    /**
     * Deletes an employee without payslips.
     *
     * @param array<string, mixed> $args Arguments.
     * @param \App\Model\Entity\User $user User.
     * @return array<string, mixed>
     */
    protected function deleteEmployee(array $args, User $user): array
    {
        $error = $this->access($user);
        if ($error !== null) {
            return $error;
        }
        /** @var \Payrolls\Model\Table\PayrollEmployeesTable $Employees */
        $Employees = $this->fetchTable('Payrolls.PayrollEmployees');
        $employee = $Employees->find()
            ->where(['id' => (string)$args['id'], 'owner_id' => $user->company_id])->first();
        if ($employee === null) {
            return ['error' => 'Employee not found.'];
        }
        if (!$Employees->delete($employee)) {
            $errors = $employee->getError('id');

            return [
                'error' => (string)(reset($errors) ?: __d('payrolls', 'The employee could not be deleted.')),
            ];
        }

        return ['deleted' => true, 'id' => $employee->id];
    }

    /**
     * The payroll service of the user; records are scoped to the company.
     *
     * @param \App\Model\Entity\User $user User.
     * @return \Payrolls\Lib\PayrollService
     */
    protected function service(User $user): PayrollService
    {
        return new PayrollService((string)$user->company_id, (string)$user->id);
    }

    /**
     * Payroll is for admins with access to accounting, as in the web application.
     *
     * @param \App\Model\Entity\User $user User.
     * @return array<string, string>|null Error or null when the user may use the module.
     */
    protected function access(User $user): ?array
    {
        if (!$user->hasRole('admin') || !$user->hasAccess(AppPluginsEnum::Expenses)) {
            return ['error' => 'You may not use the payroll (admin with access to accounting needed).'];
        }

        return null;
    }

    /**
     * Summary of a run with its totals.
     *
     * @param \Payrolls\Model\Entity\PayrollRun $run Run.
     * @return array<string, mixed>
     */
    protected function runSummary(PayrollRun $run): array
    {
        $sum = fn(string $field): float => round(array_sum(
            array_map(fn(PayrollSlip $slip): float => (float)$slip->get($field), $run->payroll_slips ?? []),
        ), 2);

        return [
            'id' => $run->id,
            'title' => $run->title,
            'kind' => $run->kind,
            'period' => $run->period->format('Y-m'),
            'payment_date' => $run->payment_date->format('Y-m-d'),
            'payment_reference' => $run->payment_reference,
            'paid' => (bool)$run->paid,
            'status' => $run->status,
            'employees' => count($run->payroll_slips ?? []),
            'total_gross' => $sum('gross'),
            'total_net' => $sum('net'),
            'total_payout' => $sum('payout'),
            'total_employer_cost' => $sum('employer_cost'),
            'view_url' => $this->viewUrl((string)$run->id),
        ];
    }

    /**
     * One payslip with its amounts and warnings.
     *
     * @param \Payrolls\Model\Entity\PayrollSlip $slip Slip.
     * @return array<string, mixed>
     */
    protected function slip(PayrollSlip $slip): array
    {
        $result = $slip->resultData();

        return [
            'id' => $slip->id,
            'employee_id' => $slip->employee_id,
            'employee' => $slip->employee->name ?? null,
            'hours_worked' => $slip->hours_worked,
            'hours_holiday' => $slip->hours_holiday,
            'hours_vacation' => $slip->hours_vacation,
            'hours_sick' => $slip->hours_sick,
            'hours_overtime' => $slip->hours_overtime,
            'bonus' => $slip->bonus,
            'meal_days' => $slip->meal_days,
            'commute_days' => $slip->commute_days,
            'deductions' => $slip->deductions,
            'winter_allowance' => $slip->winter_allowance,
            'performance_bonus' => $slip->performance_bonus,
            'performance_eligible' => (bool)$slip->performance_eligible,
            'gross' => $slip->gross,
            'net' => $slip->net,
            'payout' => $slip->payout,
            'employer_cost' => $slip->employer_cost,
            'warnings' => $result['warnings'] ?? [],
        ];
    }

    /**
     * Link to the run in the web application.
     *
     * @param string $id Run id.
     * @return string|null Null when the routes are not loaded.
     */
    protected function viewUrl(string $id): ?string
    {
        try {
            return Router::url(
                ['plugin' => 'Payrolls', 'controller' => 'PayrollRuns', 'action' => 'view', $id],
                true,
            );
        } catch (MissingRouteException) {
            return null;
        }
    }

    /**
     * Link to the booking order in the web application.
     *
     * @param string $id Booking order id.
     * @return string|null Null when the routes are not loaded.
     */
    protected function orderUrl(string $id): ?string
    {
        try {
            return Router::url(
                ['plugin' => 'Expenses', 'controller' => 'BookingOrders', 'action' => 'view', $id],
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
     * Period filters of a query.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Query.
     * @param string $field Period field.
     * @param array<string, mixed> $args Arguments.
     * @return array<string, string>|null Error or null when the filters are valid.
     */
    protected function period(SelectQuery $query, string $field, array $args): ?array
    {
        foreach (['start' => '>=', 'end' => '<='] as $name => $operator) {
            $value = $args[$name] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!$this->isDate($value)) {
                return ['error' => sprintf('%s must be a date YYYY-MM-DD.', $name)];
            }
            $query->where([$field . ' ' . $operator => Date::parse($value)]);
        }

        return null;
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
        if (!$this->isDate($value)) {
            return ['error' => sprintf('%s must be a date YYYY-MM-DD.', $name)];
        }

        return Date::parse($value);
    }

    /**
     * Whether the value is an existing date YYYY-MM-DD (not 2026-02-30, which would roll over).
     *
     * @param mixed $value Value.
     * @return bool
     */
    protected function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
}
