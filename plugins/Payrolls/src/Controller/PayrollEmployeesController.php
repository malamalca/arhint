<?php
declare(strict_types=1);

namespace Payrolls\Controller;

use Cake\Http\Response;

/**
 * Employees of the payroll.
 *
 * @property \Payrolls\Model\Table\PayrollEmployeesTable $PayrollEmployees
 */
class PayrollEmployeesController extends AppController
{
    /**
     * List of employees.
     *
     * @return void
     */
    public function index(): void
    {
        $employees = $this->PayrollEmployees->find()
            ->where(['owner_id' => $this->ownerId()])
            ->orderBy(['active' => 'DESC', 'name' => 'ASC'])
            ->all();

        $this->set(compact('employees'));
    }

    /**
     * Add or edit an employee.
     *
     * @param string|null $id Employee id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $employee = $id
            ? $this->PayrollEmployees->find()->where(['id' => $id, 'owner_id' => $this->ownerId()])->firstOrFail()
            : $this->PayrollEmployees->newEmptyEntity();

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $employee = $this->PayrollEmployees->patchEntity($employee, $this->getRequest()->getData());
            if ($employee->isNew()) {
                $employee->owner_id = $this->ownerId();
            }
            if ($this->PayrollEmployees->save($employee)) {
                $this->Flash->success(__d('payrolls', 'The employee has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('payrolls', 'The employee could not be saved. Please, try again.'));
        }

        $this->set(compact('employee'));

        return null;
    }

    /**
     * Deletes an employee without payslips.
     *
     * @param string $id Employee id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete', 'get']);
        $employee = $this->PayrollEmployees->find()
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        if ($this->PayrollEmployees->delete($employee)) {
            $this->Flash->success(__d('payrolls', 'The employee has been deleted.'));
        } else {
            $errors = $employee->getError('id');
            $this->Flash->error((string)(reset($errors) ?: __d('payrolls', 'The employee could not be deleted.')));
        }

        return $this->redirect(['action' => 'index']);
    }
}
