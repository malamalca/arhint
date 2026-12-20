<?php
declare(strict_types=1);

namespace Expenses\Controller;

use Cake\Http\Response;
use Cake\ORM\TableRegistry;
use Expenses\Filter\BankStatementsFilter;
use Expenses\Lib\BankStatementImport;
use RuntimeException;

/**
 * BankStatements Controller
 *
 * @property \Expenses\Model\Table\BankStatementsTable $BankStatements
 * @method \App\Model\Entity\User getCurrentUser()
 */
class BankStatementsController extends AppController
{
    /**
     * Index method – list bank statements with optional filter.
     *
     * @return void
     */
    public function index(): void
    {
        $ownerId = $this->getCurrentUser()->get('company_id');

        $docFilter = new BankStatementsFilter($this->getRequest()->getQuery('q', ''));

        $filter = ['owner_id' => $ownerId];
        if ($docFilter->get('iban') !== null) {
            $filter['iban'] = (string)$docFilter->get('iban');
        }
        if ($docFilter->get('sort') !== null) {
            $filter['sort'] = (string)$docFilter->get('sort');
        }
        if ($docFilter->get('span') !== null) {
            $filter['span'] = (string)$docFilter->get('span');
        }
        $terms = $docFilter->getFields()['terms'] ?? [];
        if (!empty($terms)) {
            $filter['search'] = implode(' ', $terms);
        }

        $params = $this->BankStatements->filter($filter, $ownerId);

        $query = $this->Authorization->applyScope($this->BankStatements->find())
            ->select(['id', 'no', 'seq_no', 'kind', 'iban', 'dat_issue', 'currency', 'dat_import',
                'total_credit', 'total_debit', 'count_credit', 'count_debit', 'saldo', 'balance', 'user_id'])
            ->contain(array_merge([
                'Users' => function ($q) {
                    return $q->select(['id', 'name']);
                },
            ], $params['contain']))
            ->where($params['conditions'])
            ->orderBy($params['order']);

        $data = $this->paginate($query);

        $ibanList = $this->BankStatements->ibanList($ownerId);

        $this->set(compact('data', 'docFilter', 'ibanList'));
    }

    /**
     * View method – display a bank statement with all entries.
     *
     * @param string|null $id BankStatement id.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function view(?string $id = null): void
    {
        $bankStatement = $this->BankStatements->get(
            $id,
            contain: [
                'Users',
                'BankStatementEntries',
            ],
        );

        $this->Authorization->authorize($bankStatement);

        // Build a set of entry IDs that already have booking entries
        $entryIds = array_column($bankStatement->bank_statement_entries ?? [], 'id');
        $bookedEntryIds = [];
        if (!empty($entryIds)) {
            /** @var \Expenses\Model\Table\BookingOrderEntriesTable $boeTable */
            $boeTable = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
            $bookedEntryIds = array_flip(
                $boeTable->find()
                    ->select(['foreign_id'])
                    ->where(['model' => 'BankStatementEntry', 'foreign_id IN' => $entryIds])
                    ->disableHydration()
                    ->all()
                    ->extract('foreign_id')
                    ->filter()
                    ->toList(),
            );
        }

        $this->set(compact('bankStatement', 'bookedEntryIds'));
    }

    /**
     * Import method – upload and parse an ISO 20022 camt.053 XML file or a ZIP archive of them.
     *
     * GET  → renders the upload form.
     * POST → imports the statements; ones already imported are skipped.
     *
     * @return \Cake\Http\Response|null
     */
    public function import(): ?Response
    {
        $this->Authorization->skipAuthorization();

        if (!$this->getRequest()->is(['post', 'put'])) {
            return null;
        }

        /** @var \Laminas\Diactoros\UploadedFile|null $uploadedFile */
        $uploadedFile = $this->getRequest()->getUploadedFile('xml_file');
        if ($uploadedFile === null || $uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $this->Flash->error(__d('expenses', 'Please select a valid XML or ZIP file to upload.'));

            return null;
        }

        $fileName = (string)$uploadedFile->getClientFilename();
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xml', 'zip'], true)) {
            $this->Flash->error(__d('expenses', 'Only XML and ZIP files are accepted.'));

            return null;
        }

        $importer = new BankStatementImport();
        try {
            $files = $importer->xmlFiles((string)$uploadedFile->getStream()->getContents(), $fileName);
        } catch (RuntimeException $e) {
            $this->Flash->error($e->getMessage());

            return null;
        }

        $user = $this->getCurrentUser();
        $result = $importer->importFiles($files, (string)$user->get('company_id'), (string)$user->get('id'));

        foreach ($result['errors'] as $error) {
            $this->log(sprintf('BankStatement import %s: %s', $error['file'], $error['message']), 'error');
            $this->Flash->error(count($files) > 1 ? $error['file'] . ': ' . $error['message'] : $error['message']);
        }
        if ($result['skipped'] !== []) {
            $this->Flash->set(count($files) > 1
                ? __d(
                    'expenses',
                    'Already imported, skipped: {0}.',
                    implode(', ', array_column($result['skipped'], 'no')),
                )
                : __d('expenses', 'This bank statement has already been imported.'));
        }

        $imported = $result['imported'];
        if ($imported === []) {
            return null;
        }
        if (count($imported) === 1) {
            $this->Flash->success(__d('expenses', 'Bank statement has been imported successfully.'));

            return $this->redirect(['action' => 'view', $imported[0]->id]);
        }

        $this->Flash->success(__d('expenses', '{0} bank statements have been imported.', count($imported)));

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Edit method.
     *
     * @param string|null $id BankStatement id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        $bankStatement = $this->BankStatements->get($id);
        $this->Authorization->authorize($bankStatement);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $bankStatement = $this->BankStatements->patchEntity(
                $bankStatement,
                $this->getRequest()->getData(),
            );

            if ($this->BankStatements->save($bankStatement)) {
                $this->Flash->success(__d('expenses', 'The bank statement has been saved.'));

                return $this->redirect(['action' => 'view', $bankStatement->id]);
            } else {
                $this->Flash->error(__d('expenses', 'The bank statement could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('bankStatement'));

        return null;
    }

    /**
     * Delete method.
     *
     * @param string|null $id BankStatement id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $bankStatement = $this->BankStatements->get($id);
        $this->Authorization->authorize($bankStatement);

        if ($this->BankStatements->delete($bankStatement)) {
            $this->Flash->success(__d('expenses', 'The bank statement has been deleted.'));
        } else {
            $this->Flash->error(__d('expenses', 'The bank statement could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'index']);
    }
}
