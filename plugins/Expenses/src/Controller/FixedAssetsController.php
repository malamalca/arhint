<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Expenses\Lib\Depreciation;
use RuntimeException;

/**
 * Fixed assets register and depreciation booking.
 *
 * @property \Expenses\Model\Table\FixedAssetsTable $FixedAssets
 */
class FixedAssetsController extends AppController
{
    /**
     * Register with values at the end of the selected period (?year=&period=, default: current year)
     * and the depreciation to book.
     *
     * @return void
     */
    public function index(): void
    {
        $this->Authorization->skipAuthorization();

        [$year, $period] = $this->selectedPeriod();
        $range = Depreciation::period($year, $period);
        $depreciation = $this->depreciation();
        $booking = $depreciation->findBooking($range['to']);
        $due = $depreciation->due($range['to'], $booking?->id);

        $assets = $depreciation->assets();
        $posted = $depreciation->booked($assets, null, true);

        $isAdmin = $this->getCurrentUser()->hasRole('admin');
        $currentYear = (int)Date::today()->format('Y');
        $years = array_combine(range($currentYear, $currentYear - 5), range($currentYear, $currentYear - 5));
        $periods = Depreciation::periodOptions();

        $this->set(compact('year', 'period', 'range', 'booking', 'due', 'assets', 'posted', 'isAdmin'));
        $this->set(compact('years', 'periods'));
    }

    /**
     * Add or edit an asset.
     *
     * @param string|null $id Asset id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $asset = $id ? $this->FixedAssets->get($id) : $this->FixedAssets->newEmptyEntity();
        $this->Authorization->authorize($asset, 'edit');

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $asset = $this->FixedAssets->patchEntity($asset, $this->getRequest()->getData());
            if ($asset->isNew()) {
                $asset->owner_id = (string)$this->getCurrentUser()->get('company_id');
            }
            if ($this->FixedAssets->save($asset)) {
                $this->Flash->success(__d('expenses', 'The fixed asset has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('expenses', 'The fixed asset could not be saved. Please, try again.'));
        }

        $accounts = $this->accountOptions();
        $assetAccounts = $this->accountOptions('0');
        $this->set(compact('asset', 'accounts', 'assetAccounts'));

        return null;
    }

    /**
     * Delete an asset without booked depreciation.
     *
     * @param string|null $id Asset id.
     * @return \Cake\Http\Response|null
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete', 'get']);
        $asset = $this->FixedAssets->get($id);
        $this->Authorization->authorize($asset);

        if ($this->FixedAssets->delete($asset)) {
            $this->Flash->success(__d('expenses', 'The fixed asset has been deleted.'));
        } else {
            $errors = $asset->getError('id');
            $this->Flash->error(
                (string)(reset($errors) ?: __d('expenses', 'The fixed asset could not be deleted. Please, try again.')),
            );
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Creates the depreciation booking order for the period.
     *
     * @return \Cake\Http\Response|null
     */
    public function depreciate(): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'put']);
        $this->Authorization->skipAuthorization();
        if (!$this->getCurrentUser()->hasRole('admin')) {
            throw new ForbiddenException();
        }

        $year = (int)$this->getRequest()->getData('year');
        $period = (string)$this->getRequest()->getData('period');
        try {
            $order = $this->depreciation()->createBooking($year, $period);
            $this->Flash->success(
                __d('expenses', 'The depreciation booking order has been created. Check and post it.'),
            );

            return $this->redirect(['controller' => 'BookingOrders', 'action' => 'view', $order->id]);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', '?' => ['year' => $year, 'period' => $period]]);
    }

    /**
     * Year and period from the query string; the current year by default.
     *
     * @return array{0: int, 1: string}
     */
    private function selectedPeriod(): array
    {
        $year = (int)$this->getRequest()->getQuery('year', Date::today()->format('Y'));
        $period = (string)$this->getRequest()->getQuery('period', 'Y');
        if ($year < 1900 || $year > 2999 || !array_key_exists($period, Depreciation::periodOptions())) {
            return [(int)Date::today()->format('Y'), 'Y'];
        }

        return [$year, $period];
    }

    /**
     * Account options "code name", optionally only codes with the given prefix.
     *
     * @param string $prefix Code prefix.
     * @return array<int, string>
     */
    private function accountOptions(string $prefix = ''): array
    {
        $query = $this->fetchTable('Expenses.Accounts')->find()
            ->select(['id', 'code', 'name', 'level'])
            ->orderBy(['lft' => 'ASC']);
        if ($prefix !== '') {
            $query->where(['code LIKE' => $prefix . '%']);
        }

        /** @var array<int, string> $options */
        $options = $query->all()
            ->combine('id', fn($a) => str_repeat("\u{00A0}\u{00A0}", (int)$a->level) . $a->code . ' ' . $a->name)
            ->toArray();

        return $options;
    }

    /**
     * @return \Expenses\Lib\Depreciation
     */
    private function depreciation(): Depreciation
    {
        return new Depreciation(
            (string)$this->getCurrentUser()->get('company_id'),
            (string)$this->getCurrentUser()->get('id'),
        );
    }
}
