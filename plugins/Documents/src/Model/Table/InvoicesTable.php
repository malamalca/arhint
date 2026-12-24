<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use App\Lib\DryRun;
use ArrayObject;
use Cake\Core\Plugin;
use Cake\Event\Event;
use Cake\Http\ServerRequest;
use Cake\I18n\Date;
use Cake\Log\Log;
use Cake\ORM\Entity;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\Validation\Validator;
use Documents\Lib\RfReference;
use Documents\Lib\SiReference;
use Documents\Model\Entity\Invoice;
use Throwable;

/**
 * Invoices Model
 *
 * @property \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters
 * @property \Documents\Model\Table\DocumentsClientsTable|\Cake\ORM\Association\HasOne $Buyers
 * @property \Documents\Model\Table\DocumentsClientsTable|\Cake\ORM\Association\HasOne $Issuers
 * @property \Documents\Model\Table\DocumentsClientsTable|\Cake\ORM\Association\HasOne $Receivers
 * @method \Documents\Model\Entity\Invoice get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Documents\Model\Entity\Invoice newEmptyEntity()
 * @method \Documents\Model\Entity\Invoice patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class InvoicesTable extends Table
{
    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        $this->setTable('invoices');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->hasOne('Buyers', [
            'className' => 'Documents\Model\Table\DocumentsClientsTable',
            'foreignKey' => 'document_id',
            'conditions' => ['Buyers.kind' => 'BY'],
            'dependent' => true,
        ]);
        $this->hasOne('Issuers', [
            'className' => 'Documents\Model\Table\DocumentsClientsTable',
            'foreignKey' => 'document_id',
            'conditions' => ['Issuers.kind' => 'II'],
            'dependent' => true,
        ]);
        $this->hasOne('Receivers', [
            'className' => 'Documents\Model\Table\DocumentsClientsTable',
            'foreignKey' => 'document_id',
            'conditions' => ['Receivers.kind' => 'IV'],
            'dependent' => true,
        ]);

        $this->belongsTo('Documents.DocumentsCounters', [
            'foreignKey' => 'counter_id',
        ]);
        $this->hasMany('Documents.InvoicesItems', [
            'foreignKey' => 'invoice_id',
            'dependant' => true,
            'saveStrategy' => 'replace',
        ]);
        $this->hasMany('Documents.InvoicesTaxes', [
            'foreignKey' => 'invoice_id',
            'dependant' => true,
            'saveStrategy' => 'replace',
        ]);
        $this->hasMany('Documents.DocumentsLinks', [
            'foreignKey' => 'document_id',
            'dependant' => true,
        ]);
        $this->hasMany('App.Attachments', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['Attachments.model' => 'Invoice'],
            'dependant' => true,
        ]);
        $this->hasMany('App.Logs', [
            'foreignKey' => 'foreign_id',
            'conditions' => ['Logs.model' => 'Invoice'],
            'dependant' => true,
        ]);
        $this->belongsTo('TplHeaders', [
            'foreignKey' => 'tpl_header_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);
        $this->belongsTo('TplBodies', [
            'foreignKey' => 'tpl_body_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);
        $this->belongsTo('TplFooters', [
            'foreignKey' => 'tpl_footer_id',
            'className' => 'Documents\Model\Table\DocumentsTemplatesTable',
        ]);

        if (Plugin::isLoaded('Projects')) {
            $this->belongsTo('Projects', [
                'foreignKey' => 'project_id',
                'className' => 'Projects\Model\Table\ProjectsTable',
            ]);
        }
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->allowEmptyString('id', 'create')

            ->allowEmptyString('contact_id')
            ->add('counter_id', 'valid', ['rule' => 'uuid'])

            ->requirePresence('counter_id', 'create')
            ->notEmptyString('counter_id')
            //->add('attachments_count', 'valid', ['rule' => 'numeric'])
            //->requirePresence('attachments_count', 'create')
            //->notEmptyString('attachments_count')
            ->add('counter', 'valid', ['rule' => 'numeric'])
            ->allowEmptyString('counter')
            ->allowEmptyString('no')

            ->notEmptyString('title')

            ->scalar('descript')
            ->allowEmptyString('descript')

            ->add('dat_issue', 'valid', ['rule' => 'date'])
            ->notEmptyString('dat_issue')
            ->add('dat_service', 'valid', ['rule' => 'date'])
            ->notEmptyString('dat_service')
            ->add('dat_expire', 'valid', ['rule' => 'date'])
            ->notEmptyString('dat_expire')
            ->add('dat_approval', 'valid', ['rule' => 'date'])
            ->allowEmptyString('dat_approval')

            ->boolean('inversed_tax')
            ->add('net_total', 'valid', ['rule' => 'decimal'])
            ->allowEmptyString('net_total')
            ->add('total', 'valid', ['rule' => 'decimal'])
            ->allowEmptyString('total')

            ->allowEmptyString('pmt_type')
            ->add('pmt_type', 'knownType', [
                'rule' => fn($value) => in_array(strtoupper((string)$value), ['SI', 'RF'], true),
                'message' => __d('documents', 'Payment reference type must be SI or RF.'),
            ])
            ->allowEmptyString('pmt_module')
            ->add('pmt_module', 'knownModel', [
                'rule' => function ($value, $context) {
                    if ($this->isRfReference($context)) {
                        return preg_match('/^\d{2}$/', trim((string)$value)) === 1
                            ? true
                            : __d('documents', 'Reference check digits must be two digits.');
                    }

                    if (!$this->isSiReference($context)) {
                        return true;
                    }

                    return SiReference::normalizeModel((string)$value) !== null
                        ? true
                        : __d('documents', 'Unknown payment reference model.');
                },
            ])
            ->allowEmptyString('pmt_ref')
            ->add('pmt_ref', 'validReference', [
                'rule' => function ($value, $context) {
                    if ($this->isRfReference($context)) {
                        $error = RfReference::validateContent(
                            (string)($context['data']['pmt_module'] ?? ''),
                            (string)$value,
                            !$this->isReceivedDocument($context),
                        );

                        return $error === null ? true : $this->rfReferenceErrorMessage($error);
                    }

                    if (!$this->isSiReference($context)) {
                        return true;
                    }

                    $model = SiReference::normalizeModel((string)($context['data']['pmt_module'] ?? ''));
                    if ($model === null) {
                        return __d('documents', 'Payment reference model is missing or unknown.');
                    }

                    // a reference of a received document is the issuer's, so its check
                    // digits are not verified and cannot keep the document from being saved
                    $error = SiReference::validateContent(
                        $model,
                        (string)$value,
                        !$this->isReceivedDocument($context),
                    );

                    return $error === null ? true : $this->referenceErrorMessage($error);
                },
            ]);

        return $validator;
    }

    /**
     * Type of the validated payment reference (SI, RF or empty).
     *
     * @param array<string, mixed> $context Validation context.
     * @return string
     */
    protected function referenceType(array $context): string
    {
        $data = (array)($context['data'] ?? []);

        return strtoupper(trim((string)($data['pmt_type'] ?? '')));
    }

    /**
     * Checks if validated payment data is a Slovenian reference (SI).
     *
     * @param array<string, mixed> $context Validation context.
     * @return bool
     */
    protected function isSiReference(array $context): bool
    {
        return $this->referenceType($context) === SiReference::PREFIX;
    }

    /**
     * Checks if validated payment data is a creditor reference by ISO 11649 (RF).
     *
     * @param array<string, mixed> $context Validation context.
     * @return bool
     */
    protected function isRfReference(array $context): bool
    {
        return $this->referenceType($context) === RfReference::PREFIX;
    }

    /**
     * Checks if the validated document belongs to a counter of received documents.
     *
     * @param array<string, mixed> $context Validation context.
     * @return bool
     */
    protected function isReceivedDocument(array $context): bool
    {
        $entity = $context['entity'] ?? null;

        return $entity instanceof Invoice && ($entity->documents_counter->direction ?? null) === 'received';
    }

    /**
     * Error message for a broken rule of the Slovenian reference (SI).
     *
     * @param string $error One of the \Documents\Lib\SiReference ERROR_* constants.
     * @return string
     */
    protected function referenceErrorMessage(string $error): string
    {
        return match ($error) {
            SiReference::ERROR_NOT_EMPTY => __d('documents', 'Model 99 is used without a reference.'),
            SiReference::ERROR_CHARS => __d('documents', 'Reference may only contain digits and up to two hyphens.'),
            SiReference::ERROR_LENGTH => __d('documents', 'Reference is limited to {0} characters.', [
                SiReference::MAX_CONTENT_LENGTH,
            ]),
            SiReference::ERROR_DIGITS => __d('documents', 'Reference is limited to {0} digits.', [
                SiReference::MAX_CONTENT_DIGITS,
            ]),
            SiReference::ERROR_PARTS => __d('documents', 'Number of reference parts does not match the model.'),
            SiReference::ERROR_PART_LENGTH => __d(
                'documents',
                'Reference part is limited to {0} digits, model 12 requires exactly {1}.',
                [SiReference::MAX_PART_DIGITS, SiReference::MODEL_12_DIGITS],
            ),
            SiReference::ERROR_LEADING_ZEROS => __d(
                'documents',
                'Second and third reference part are written without leading zeros.',
            ),
            SiReference::ERROR_CHECK_DIGIT => __d('documents', 'Reference check digit is not correct.'),
            default => __d('documents', 'Invalid reference for the selected model.'),
        };
    }

    /**
     * Error message for a broken rule of the creditor reference by ISO 11649 (RF).
     *
     * @param string $error One of the \Documents\Lib\RfReference ERROR_* constants.
     * @return string
     */
    protected function rfReferenceErrorMessage(string $error): string
    {
        return match ($error) {
            RfReference::ERROR_CHARS => __d('documents', 'RF reference may only contain digits and letters.'),
            RfReference::ERROR_LENGTH => __d('documents', 'RF reference is limited to {0} characters.', [
                RfReference::MAX_CONTENT_LENGTH,
            ]),
            RfReference::ERROR_CHECK_DIGITS => __d('documents', 'RF reference check digits are not correct.'),
            default => __d('documents', 'Invalid RF reference.'),
        };
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        //$rules->add($rules->existsIn(['contact_id'], 'Clients'), 'exists', ['errorField' => 'contact_id']);
        $rules->add($rules->existsIn(['counter_id'], 'DocumentsCounters'));
        $rules->add(function (Invoice $invoice) {
            $fields = ['inversed_tax', 'buyer', 'issuer', 'invoices_items', 'invoices_taxes'];
            if (!$invoice->inversed_tax || !array_intersect($fields, $invoice->getDirty())) {
                return true;
            }
            foreach ([$invoice->issuer, $invoice->buyer] as $party) {
                if (!preg_match('/^SI[0-9]{8}$/D', (string)($party->tax_no ?? ''))) {
                    return __d('documents', 'Both seller and buyer need a Slovenian VAT ID (SI and 8 digits).');
                }
            }
            $groups = $invoice->reverseChargeBreakdown();
            if (!$groups || min(array_column($groups, 'percent')) <= 0) {
                return __d('documents', 'Select the applicable VAT rate for every reverse charge line.');
            }

            return true;
        }, 'reverseCharge', ['errorField' => 'inversed_tax']);

        return $rules;
    }

    /**
     * beforeSave method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Documents\Model\Entity\Invoice $invoice Entity object.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function beforeSave(Event $event, Entity $invoice, ArrayObject $options): void
    {
        $toggle = $invoice->isDirty('inversed_tax') && !$invoice->isNew();
        $received = ($invoice->documents_counter->direction ?? null) === 'received';
        if ($invoice->isDirty('invoices_taxes') || ($toggle && $received)) {
            $invoice->net_total = 0;
            $vat = 0;
            foreach ((array)$invoice->invoices_taxes as $tax) {
                $invoice->net_total += $tax->base;
                $vat += round($tax->base * $tax->vat_percent / 100, 2);
            }
            if ($toggle && !$invoice->inversed_tax && !$invoice->isDirty('total')) {
                $invoice->total = round($invoice->net_total + $vat, 2);
            }
        }
        if (!$received && ($invoice->isDirty('invoices_items') || ($toggle && !empty($invoice->invoices_items)))) {
            $invoice->net_total = 0;
            $invoice->total = 0;
            foreach ($invoice->invoices_items as $item) {
                $invoice->net_total += $item->net_total;
                $invoice->total += $item->total;
            }
        }
        if ($invoice->inversed_tax && $invoice->net_total !== null) {
            $invoice->total = round((float)$invoice->net_total, 2);
        }
        $this->linkIssuerContact($invoice);
    }

    /**
     * Links the issuer (supplier) of a received invoice to the CRM contact with its tax number when it was
     * written by hand instead of picked from the CRM. The issuer is saved after the invoice, so setting
     * its contact_id here is stored with it.
     *
     * @param \Cake\ORM\Entity $invoice Invoice.
     * @return void
     */
    protected function linkIssuerContact(Entity $invoice): void
    {
        $issuer = $invoice->get('issuer');
        if (!$issuer instanceof Entity || !empty($issuer->get('contact_id')) || empty($issuer->get('tax_no'))) {
            return;
        }
        $counter = $invoice->get('documents_counter');
        if (!$counter instanceof Entity || $counter->get('id') !== $invoice->get('counter_id')) {
            $counter = $this->DocumentsCounters->find()
                ->select(['id', 'direction'])
                ->where(['id' => $invoice->get('counter_id')])
                ->first();
        }
        if ($counter?->get('direction') !== 'received') {
            return;
        }

        /** @var \Documents\Model\Table\DocumentsClientsTable $Clients */
        $Clients = $this->getAssociation('Issuers')->getTarget();
        $contactId = $Clients->findContactIdByTaxNo((string)$invoice->get('owner_id'), $issuer->get('tax_no'));
        if ($contactId !== null) {
            $issuer->set('contact_id', $contactId);
        }
    }

    /**
     * FURS tax confirmation of newly issued invoices.
     *
     * Runs inside the controller's save transaction; a failed confirmation never fails the save,
     * it is stored on the confirmation record and can be retried from the invoice view. Skipped in a dry run
     * (MCP `dry_run`): the invoice is rolled back, so FURS must not receive its number.
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \Cake\ORM\Entity $invoice Saved invoice.
     * @param \ArrayObject $options Save options.
     * @return void
     */
    public function afterSave(Event $event, Entity $invoice, ArrayObject $options): void
    {
        if (!$invoice->isNew() || empty($invoice->counter_id) || DryRun::active()) {
            return;
        }

        try {
            /** @var \Documents\Model\Entity\DocumentsCounter $counter */
            $counter = $this->DocumentsCounters->get($invoice->counter_id);
            if (!$counter->tax_confirmation || $counter->direction !== 'issued') {
                return;
            }

            $identity = Router::getRequest()?->getAttribute('identity');
            $userId = $identity ? (string)$identity->getIdentifier() : ($invoice->user_id ?: null);

            /** @var \Documents\Model\Table\InvoicesTaxConfirmationsTable $Confirmations */
            $Confirmations = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations');
            $Confirmations->signAndSend($invoice->id, $userId);
        } catch (Throwable $e) {
            Log::error('Tax confirmation failed: ' . $e->getMessage(), 'furs');
        }
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param string $entityId Entity Id.
     * @param string $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(string $entityId, string $ownerId): bool
    {
        return $this->exists(['id' => $entityId, 'owner_id' => $ownerId]);
    }

    /**
     * filter method
     *
     * @param array<string, mixed> $filter Filter data.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = ['conditions' => [], 'contain' => []];

        if (isset($filter['counter'])) {
            $ret['conditions']['Invoices.counter_id'] = $filter['counter'];
        }

        // from-to date
        if (isset($filter['start'])) {
            $filter['start'] = Date::parseDate($filter['start'], 'yyyy-MM-dd');
            if (!empty($filter['start'])) {
                $ret['conditions']['Invoices.dat_issue >='] = $filter['start'];
            }
        }

        if (isset($filter['end'])) {
            $filter['end'] = Date::parseDate($filter['end'], 'yyyy-MM-dd');
            if (!empty($filter['end'])) {
                $ret['conditions']['Invoices.dat_issue <='] = $filter['end'];
            }
        }

        if (isset($filter['month'])) {
            $start = Date::parseDate($filter['month'] . '-01', 'yyyy-MM-dd');
            if (!empty($start)) {
                $ret['conditions']['Invoices.dat_issue >='] = $start;
                $ret['conditions']['Invoices.dat_issue <'] = $start->addMonths(1);
                $filter['start'] = $start;
                $filter['end'] = $start->addMonths(1)->subDays(1);
            }
        }

        if (!empty($filter['expired'])) {
            $expired = Date::parseDate($filter['expired'] . '-01', 'yyyy-MM-dd');
            if (!empty($expired)) {
                $ret['conditions']['Invoices.dat_expire <='] = $expired;
            }
        }

        // override all conditions if Document.id is set
        if (!empty($filter['document'])) {
            $ret['conditions'] = ['Invoices.id' => $filter['document']];
        }
        if (!empty($filter['id'])) {
            $ret['conditions'] = ['Invoices.id' => $filter['id']];
        }

        // manual search
        if (!empty($filter['search']) && ($filter['search'] != '[[search]]')) {
            if (substr($filter['search'], 0, 1) == '#') {
                $ret['conditions'][] = ['Invoices.counter' => substr($filter['search'], 1)];
            } else {
                $ret['conditions'][] = ['OR' => [
                    'Invoices.no LIKE' => '%' . $filter['search'] . '%',
                    'Invoices.title LIKE' => '%' . $filter['search'] . '%',
                    'Client.title LIKE' => '%' . $filter['search'] . '%',
                ]];
            }
        }

        if (!empty($filter['contact_id'])) {
            $matchingDocuments = TableRegistry::getTableLocator()->get('Documents.DocumentsClients')->query()
                ->select(['document_id'])
                ->distinct()
                ->where(['contact_id' => $filter['contact_id']]);
                $ret['conditions'][]['Invoices.id IN'] = $matchingDocuments;
        }

        if (!empty($filter['project'])) {
            $ret['conditions'][]['Invoices.project_id'] = $filter['project'];
        }

        $ret['contain'] = ['Issuers', 'Receivers', 'Buyers'];

        if (isset($filter['sort'])) {
            $ret['order'] = [];
        } else {
            $ret['order'] = $filter['order'] ?? [];
        }

        if (isset($filter['limit'])) {
            $ret['limit'] = $filter['limit'];
        } else {
            $ret['limit'] = null;
        }

        return $ret;
    }

    /**
     * maxSpan method
     *
     * Method returns array
     *
     * @param string $counterId Counter id
     * @return array<string, \Cake\I18n\Date>
     */
    public function maxSpan(string $counterId): array
    {
        $ret = [];

        $query = $this->find();
        $query
            ->select([
                'start' => $query->func()->min('Invoices.dat_issue', ['string']),
                'end' => $query->func()->max('Invoices.dat_issue', ['string']),
            ])
            ->where(['Invoices.counter_id' => $counterId]);
        $ret = $query->firstOrFail()->toArray();

        if (empty($ret['start'])) {
            $ret['start'] = new Date();
        } else {
            $ret['start'] = Date::parseDate($ret['start'], 'yyyy-MM-dd');
        }
        if (empty($ret['end'])) {
            $ret['end'] = new Date();
        } else {
            $ret['end'] = Date::parseDate($ret['end'], 'yyyy-MM-dd');
        }

        return $ret;
    }

    /**
     * parseRequest method
     *
     * @param \Cake\Http\ServerRequest $request Request object
     * @param string|null $id Document id.
     * @return \Documents\Model\Entity\Invoice
     */
    public function parseRequest(ServerRequest $request, ?string $id = null): Invoice
    {
        if (!empty($id)) {
            $invoice = $this->get($id, contain: ['Issuers', 'Buyers', 'Receivers',
                'InvoicesTaxes', 'InvoicesItems', 'DocumentsCounters']);
        } else {
            /** @var \Documents\Model\Table\DocumentsClientsTable $DocumentsClients */
            $DocumentsClients = TableRegistry::getTableLocator()->get('Documents.DocumentsClients');
            /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
            $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');

            $sourceId = $request->getQuery('duplicate');
            if (!empty($sourceId)) {
                // clone
                $invoice = $this->get($sourceId, contain: ['Issuers', 'Buyers', 'Receivers',
                    'InvoicesTaxes', 'InvoicesItems', 'DocumentsCounters']);

                $invoice->setNew(true);
                unset($invoice->id);

                foreach ($invoice->invoices_items as &$item) {
                    $item->setNew(true);
                    unset($item->id);
                    unset($item->document_id);
                }

                foreach ($invoice->invoices_taxes as &$tax) {
                    $tax->setNew(true);
                    unset($tax->id);
                    unset($tax->document_id);
                }

                $invoice->issuer->setNew(true);
                unset($invoice->issuer->id);
                unset($invoice->issuer->document_id);

                $invoice->buyer->setNew(true);
                unset($invoice->buyer->id);
                unset($invoice->buyer->document_id);

                $invoice->receiver->setNew(true);
                unset($invoice->receiver->id);
                unset($invoice->receiver->document_id);

                $counterId = $request->getQuery('counter', $invoice->counter_id);

                $invoice->documents_counter = $DocumentsCounters->get($counterId);

                $invoice->counter_id = $invoice->documents_counter->id;
                $invoice->doc_type = $invoice->documents_counter->doc_type;
            } else {
                // new entity
                $invoice = $this->newEmptyEntity();

                $invoice->owner_id = $request->getAttribute('identity')->get('company_id');

                $invoice->issuer = $DocumentsClients->newEntity(['kind' => 'II']);
                $invoice->receiver = $DocumentsClients->newEntity(['kind' => 'IV']);
                $invoice->buyer = $DocumentsClients->newEntity(['kind' => 'BY']);

                $counterId = $request->getQuery('counter');
                if (empty($counterId)) {
                    $counterId = $request->getData('counter_id');
                }

                $invoice->documents_counter = $DocumentsCounters->get($counterId);

                $invoice->counter_id = $invoice->documents_counter->id;
                $invoice->doc_type = $invoice->documents_counter->doc_type;

                switch ($invoice->documents_counter->direction) {
                    case 'issued':
                        $invoice->issuer->patchWithAuth($request->getAttribute('identity')->getOriginalData());
                        break;
                    case 'received':
                        $invoice->receiver->patchWithAuth($request->getAttribute('identity')->getOriginalData());
                        $invoice->buyer->patchWithAuth($request->getAttribute('identity')->getOriginalData());
                        break;
                }
            }

            $invoice->no = (string)$DocumentsCounters->generateNo($invoice->counter_id);
        }

        return $invoice;
    }
}
