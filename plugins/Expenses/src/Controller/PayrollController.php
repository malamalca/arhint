<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\Date;
use Expenses\Lib\Payroll;
use Expenses\Lib\RekImport;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/**
 * Payroll booking from REK-1 totals. Admins only.
 */
class PayrollController extends AppController
{
    /**
     * Form for a new payroll booking (prefilled with the last month) and recent payroll orders.
     * POST creates a draft booking order.
     *
     * @return \Cake\Http\Response|null
     */
    public function index(): ?Response
    {
        $this->Authorization->skipAuthorization();
        if (!$this->getCurrentUser()->hasRole('admin')) {
            throw new ForbiddenException();
        }
        $payroll = new Payroll(
            (string)$this->getCurrentUser()->get('company_id'),
            (string)$this->getCurrentUser()->get('id'),
        );

        $imported = null;
        $upload = $this->getRequest()->getData('rek');
        if ($this->getRequest()->is(['post', 'put']) && $upload instanceof UploadedFileInterface) {
            try {
                if ($upload->getError() !== UPLOAD_ERR_OK) {
                    throw new RuntimeException(__d('expenses', 'Choose a REK-O XML file.'));
                }
                $rek = RekImport::parse((string)$upload->getStream());
                $imported = $rek['amounts'] + ['date' => $rek['date'], 'title' => $rek['title']];
                $this->Flash->success(__d(
                    'expenses',
                    'The REK-O form has been read ({0} recipients, income types {1}). Check the amounts '
                    . 'and create the booking order.',
                    $rek['recipients'],
                    implode(', ', $rek['income_types']),
                ));
                foreach ($rek['warnings'] as $warning) {
                    $this->Flash->error($warning);
                }
            } catch (RuntimeException $e) {
                $this->Flash->error($e->getMessage());
            }
        } elseif ($this->getRequest()->is(['post', 'put'])) {
            $date = Date::parseDate((string)$this->getRequest()->getData('date'), 'yyyy-MM-dd');
            $title = trim((string)$this->getRequest()->getData('title'));
            $amounts = [];
            foreach (array_keys(Payroll::FIELDS) as $field) {
                $amounts[$field] = round((float)str_replace(',', '.', (string)$this->getRequest()->getData($field)), 2);
            }

            if ($date === null || $title === '') {
                $this->Flash->error(__d('expenses', 'Enter the booking date and title.'));
            } else {
                try {
                    $order = $payroll->create($date, $title, $amounts);
                    $this->Flash->success(
                        __d('expenses', 'The payroll booking order has been created. Check and post it.'),
                    );

                    return $this->redirect(['controller' => 'BookingOrders', 'action' => 'view', $order->id]);
                } catch (RuntimeException $e) {
                    $this->Flash->error($e->getMessage());
                }
            }
        }

        $previousMonth = Date::today()->subMonths(1);
        $defaults = $imported ?? $payroll->lastAmounts() + [
            'date' => $previousMonth->endOfMonth()->format('Y-m-d'),
            'title' => __d('expenses', 'Payroll {0}', $previousMonth->format('m/Y')),
        ];

        $recent = $this->fetchTable('Expenses.BookingOrders')->find()
            ->where([
                'owner_id' => $this->getCurrentUser()->get('company_id'),
                'kind' => Payroll::KIND_PAYROLL,
            ])
            ->orderBy(['date_created' => 'DESC'])
            ->limit(12)
            ->all();

        $this->set(compact('defaults', 'recent'));

        return null;
    }
}
