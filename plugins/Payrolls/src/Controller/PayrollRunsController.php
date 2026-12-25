<?php
declare(strict_types=1);

namespace Payrolls\Controller;

use Cake\Core\Configure;
use Cake\Http\Exception\InternalErrorException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Payrolls\Lib\PaymentOrders;
use Payrolls\Lib\PayrollExport;
use Payrolls\Lib\PayrollService;
use Payrolls\Lib\RekExport;
use Payrolls\Model\Entity\PayrollRun;
use RuntimeException;

/**
 * Monthly payroll runs and payslips.
 *
 * @property \Payrolls\Model\Table\PayrollRunsTable $PayrollRuns
 */
class PayrollRunsController extends AppController
{
    /**
     * Payroll runs and the form for a new month (prefilled with the previous month).
     *
     * @return void
     */
    public function index(): void
    {
        $query = $this->PayrollRuns->find()->where(['owner_id' => $this->ownerId()]);
        $year = (string)$this->getRequest()->getQuery('year', '');
        if (preg_match('/^[1-9]\d{3}$/D', $year)) {
            $query->where(['period >=' => new Date($year . '-01-01'), 'period <=' => new Date($year . '-12-31')]);
        }
        $runs = $this->paginate($query, [
            'limit' => 36,
            'order' => ['period' => 'DESC', 'kind' => 'ASC'],
        ]);
        $this->set(compact('runs'));
    }

    /**
     * Defaults of the form for a new payroll: the previous month, paid on the 15th.
     *
     * @return array<string, string>
     */
    private function defaults(): array
    {
        return [
            'period' => Date::today()->subMonths(1)->format('Y-m'),
            'payment_date' => Date::today()->startOfMonth()->addDays(14)->format('Y-m-d'),
        ];
    }

    /**
     * Form for a new payroll (GET, shown in a popup) and creating it.
     *
     * @return \Cake\Http\Response|null
     */
    public function add(): ?Response
    {
        if ($this->getRequest()->is('get')) {
            $this->set('defaults', $this->defaults());

            return null;
        }
        $this->getRequest()->allowMethod(['post', 'put']);
        $period = Date::parseDate((string)$this->getRequest()->getData('period') . '-01', 'yyyy-MM-dd');
        $paymentDate = Date::parseDate((string)$this->getRequest()->getData('payment_date'), 'yyyy-MM-dd');
        if (
            $period === null || $paymentDate === null
            || $period->format('Y-m') !== $this->getRequest()->getData('period')
            || $paymentDate->format('Y-m-d') !== $this->getRequest()->getData('payment_date')
        ) {
            $this->Flash->error(__d('payrolls', 'Enter the month and the payment date.'));

            return $this->redirect(['action' => 'index']);
        }

        try {
            $run = $this->service()->create(
                $period,
                $paymentDate,
                trim((string)$this->getRequest()->getData('title')),
                (string)$this->getRequest()->getData('kind', PayrollRun::KIND_SALARY),
            );
            $this->Flash->success(__d('payrolls', 'The payroll has been created. Check the hours of every employee.'));

            return $this->redirect(['action' => 'view', $run->id]);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Properties of a payroll run (title, payment date and reference, hours), edited in
     * a popup; only while the run is a draft.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function edit(string $id): ?Response
    {
        $run = $this->service()->get($id);
        if (!$run->isEditable()) {
            throw new NotFoundException();
        }
        $request = $this->getRequest();
        if ($request->is('get')) {
            $this->set('run', $run);

            return null;
        }
        $request->allowMethod(['post', 'put']);
        $paymentDate = Date::parseDate((string)$request->getData('payment_date'), 'yyyy-MM-dd');
        $kind = (string)$request->getData('kind', $run->kind);
        if (
            $paymentDate === null || $paymentDate->format('Y-m-d') !== $request->getData('payment_date')
            || !array_key_exists($kind, PayrollRun::kindLabels())
        ) {
            $this->Flash->error(__d('payrolls', 'Enter the payment date.'));

            return $this->redirect(['action' => 'view', $run->id]);
        }
        // like create(): an empty title falls back to the default of the kind
        $title = trim((string)$request->getData('title', $run->title));
        if ($title === '') {
            $title = $kind === PayrollRun::KIND_OTHER
                ? __d('payrolls', 'Winter allowance {0}', PayrollService::monthName($run->period))
                : __d('payrolls', 'Payroll {0}', $run->period->format('m/Y'));
        }
        try {
            $data = (array)$request->getData();
            $data['title'] = $title;
            $data['payment_date'] = $paymentDate;
            if (array_key_exists('payment_reference', $data)) {
                $data['payment_reference'] = trim((string)$data['payment_reference']) ?: null;
            }
            $run = $this->service()->updateRun($run, $data);
            if ($run->hasErrors()) {
                throw new RuntimeException($run->getError('payment_reference')
                    ? __d('payrolls', 'The payment reference is too long.')
                    : __d('payrolls', 'Check the title, monthly fund and holiday hours.'));
            }
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'view', $run->id]);
        }
        $this->Flash->success(__d('payrolls', 'The payroll has been saved.'));

        if ($request->is('ajax')) {
            return $this->response
                ->withType('application/json')
                ->withStringBody((string)json_encode(['success' => true]));
        }

        return $this->redirect(['action' => 'view', $run->id]);
    }

    /**
     * Payslips of a run with totals.
     *
     * @param string $id Run id.
     * @return void
     */
    public function view(string $id): void
    {
        $run = $this->service()->get($id);
        $bookingOrder = $run->booking_order_id
            ? $this->fetchTable('Expenses.BookingOrders')->find()
                ->where(['id' => $run->booking_order_id, 'owner_id' => $this->ownerId()])->first()
            : null;

        $this->set(compact('run', 'bookingOrder'));
    }

    /**
     * Edits the inputs of a payslip.
     *
     * @param string $id Run id.
     * @param string $slipId Slip id.
     * @return \Cake\Http\Response|null
     */
    public function slip(string $id, string $slipId): ?Response
    {
        $service = $this->service();
        $run = $service->get($id);
        $slip = collection($run->payroll_slips)->firstMatch(['id' => $slipId]);
        if ($slip === null) {
            throw new NotFoundException();
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            try {
                $slip = $service->updateSlip($run, $slipId, (array)$this->getRequest()->getData());
                if (!$slip->getErrors()) {
                    $this->Flash->success(__d('payrolls', 'The payslip has been recalculated.'));

                    return $this->redirect(['action' => 'view', $run->id]);
                }
                $this->Flash->error(__d('payrolls', 'The payslip could not be saved. Please, try again.'));
            } catch (RuntimeException $e) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'view', $run->id]);
            }
        }

        $this->set(compact('run', 'slip'));

        return null;
    }

    /**
     * Payslip (plačilna lista) as PDF, displayed by the payroll preview
     * with a separate download link.
     *
     * @param string $id Run id.
     * @param string $slipId Slip id.
     * @return \Cake\Http\Response|null
     */
    public function payslip(string $id, string $slipId): ?Response
    {
        $run = $this->service()->get($id);
        $slip = collection($run->payroll_slips)->firstMatch(['id' => $slipId]);
        if ($slip === null) {
            throw new NotFoundException();
        }

        return $this->report('payslip', [
            'run' => $run,
            'slip' => $slip,
            'company' => $this->company(),
        ]);
    }

    /**
     * All payslips of the run (one per page) as PDF, displayed by the payroll preview.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function printpayslips(string $id): ?Response
    {
        $run = $this->service()->get($id);

        return $this->report('payslips', [
            'run' => $run,
            'company' => $this->company(),
        ]);
    }

    /**
     * List of payment orders (seznam plačilnih nalogov) as PDF with the SEPA file
     * download, displayed by the payroll preview.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function payments(string $id): ?Response
    {
        $run = $this->service()->get($id);
        try {
            $this->service()->assertReady($run);
            $payments = PaymentOrders::payments($run, $run->payment_reference ?: null);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'view', $id]);
        }
        $company = $this->company();

        if ($this->getRequest()->getQuery('sepa')) {
            try {
                $xml = PaymentOrders::sepaXml($run, $company, $payments);

                return $this->getResponse()
                    ->withType('xml')->withHeader('Cache-Control', 'private, no-store')
                    ->withStringBody($xml)
                    ->withDownload(sprintf('ISOSepa_%s.xml', $run->payment_date->format('Ymd')));
            } catch (RuntimeException $e) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'view', $id]);
            }
        }

        return $this->report('payments', [
            'run' => $run,
            'payments' => $payments,
            'company' => $company,
        ]);
    }

    /**
     * Signature list (podpisna lista) as PDF, displayed by the payroll preview.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function signatures(string $id): ?Response
    {
        $run = $this->service()->get($id);

        return $this->report('signatures', [
            'run' => $run,
            'company' => $this->company(),
        ]);
    }

    /**
     * Preview and downloads re-enter the same authorized, company-scoped action.
     *
     * @param array<string, mixed> $vars Report data.
     */
    private function report(string $template, array $vars): ?Response
    {
        $run = $vars['run'];
        if ($template !== 'payments') {
            try {
                $this->service()->assertReady($run);
            } catch (RuntimeException $e) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'view', $run->id]);
            }
        }
        $response = $this->getResponse()->withHeader('Cache-Control', 'private, no-store');
        $mode = $this->getRequest()->getQuery('pdf');
        if (!$mode) {
            $this->setResponse($response);
            $this->set('run', $run);

            return $this->render('preview');
        }
        $exporter = new PayrollExport();
        $content = $exporter->export($template, $vars, $this->ownerId());
        if ($content === null) {
            throw new InternalErrorException($exporter->lastError ?? __d('payrolls', 'Error exporting to PDF.'));
        }
        $response = $response->withType('pdf')->withStringBody($content);

        return $mode === 'download'
            ? $response->withDownload($template . '_' . $run->period->format('Y-m') . '.pdf')
            : $response;
    }

    /**
     * REK-O form (eDavki XML) of the run.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function rek(string $id): ?Response
    {
        $run = $this->service()->get($id);
        $company = $this->company();
        $company['city'] = $company['place'];
        $contact = [
            'name' => (string)Configure::read('Payrolls.rek.contact', $this->getCurrentUser()->name),
            'phone' => (string)Configure::read('Payrolls.rek.phone', ''),
        ];
        try {
            $this->service()->assertReady($run);
            $warnings = [];
            $xml = RekExport::xml($run, $company, $contact, $warnings);
            foreach ($warnings as $warning) {
                $this->Flash->warning($warning);
            }

            return $this->getResponse()
                ->withType('xml')->withHeader('Cache-Control', 'private, no-store')
                ->withStringBody($xml)
                ->withDownload(sprintf(
                    'REK-O_%s_%s.xml',
                    $run->isOther() ? '1151' : '1001',
                    $run->period->format('Y-m'),
                ));
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'view', $run->id]);
    }

    /**
     * Recalculates all payslips with the current employee data.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function recalculate(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);

        return $this->act($id, function (PayrollService $service, PayrollRun $run) {
            $service->recalculate($run);
            $this->Flash->success(__d('payrolls', 'The payroll has been recalculated.'));

            return null;
        });
    }

    /**
     * Creates the payroll booking order.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function book(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);

        return $this->act($id, function (PayrollService $service, PayrollRun $run) {
            $order = $service->book($run);
            $this->Flash->success(
                __d('payrolls', 'The payroll booking order has been created. Check and post it.'),
            );

            return $this->redirect(
                ['plugin' => 'Expenses', 'controller' => 'BookingOrders', 'action' => 'view', $order->id],
            );
        });
    }

    /**
     * Returns a booked payroll to draft.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function reopen(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);

        return $this->act($id, function (PayrollService $service, PayrollRun $run) {
            $service->reopen($run);
            $this->Flash->success(__d('payrolls', 'The payroll can be changed again.'));

            return null;
        });
    }

    /**
     * Deletes a draft payroll.
     *
     * @param string $id Run id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);

        return $this->act($id, function (PayrollService $service, PayrollRun $run) {
            $service->delete($run);
            $this->Flash->success(__d('payrolls', 'The payroll has been deleted.'));

            return $this->redirect(['action' => 'index']);
        });
    }

    /**
     * Record actual payment of a booked winter allowance or bonus.
     */
    public function confirmPayment(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        return $this->act($id, function (PayrollService $service, PayrollRun $run): void {
            $service->confirmPayment($run);
            $this->Flash->success(__d('payrolls', 'Payment confirmed.'));
        });
    }

    /**
     * Runs an action on a run; errors become flash messages.
     *
     * @param string $id Run id.
     * @param callable $action Action (service, run) returning a response or null.
     * @return \Cake\Http\Response|null
     */
    private function act(string $id, callable $action): ?Response
    {
        $service = $this->service();
        $run = $service->get($id);
        try {
            $response = $action($service, $run);
            if ($response !== null) {
                return $response;
            }
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'view', $id]);
    }

    /**
     * Company of the user (Crm contact) with its primary address and bank account.
     *
     * @return array{name: string, tax_no: string, street: string, city: string, zip: string, place: string,
     *   mat_no: string, iban: string, bic: string,
     *   bank: string}
     */
    private function company(): array
    {
        /** @var \Crm\Model\Entity\Contact|null $contact */
        $contact = $this->fetchTable('Crm.Contacts')->find()
            ->where(['Contacts.id' => $this->ownerId()])
            ->contain(['PrimaryAddresses', 'PrimaryAccounts'])
            ->first();
        $address = $contact?->get('primary_address');
        $account = $contact?->get('primary_account');

        return [
            'name' => (string)$contact?->get('title'),
            'tax_no' => (string)preg_replace('/^[A-Z]{2}/', '', (string)$contact?->get('tax_no')),
            'street' => (string)$address?->get('street'),
            'city' => trim($address?->get('zip') . ' ' . $address?->get('city')),
            'zip' => (string)$address?->get('zip'),
            'place' => (string)$address?->get('city'),
            'mat_no' => (string)$contact?->get('mat_no'),
            'iban' => (string)$account?->get('iban'),
            'bic' => (string)$account?->get('bic'),
            'bank' => (string)$account?->get('bank'),
        ];
    }

    /**
     * @return \Payrolls\Lib\PayrollService
     */
    private function service(): PayrollService
    {
        return new PayrollService($this->ownerId(), (string)$this->getCurrentUser()->get('id'));
    }
}
