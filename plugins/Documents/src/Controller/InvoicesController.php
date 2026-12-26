<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Core\Plugin;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Documents\Form\InvoiceImportForm;
use Documents\Lib\EslogInvoiceBuilder;
use Documents\Lib\InvoiceImports;
use Documents\Lib\InvoicesExport;
use Documents\Lib\InvoicesExportEracuni;
use DOMDocument;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;

/**
 * Invoices Controller
 *
 * @property \Documents\Model\Table\InvoicesTable $Invoices
 * @property \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters
 */
class InvoicesController extends BaseDocumentsController
{
    /**
     * @var string $documentsScope
     */
    public string $documentsScope = 'Invoices';

    /**
     * BeforeFilter event handler
     *
     * @param \Cake\Event\EventInterface $event Event interface
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if (in_array($this->getRequest()->getParam('action'), ['edit', 'editPreview'])) {
            $this->FormProtection->setConfig(
                'unlockedFields',
                ['invoices_taxes', 'invoices_items', 'receiver', 'buyer', 'issuer', 'attachments'],
            );
        }

        if ($this->getRequest()->getParam('action') === 'import') {
            // Disable form tampering protection for the file-upload entry point (CSRF still applies).
            $this->FormProtection->setConfig('validate', false);
            // Skip authorization - no entity to authorize, user just needs to be logged in
            $this->Authorization->skipAuthorization();
        }
    }

    /**
     * Index method
     *
     * @return \Cake\Http\Response|null
     */
    public function index(): ?Response
    {
        /** @var \Documents\Model\Entity\DocumentsCounter|\Cake\Http\Response $counter */
        $counter = parent::index();

        if ($counter instanceof Response) {
            return $counter;
        }

        // fetch invoices
        $filter = (array)$this->getRequest()->getQuery();
        $filter['counter'] = $counter->id;
        $filter['order'] = 'Invoices.counter DESC';
        $params = $this->Invoices->filter($filter);

        $query = $this->Authorization->applyScope($this->Invoices->find())
            ->select(['id', 'no', 'counter', 'counter_id', 'dat_issue', 'title', 'net_total', 'total', 'project_id',
                'attachments_count', 'Client.title'])
            ->join([
                'table' => 'documents_clients',
                'alias' => 'Client',
                'type' => 'INNER',
                'conditions' => [
                    'Client.document_id = Invoices.id',
                    'Client.model' => 'Invoice',
                    'Client.kind' => $counter->direction == 'received' ? 'II' : 'IV',
                ],
            ])
            ->where($params['conditions'])
            ->orderBy($params['order']);

        $data = $this->paginate($query);

        $sumQuery = $this->Authorization->applyScope($this->Invoices->find());
        $invoicesTotals = $sumQuery
            ->select([
                'sumTotal' => $sumQuery->func()->sum('Invoices.total'),
                'sumNetTotal' => $sumQuery->func()->sum('Invoices.net_total'),
            ])
            ->join([
                'table' => 'documents_clients',
                'alias' => 'Client',
                'type' => 'INNER',
                'conditions' => [
                    'Client.document_id = Invoices.id',
                    'Client.model' => 'Invoice',
                    'Client.kind' => $counter->direction == 'received' ? 'II' : 'IV',
                ],
            ])
            ->where($params['conditions'])
            ->disableHydration()
            ->first();

        $dateSpan = $this->Invoices->maxSpan($filter['counter']);

        $projects = [];
        if (Plugin::isLoaded('Projects')) {
            /** @var \Projects\Model\Table\ProjectsTable $ProjectsTable */
            $ProjectsTable = TableRegistry::getTableLocator()->get('Projects.Projects');

            $projectsIds = array_filter(array_unique($query->all()->extract('project_id')->toList()));

            $projects = [];
            if (!empty($projectsIds)) {
                $projects = $ProjectsTable->find()
                    ->where(['id IN' => $projectsIds])
                    ->all()
                    ->combine('id', function ($entity) {
                        return $entity;
                    })
                    ->toArray();
            }
        }

        $this->set(compact('data', 'filter', 'dateSpan', 'invoicesTotals', 'projects'));

        return null;
    }

    /**
     * List method
     *
     * @return \Cake\Http\Response|null
     */
    public function list(): ?Response
    {
        $request = new ServerRequest(['url' => $this->getRequest()->getQuery('source')]);
        $sourceRequest = Router::parseRequest($request);

        $filter = [];
        $filter['order'] = $this->getRequest()->getQuery('sort') ? null : 'dat_issue DESC';
        switch ($sourceRequest['plugin']) {
            case 'Projects':
                $filter['project'] = $sourceRequest['pass'][0] ?? null;
                break;
            case 'Crm':
                $filter['contact_id'] = $sourceRequest['pass'][0] ?? null;
                break;
        }
        if (isset($sourceRequest['?']['counter'])) {
            $filter['counter'] = $sourceRequest['?']['counter'];
        }

        $sourceRequest = array_merge($sourceRequest, $sourceRequest['pass']);
        unset($sourceRequest['_matchedRoute']);
        unset($sourceRequest['_route']);
        unset($sourceRequest['pass']);

        $params = $this->Invoices->filter($filter);

        $query = $this->Authorization->applyScope($this->Invoices->find(), 'index')
            ->select(['id', 'no', 'counter', 'counter_id', 'dat_issue', 'title', 'net_total', 'total', 'project_id',
                'attachments_count'])
            ->where($params['conditions'])
            ->orderBy($params['order']);

        $data = $this->paginate($query, ['limit' => 5]);

        $sumQuery = $this->Authorization->applyScope($this->Invoices->find(), 'index');
        $invoicesTotals = $sumQuery
            ->select([
                'sumTotal' => $sumQuery->func()->sum('Invoices.total'),
                'sumNetTotal' => $sumQuery->func()->sum('Invoices.net_total'),
            ])
            ->where($params['conditions'])
            ->disableHydration()
            ->first();

        $subQueryCounters = $this->Authorization->applyScope($this->Invoices->find(), 'index')
            ->select(['Invoices.counter_id'])
            ->distinct(['Invoices.counter_id'])
            ->where($params['conditions']);

        /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCountersTable */
        $DocumentsCountersTable = $this->fetchTable('Documents.DocumentsCounters');
        $counters = $DocumentsCountersTable->find()
            ->where(['id IN' => $subQueryCounters])
            ->orderBy(['title' => 'ASC'])
            ->all()
            ->combine('id', fn($entity) => $entity)
            ->toArray();

        $this->set(compact('data', 'invoicesTotals', 'sourceRequest', 'counters'));

        return null;
    }

    /**
     * View method
     *
     * @param string|null $id Document id.
     * @return \Cake\Http\Response|void
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function view(?string $id = null)
    {
        $containTables = [
            'Issuers', 'Buyers', 'Receivers', 'Logs' => ['Users'],
            'DocumentsCounters', 'InvoicesItems', 'InvoicesTaxes', 'Attachments',
        ];
        if ($this->Invoices->hasAssociation('Projects')) {
            $containTables[] = 'Projects';
        }

        /** @var \Documents\Model\Table\InvoicesTaxConfirmationsTable $TaxConfirmations */
        $TaxConfirmations = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations');
        $this->set('taxConfirmation', $id ? $TaxConfirmations->findForInvoice($id) : null);

        return parent::view($id, $containTables);
    }

    /**
     * (Re)send invoice to tax authority. Already confirmed invoices are never sent twice.
     *
     * @param string|null $id Invoice id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function taxConfirm(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post']);

        $invoice = $this->Invoices->get($id, contain: ['DocumentsCounters']);
        $this->Authorization->authorize($invoice, 'taxConfirm');

        if ($invoice->documents_counter->tax_confirmation && $invoice->documents_counter->direction == 'issued') {
            /** @var \Documents\Model\Table\InvoicesTaxConfirmationsTable $TaxConfirmations */
            $TaxConfirmations = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations');
            $confirmation = $TaxConfirmations->signAndSend(
                (string)$invoice->id,
                (string)$this->getCurrentUser()->get('id'),
            );

            if ($confirmation->isConfirmed()) {
                $this->Flash->success(__d('documents', 'The invoice has been confirmed by tax authority.'));
            } else {
                $this->Flash->error(__d('documents', 'Tax confirmation failed') . ': ' . $confirmation->error_message);
            }
        }

        return $this->redirect(['action' => 'view', $invoice->id]);
    }

    /**
     * Edit method
     *
     * @param string|null $id Document id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        $containTables = [
            'Issuers', 'Buyers', 'Receivers',
            'InvoicesItems', 'InvoicesTaxes', 'Attachments',
        ];

        $document = $this->Invoices->parseRequest($this->getRequest(), $id);

        // for sidebar
        $this->set('currentCounter', $document->documents_counter->id);

        $request = $this->getRequest();
        $imports = new InvoiceImports($request);
        $importToken = $request->is('get')
            ? (string)$request->getQuery('importFromEslog')
            : (string)$request->getData('import_token');
        $pending = null;
        if ($importToken !== '') {
            $this->Authorization->authorize($document, 'edit');
            $pending = $imports->read($importToken, (string)$document->counter_id);
            if (!$document->isNew() || !$pending) {
                $this->Flash->error(__d('documents', 'Import unavailable. Please import the invoice again.'));

                return $this->redirect(['action' => 'import', '?' => ['counter' => $document->counter_id]]);
            }
            if ($request->is('get')) {
                $document = (new EslogInvoiceBuilder())->apply(
                    $document,
                    $pending['data'],
                    (string)$this->getCurrentUser()->get('company_id'),
                );
            } else {
                $document->prepaid = max(0, round((float)($pending['data']['invoice']['paid_amount'] ?? 0), 2));
                if ($pending['pdf'] && !$request->getData('remove_import_pdf')) {
                    $path = $pending['pdf']['path'];
                    if (dirname($path) !== TMP . 'import_pdf' || !is_readable($path)) {
                        $this->Flash->error(__d('documents', 'PDF unavailable. Please import the invoice again.'));

                        return $this->redirect(['action' => 'import', '?' => ['counter' => $document->counter_id]]);
                    }
                    $file = new UploadedFile(
                        new Stream($path, 'r'),
                        (int)filesize($path),
                        UPLOAD_ERR_OK,
                        $pending['pdf']['name'],
                        'application/pdf',
                    );
                    $attachments = (array)$request->getData('attachments');
                    $attachments[] = ['model' => 'Invoice', 'filename' => $file];
                    $this->setRequest($request->withData('attachments', $attachments));
                }
            }
        }

        $projects = [];
        if (Plugin::isLoaded('Projects')) {
            /** @var \Projects\Model\Table\ProjectsTable $ProjectsTable */
            $ProjectsTable = TableRegistry::getTableLocator()->get('Projects.Projects');
            $projectsQuery = $this->Authorization->applyScope($ProjectsTable->find(), 'index');
            $projects = $ProjectsTable->findForOwner($this->getCurrentUser()->company_id, $projectsQuery);
        }

        /** @var \Documents\Model\Table\VatsTable $VatsTable */
        $VatsTable = TableRegistry::getTableLocator()->get('Documents.Vats');
        $vatLevels = $VatsTable->levels($this->getCurrentUser()->get('company_id'));

        $importPdfName = $pending['pdf']['name'] ?? null;
        $this->set(compact('vatLevels', 'projects', 'importPdfName', 'importToken'));

        if ($id && $this->Invoices->locked($id)) {
            $this->Authorization->authorize($document, 'edit');
            $this->set(compact('document'));
            $this->viewBuilder()->setTemplate('edit_metadata');
            if ($request->is(['post', 'put', 'patch'])) {
                $this->Invoices->patchEntity($document, $request->getData(), [
                    'fields' => ['project_id', 'internal_note'], 'associated' => [],
                ]);
                if ($this->Invoices->save($document, ['associated' => []])) {
                    return $this->redirect(['action' => 'view', $id]);
                }
                $this->Flash->error(__d('documents', 'The document could not be saved. Please, try again.'));
            }

            return null;
        }
        $result = parent::edit($document, $containTables);
        if ($pending && $result && !$document->isNew() && !$document->hasErrors()) {
            $imports->discard($importToken);
        }

        return $result;
    }

    /**
     * Render an invoice preview from the submitted form.
     *
     * @param array<mixed> $args Arguments
     * @return \Cake\Http\Response|null
     */
    public function editPreview(array ...$args): ?Response
    {
        $invoice = $this->Invoices->parseRequest($this->getRequest(), $this->getRequest()->getData('id'));
        $assocModels = ['InvoicesTaxes', 'InvoicesItems', 'Attachments', 'Issuers', 'Buyers', 'Receivers'];

        return parent::editPreview([$invoice, $assocModels]);
    }

    /**
     * Import an invoice from an uploaded file (single entry point for XML and PDF).
     *
     * GET: Show the upload form.
     * POST: Detect the file type — an eSlog 2.0 XML is parsed directly, a PDF is converted to
     * eSlog 2.0 XML with AI first — then prefill the invoice edit form. For PDFs the original
     * file is attached to the invoice once it is saved.
     *
     * @return \Cake\Http\Response|null
     */
    public function import(): ?Response
    {
        $counterId = (string)$this->getRequest()->getQuery('counter');
        if (empty($counterId)) {
            $this->Flash->error(__d('documents', 'Counter ID is required.'));

            return $this->redirect(['action' => 'index']);
        }

        $form = new InvoiceImportForm($this->getRequest());

        if ($this->getRequest()->is('post')) {
            $data = $this->getRequest()->getData();
            $data['counter_id'] = $counterId;

            if ($form->execute($data)) {
                if (!$form->clientExists) {
                    // Show prompt to create new client
                    $this->set('counterId', $counterId);
                    $this->set('importToken', $form->importToken);
                    $this->set('missingClientTaxNo', $form->missingClientInfo['tax_no'] ?? '');
                    $this->set('missingClientTitle', $form->missingClientInfo['title'] ?? '');
                    $this->viewBuilder()->setTemplate('import_new_client');

                    return null;
                }

                // Redirect to edit with prefilled data. A PDF import also attaches the original
                // file once the invoice is saved.
                $message = $form->pdf !== null
                    ? __d(
                        'documents',
                        'Invoice imported. The uploaded PDF will be attached when you save the invoice.',
                    )
                    : __d('documents', 'Invoice imported successfully.');
                $this->Flash->success($message);

                return $this->redirect([
                    'action' => 'edit',
                    '?' => ['counter' => $counterId, 'importFromEslog' => $form->importToken],
                ]);
            }

            // Surface AI/extraction failures to the user (validation errors render inline).
            if ($form->aiError !== null) {
                $this->Flash->error($form->aiError);
            }
        }

        $this->set('counterId', $counterId);
        $this->set('form', $form);

        return null;
    }

    /**
     * Validate method
     *
     * @param string|null $id Document id.
     * @param string $kind XML kind as of eslog20, eslog, sepa,..
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function validate(?string $id, string $kind = 'sepa'): ?Response
    {
        if (!in_array($kind, ['sepa', 'eslog', 'eslog20'])) {
            die('Invalid extension!');
        }
        $filter = ['id' => $id];

        $Exporter = new InvoicesExport();

        $invoice = $Exporter->find($filter)->first();
        $this->Authorization->authorize($invoice, 'view');

        $data = $Exporter->export($kind, [$invoice]);

        $xml = new DOMDocument();
        $xml->loadXml($data);

        switch ($kind) {
            case 'sepa':
                $xsd = Plugin::path('Documents') . 'webroot' . DS . 'schema' . DS . 'pain.001.001.03.xsd';
                break;
            case 'eslog':
                $xsd = Plugin::path('Documents') . 'webroot' . DS . 'schema' . DS . 'eSLOG_1-6_EnostavniRacun.xsd';
                break;
            //case 'eslog20':
            default:
                $xsd = Plugin::path('Documents') . 'webroot' . DS . 'schema' . DS . 'eSLOG20_INVOIC_v200.xsd';
        }

        $errors = [];

        libxml_use_internal_errors(true);

        if (!$xml->schemaValidate($xsd)) {
            $errors = libxml_get_errors();

            libxml_clear_errors();
        }

        $this->set(compact('errors', 'id'));

        return null;
    }

    /**
     * report method
     *
     * @return \Cake\Http\Response|void
     */
    public function exportEracuni()
    {
        $this->Authorization->skipAuthorization();

        if (!empty($this->getRequest()->getQuery('kind'))) {
            /** @var array<string, mixed> $filter */
            $filter = $this->getRequest()->getQuery();

            if ($filter['kind'] == 'span') {
                unset($filter['month']);
                $filter['start'] = $filter['start'];
                $filter['end'] = $filter['end'];
            } else {
                unset($filter['start']);
                unset($filter['end']);
                $filter['month'] = $filter['year'] . '-' . str_pad($filter['month'], 2, '0', STR_PAD_LEFT);
                unset($filter['year']);
            }

            $params = array_merge_recursive(
                ['conditions' => [
                    'DocumentsCounters.active' => true,
                ],
                'contain' => ['DocumentsCounters', 'InvoicesItems', 'InvoicesTaxes']],
                $this->{$this->documentsScope}->filter($filter),
            );
            $data = $this->Authorization->applyScope($this->{$this->documentsScope}->find(), 'index')
                ->where($params['conditions'])
                ->contain($params['contain'])
                ->orderBy(['DocumentsCounters.title', 'Invoices.no'])
                ->all();

            $report = new InvoicesExportEracuni();
            $report->export($data);
        }

        /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
        $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counters = $DocumentsCounters->rememberForUser(
            $this->getCurrentUser()->id,
            $this->Authorization->applyScope($DocumentsCounters->find(), 'index'),
            $this->documentsScope,
        )->combine('id', 'title');

        $this->set(compact('counters'));
    }
}
