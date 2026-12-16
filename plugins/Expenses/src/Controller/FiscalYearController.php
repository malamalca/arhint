<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Expenses\Lib\CorporateIncomeTax;
use Expenses\Lib\FiscalYear;
use Expenses\Lib\YearEndClosing;
use RuntimeException;

/**
 * Fiscal year: ledger lock date and opening booking orders. Admins only.
 */
class FiscalYearController extends AppController
{
    /**
     * Shows the lock date and opening booking orders.
     *
     * @return void
     */
    public function index(): void
    {
        $this->authorizeAdmin();
        $ownerId = $this->ownerId();

        /** @var \Expenses\Model\Table\BookingLocksTable $BookingLocks */
        $BookingLocks = $this->fetchTable('Expenses.BookingLocks');
        $lock = $BookingLocks->forOwner($ownerId);

        $openings = $this->fetchTable('Expenses.BookingOrders')->find()
            ->where(['owner_id' => $ownerId, 'kind IN' => [FiscalYear::KIND_OPENING, YearEndClosing::KIND_CLOSING]])
            ->orderBy(['date_created' => 'DESC'])
            ->all();

        $currentYear = (int)Date::today()->format('Y');
        $years = array_combine(
            range($currentYear + 1, $currentYear - 5),
            range($currentYear + 1, $currentYear - 5),
        );

        $closingYear = (int)$this->getRequest()->getQuery('closing_year', $currentYear - 1);
        if (!isset($years[$closingYear])) {
            $closingYear = $currentYear - 1;
        }
        $closing = new YearEndClosing($ownerId);
        $closingPreview = $closing->preview($closingYear);
        $closingOrder = $closing->findClosing($closingYear);

        $ddpoInputs = [];
        foreach (CorporateIncomeTax::INPUTS as $field) {
            $value = trim(str_replace(',', '.', (string)$this->getRequest()->getQuery($field, '')));
            if ($value !== '' && is_numeric($value)) {
                $ddpoInputs[$field] = (float)$value;
            }
        }
        $ddpo = CorporateIncomeTax::calculate($closingPreview['result'], $ddpoInputs, $closingYear);

        $this->set(compact('lock', 'openings', 'years', 'currentYear'));
        $this->set(compact('closingYear', 'closingPreview', 'closingOrder', 'ddpo'));
    }

    /**
     * Creates the year-end closing booking order.
     *
     * @return \Cake\Http\Response|null
     */
    public function closing(): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $this->authorizeAdmin();

        $year = (int)$this->getRequest()->getData('year');
        $tax = (float)str_replace(',', '.', (string)$this->getRequest()->getData('tax'));
        if ($year < 1900 || $year > 2999) {
            $this->Flash->error(__d('expenses', 'Invalid year.'));

            return $this->redirect(['action' => 'index']);
        }

        try {
            $order = (new YearEndClosing($this->ownerId(), (string)$this->getCurrentUser()->get('id')))
                ->create($year, $tax);
            $this->Flash->success(__d('expenses', 'The closing booking order has been created. Check and post it.'));

            return $this->redirect(['controller' => 'BookingOrders', 'action' => 'view', $order->id]);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', '?' => ['closing_year' => $year]]);
    }

    /**
     * Sets or clears the lock date.
     *
     * @return \Cake\Http\Response|null
     */
    public function lock(): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $this->authorizeAdmin();

        $value = (string)$this->getRequest()->getData('locked_until', '');
        $until = null;
        if ($value !== '') {
            $until = Date::parseDate($value, 'yyyy-MM-dd');
            if ($until === null) {
                $this->Flash->error(__d('expenses', 'Invalid date.'));

                return $this->redirect(['action' => 'index']);
            }
        }

        try {
            $this->fiscalYear()->lock($until);
            $this->Flash->success($until === null
                ? __d('expenses', 'The ledger has been unlocked.')
                : __d('expenses', 'The ledger is locked until {0}.', $until->format('d.m.Y')));
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Creates the opening booking order of a year.
     *
     * @return \Cake\Http\Response|null
     */
    public function opening(): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $this->authorizeAdmin();

        $year = (int)$this->getRequest()->getData('year');
        if ($year < 1900 || $year > 2999) {
            $this->Flash->error(__d('expenses', 'Invalid year.'));

            return $this->redirect(['action' => 'index']);
        }

        try {
            $order = $this->fiscalYear()->createOpening($year);
            $this->Flash->success(__d('expenses', 'The opening booking order has been created. Check and post it.'));

            return $this->redirect(['controller' => 'BookingOrders', 'action' => 'view', $order->id]);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Only admins may manage the fiscal year.
     *
     * @return void
     * @throws \Cake\Http\Exception\ForbiddenException
     */
    private function authorizeAdmin(): void
    {
        $this->Authorization->skipAuthorization();
        if (!$this->getCurrentUser()->hasRole('admin')) {
            throw new ForbiddenException();
        }
    }

    /**
     * @return string
     */
    private function ownerId(): string
    {
        return (string)$this->getCurrentUser()->get('company_id');
    }

    /**
     * @return \Expenses\Lib\FiscalYear
     */
    private function fiscalYear(): FiscalYear
    {
        return new FiscalYear($this->ownerId(), (string)$this->getCurrentUser()->get('id'));
    }
}
