<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Http\Response;
use Documents\Lib\TravelSettlement;

/**
 * TravelOrdersExpenses Controller
 *
 * @property \Documents\Model\Table\TravelOrdersExpensesTable $TravelOrdersExpenses
 */
class TravelOrdersExpensesController extends AppController
{
    /**
     * Edit method
     *
     * @param string|null $id TravelOrdersExpense id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        if (empty($id)) {
            $expense = $this->TravelOrdersExpenses->newEmptyEntity();
            $expense->travel_order_id = $this->getRequest()->getQuery('travel_order_id')
                ?? $this->getRequest()->getData('travel_order_id');
        } else {
            $expense = $this->TravelOrdersExpenses->get($id);
        }

        $this->Authorization->authorize($expense);

        $suggestion = null;
        if ($expense->isNew() && $this->getRequest()->is('get')) {
            $order = $this->TravelOrdersExpenses->TravelOrders->get(
                $expense->travel_order_id,
                contain: ['TravelOrdersExpenses'],
            );
            $expense->start_time = $order->departure;
            $expense->end_time = $order->arrival;
            $expense->quantity = 1;
            $expense->currency = 'EUR';
            $expense->destination = 'Slovenija';
            $suggestion = TravelSettlement::nextAllowance($order);
        }
        $this->set(compact('suggestion'));
        $redirect = $this->getRequest()->getQuery('redirect');

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $fields = [
                'type', 'category', 'start_time', 'end_time', 'description', 'quantity', 'price', 'currency',
                'evidence', 'destination', 'breakfast', 'exchange_rate', 'rate_date', 'rate_source',
            ];
            $admin = $this->getCurrentUser()->hasRole('admin');
            if ($admin) {
                $fields[] = 'approved_total';
            }
            $expense = $this->TravelOrdersExpenses->patchEntity($expense, $this->getRequest()->getData(), [
                'fields' => $fields,
                'accessibleFields' => ['approved_total' => $admin],
            ]);

            if ($this->TravelOrdersExpenses->save($expense, ['user' => $this->getCurrentUser()])) {
                $this->Flash->success(__d('documents', 'The expense entry has been saved.'));

                $redirect = $this->getRequest()->getData('redirect') ?: $redirect;
                if ($redirect) {
                    return $this->redirect($redirect);
                }

                return $this->redirect([
                    'plugin' => 'Documents',
                    'controller' => 'TravelOrders',
                    'action' => 'view',
                    $expense->travel_order_id,
                ]);
            } else {
                $this->Flash->error(__d('documents', 'The expense entry could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('expense', 'redirect'));

        return null;
    }

    /**
     * Delete method
     *
     * @param string|null $id TravelOrdersExpense id.
     * @return \Cake\Http\Response|null
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $expense = $this->TravelOrdersExpenses->get($id);
        $this->Authorization->authorize($expense);

        $redirect = $this->getRequest()->getQuery('redirect');

        if ($this->TravelOrdersExpenses->delete($expense, ['user' => $this->getCurrentUser()])) {
            $this->Flash->success(__d('documents', 'The expense entry has been deleted.'));
        } else {
            $this->Flash->error(__d('documents', 'The expense entry could not be deleted. Please, try again.'));
        }

        if ($redirect) {
            return $this->redirect($redirect);
        }

        return $this->redirect([
            'plugin' => 'Documents',
            'controller' => 'TravelOrders',
            'action' => 'view',
            $expense->travel_order_id,
        ]);
    }
}
