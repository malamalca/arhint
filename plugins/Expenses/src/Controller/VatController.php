<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Expenses\Lib\Vat;
use RuntimeException;

/**
 * VAT return: summary of a tax period and the VAT settlement booking order.
 */
class VatController extends AppController
{
    /**
     * Summary for the selected period (?year=&period=), by default the previous quarter.
     *
     * @return void
     */
    public function index(): void
    {
        $this->Authorization->skipAuthorization();

        [$year, $period] = $this->selectedPeriod();
        $range = Vat::period($year, $period);
        $vat = $this->vat();

        $invoices = $vat->invoiceSummary($range['from'], $range['to']);
        $ledger = $vat->ledgerSummary($range['from'], $range['to']);
        $settlement = $vat->findSettlement($range['to']);
        $canSettle = $this->getCurrentUser()->hasRole('admin');

        $currentYear = (int)Date::today()->format('Y');
        $years = array_combine(range($currentYear, $currentYear - 5), range($currentYear, $currentYear - 5));
        $periods = Vat::periodOptions();

        $this->set(compact(
            'year',
            'period',
            'range',
            'invoices',
            'ledger',
            'settlement',
            'canSettle',
            'years',
            'periods',
        ));
    }

    /**
     * Creates the VAT settlement booking order of the period.
     *
     * @return \Cake\Http\Response|null
     */
    public function settle(): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $this->Authorization->skipAuthorization();
        if (!$this->getCurrentUser()->hasRole('admin')) {
            throw new ForbiddenException();
        }

        $year = (int)$this->getRequest()->getData('year');
        $period = (string)$this->getRequest()->getData('period');
        try {
            $order = $this->vat()->createSettlement($year, $period);
            $this->Flash->success(__d('expenses', 'The VAT settlement has been created. Check and post it.'));

            return $this->redirect(['controller' => 'BookingOrders', 'action' => 'view', $order->id]);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', '?' => ['year' => $year, 'period' => $period]]);
    }

    /**
     * Year and period from the query string; the previous quarter by default.
     *
     * @return array{0: int, 1: string}
     */
    private function selectedPeriod(): array
    {
        $previous = Date::today()->subMonths(3);
        $year = (int)$this->getRequest()->getQuery('year', $previous->format('Y'));
        $period = (string)$this->getRequest()->getQuery('period', 'Q' . (int)ceil((int)$previous->format('n') / 3));
        if ($year < 1900 || $year > 2999 || !array_key_exists($period, Vat::periodOptions())) {
            $year = (int)$previous->format('Y');
            $period = 'Q' . (int)ceil((int)$previous->format('n') / 3);
        }

        return [$year, $period];
    }

    /**
     * @return \Expenses\Lib\Vat
     */
    private function vat(): Vat
    {
        return new Vat(
            (string)$this->getCurrentUser()->get('company_id'),
            (string)$this->getCurrentUser()->get('id'),
        );
    }
}
