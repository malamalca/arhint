<?php
declare(strict_types=1);

namespace Crm\Controller;

use Cake\Core\Configure;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Log\Log;
use Crm\Lib\ContactsMerge;
use Crm\Model\Entity\Contact;
use RuntimeException;
use SoapClient;
use SoapFault;

/**
 * Contacts Controller
 *
 * @property \Crm\Model\Table\ContactsTable $Contacts
 */
class ContactsController extends AppController
{
    /**
     * Index method
     *
     * @return void
     */
    public function index(): void
    {
        $filter = [];

        $filter['kind'] = strtoupper($this->getRequest()->getQuery('kind', 'T'));
        if (!in_array($filter['kind'], ['T', 'C'])) {
            $filter['kind'] = 'T';
        }

        $request = $this->getRequest();
        $term = $request->getQuery('term', $request->getQuery('search', ''));
        $filter['search'] = trim((string)$request->getData('search', $term));
        if (mb_strlen($filter['search']) < 2) {
            $filter['search'] = '';
        }
        $filter['id'] = $request->getQuery('id');
        $params = $this->Contacts->filter($filter, $this->getCurrentUser()->company_id);

        $query = $this->Authorization->applyScope($this->Contacts->find())
            ->select(['id', 'kind', 'title', 'job', 'descript', 'syncable', 'Companies.id', 'Companies.title'])
            ->select($this->Contacts->getAssociation('PrimaryAddresses'))
            ->where($params['conditions'])
            ->contain(['ContactsEmails', 'ContactsPhones', 'PrimaryAddresses', 'Companies'])
            ->orderBy($params['order']);

        $contacts = $this->paginate($query, ['limit' => 20]);

        $this->set(compact('contacts', 'filter'));

        $this->viewBuilder()->setOption('serialize', ['contacts']);
    }

    /**
     * View method
     *
     * @param string $id Contact id.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function view(string $id): void
    {
        $contact = $this->Contacts->get($id, contain: [
            'ContactsEmails', 'ContactsPhones', 'ContactsAddresses', 'ContactsAccounts', 'Companies']);

        $this->Authorization->authorize($contact, 'view');

        $employees = $this->Contacts->find()
            ->where(['Contacts.company_id' => $id, 'Contacts.owner_id' => $contact->owner_id])
            ->contain(['PrimaryEmails', 'PrimaryPhones'])
            ->all();

        $this->set(compact('contact', 'employees'));
    }

    /**
     * Edit method.
     *
     * @param string|null $id Contact id.
     * @return \Cake\Http\Response|null Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?string $id = null)
    {
        if ($id) {
            /** @var \Crm\Model\Entity\Contact $contact */
            $contact = $this->Contacts->get($id, contain: ['Companies',
                'PrimaryAddresses', 'PrimaryAccounts', 'PrimaryEmails', 'PrimaryPhones']);
        } else {
            /** @var \Crm\Model\Entity\Contact $contact */
            $contact = $this->Contacts->newEmptyEntity();
            $contact->owner_id = $this->getCurrentUser()->get('company_id');
            $contact->kind = strtoupper($this->getRequest()->getQuery('kind', 'T'));
            if (!in_array($contact->kind, ['T', 'C'])) {
                $contact->kind = 'T';
            }

            $contact->primary_address = $this->Contacts->ContactsAddresses->newEmptyEntity();
            $contact->primary_account = $this->Contacts->ContactsAccounts->newEmptyEntity();
            $contact->primary_email = $this->Contacts->ContactsEmails->newEmptyEntity();
            $contact->primary_phone = $this->Contacts->ContactsPhones->newEmptyEntity();
        }

        $this->Authorization->authorize($contact);

        if ($this->getRequest()->is(['post', 'put'])) {
            if ($this->saveContact($contact, $this->getRequest()->getData())) {
                if ($this->getRequest()->is('ajax')) {
                    return $this->getResponse()
                        ->withType('application/json')
                        ->withStringBody((string)json_encode($contact));
                }

                $this->Flash->success(__d('crm', 'Contact has been saved.'));

                return $this->redirect(['action' => 'view', $contact->id, '?' => ['kind' => $contact->kind]]);
            }

            $this->Flash->error(__d('crm', 'Unable to save your contact.'));
        }

        $this->set(compact('contact'));

        return null;
    }

    /** @param array<string, mixed> $data */
    private function saveContact(Contact $contact, array $data): bool
    {
        $details = [
            'primary_email' => ['PrimaryEmails', 'email'],
            'primary_phone' => ['PrimaryPhones', 'no'],
            'primary_address' => ['PrimaryAddresses', 'street'],
            'primary_account' => ['PrimaryAccounts', 'iban'],
        ];
        $associated = [];
        $remove = [];
        foreach ($details as $property => [$alias, $field]) {
            $current = $contact->get($property);
            $id = (string)($current->id ?? '');
            $removeId = $data['remove_' . $property] ?? null;
            if ($removeId) {
                if ($id === '' || (string)$removeId !== $id) {
                    return false;
                }
                $remove[$alias] = $current;
                unset($data[$property]);
                continue;
            }
            if (!isset($data[$property])) {
                continue;
            }
            if (!is_array($data[$property]) || (string)($data[$property]['id'] ?? $id) !== $id) {
                return false;
            }
            if (trim((string)($data[$property][$field] ?? '')) === '') {
                if ($id !== '') {
                    $this->Flash->error(__d('crm', 'Select Remove this entry to delete a saved value.'));

                    return false;
                }
                unset($data[$property]);
                continue;
            }
            unset($data[$property]['contact_id']);
            $data[$property]['primary'] = true;
            $associated[$alias] = ['validate' => 'contact', 'associated' => []];
        }

        $this->Contacts->patchEntity($contact, $data, [
            'fields' => [
                'kind', 'name', 'surname', 'title', 'tax_no', 'mat_no', 'tax_status',
                'descript', 'company_id', 'job', 'syncable', ...array_keys($details),
            ],
            'associated' => $associated,
        ]);
        if ($contact->hasErrors()) {
            return false;
        }

        if ($remove) {
            $contact->setDirty('title', true);
        }
        $saved = $this->Contacts->getConnection()->transactional(function () use ($contact, $remove, $associated) {
            foreach ($remove as $alias => $entry) {
                $relation = $this->Contacts->getAssociation($alias);
                if (!$relation->getTarget()->delete($entry, ['_primary' => false])) {
                    $this->Flash->error(__d('crm', 'This entry is used in a mailing list.'));

                    return false;
                }
            }

            return (bool)$this->Contacts->save($contact, ['associated' => array_keys($associated)]);
        });
        if ($saved) {
            foreach (array_keys($remove) as $alias) {
                unset($contact->{$this->Contacts->getAssociation($alias)->getProperty()});
            }
        }

        return $saved;
    }

    /**
     * Shows what will be deleted together with the contact.
     *
     * @param string $id Contact id.
     * @return void
     */
    public function confirmDelete(string $id): void
    {
        $contact = $this->Contacts->get($id);
        $this->Authorization->authorize($contact, 'delete');
        $dependencies = (new ContactsMerge($this->Contacts))->dependencies($id);
        $this->set(compact('contact', 'dependencies'));
    }

    /**
     * Delete method
     *
     * @param string|null $id Project Constructions id.
     * @return mixed Redirects to index.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function delete(?string $id = null): mixed
    {
        /** @var \Crm\Model\Entity\Contact $contact */
        $contact = $this->Contacts->get($id);

        $this->Authorization->authorize($contact);

        if ((new ContactsMerge($this->Contacts))->dependencies($contact->id)) {
            return $this->redirect(['action' => 'confirmDelete', $contact->id]);
        }

        if ($this->Contacts->delete($contact)) {
            $this->Flash->success(__d('crm', 'The contact been deleted.'));

            return $this->redirect(['action' => 'index', '?' => ['kind' => $contact->kind]]);
        } else {
            $this->Flash->error(__d('crm', 'The contact could not be deleted. Please, try again.'));

            return $this->redirect(['action' => 'view', $id]);
        }
    }

    /**
     * Merge method. Step 1 selects two contacts, step 2 picks the kept contact and field values,
     * POST merges contacts.
     *
     * @return \Cake\Http\Response|null
     */
    public function merge(): ?Response
    {
        $request = $this->getRequest();

        $kind = strtoupper((string)$request->getQuery('kind', $request->getData('kind', 'T')));
        if (!in_array($kind, ['T', 'C'])) {
            $kind = 'T';
        }

        $idA = (string)$request->getData('contact_a', $request->getQuery('contact_a', ''));
        $idB = (string)$request->getData('contact_b', $request->getQuery('contact_b', ''));

        $contain = ['Companies', 'ContactsEmails', 'ContactsPhones', 'ContactsAddresses', 'ContactsAccounts'];

        /** @var \Crm\Model\Entity\Contact|null $contactA */
        $contactA = $idA ? $this->Contacts->find()->where(['Contacts.id' => $idA])->contain($contain)->first() : null;
        /** @var \Crm\Model\Entity\Contact|null $contactB */
        $contactB = $idB ? $this->Contacts->find()->where(['Contacts.id' => $idB])->contain($contain)->first() : null;

        if (($idA && !$contactA) || ($idB && !$contactB)) {
            throw new NotFoundException(__d('crm', 'Contact does not exist.'));
        }

        foreach ([$contactA, $contactB] as $contact) {
            if ($contact) {
                $this->Authorization->authorize($contact, 'merge');
                if (in_array($contact->kind, ['T', 'C'], true)) {
                    $kind = $contact->kind;
                }
            }
        }
        if (!$contactA && !$contactB) {
            $this->Authorization->skipAuthorization();
        }

        $merger = new ContactsMerge($this->Contacts);
        $step = 1;

        // suggest a pair of potential duplicates; the user confirms it with "Next"
        $suggested = false;
        if (!$contactA && !$contactB) {
            $pair = $merger->findDuplicates((string)$this->getCurrentUser()->get('company_id'), $kind);
            if ($pair) {
                $contactA = $merger->getContact($pair[0]);
                $contactB = $merger->getContact($pair[1]);
                $suggested = true;
            }
        }

        if ($contactA && $contactB && !$suggested) {
            $error = $merger->validate($contactA, $contactB);
            if ($error) {
                $this->Flash->error($error);
            } else {
                $step = 2;
            }
        }

        if ($step == 2 && $request->is(['post', 'put'])) {
            $keepId = (string)$request->getData('keep');
            if (!in_array($keepId, [$contactA->id, $contactB->id], true)) {
                throw new NotFoundException(__d('crm', 'Invalid contact to keep.'));
            }
            [$keep, $remove] = $keepId === $contactA->id ? [$contactA, $contactB] : [$contactB, $contactA];

            /** @var array<string, string> $sources */
            $sources = array_filter(
                (array)$request->getData('fields'),
                fn($source) => in_array($source, [$contactA->id, $contactB->id], true),
            );

            try {
                if (!$request->getData('confirm')) {
                    throw new RuntimeException(__d('crm', 'Please confirm the merge.'));
                }
                $merger->merge($keep, $remove, $sources, $this->getCurrentUser()->get('id'));
                $this->Flash->success(__d('crm', 'Contacts have been merged.'));

                return $this->redirect(['action' => 'view', $keep->id, '?' => ['kind' => $keep->kind]]);
            } catch (RuntimeException $e) {
                if (get_class($e) === RuntimeException::class) {
                    // validation errors of ContactsMerge
                    $this->Flash->error($e->getMessage());
                } else {
                    Log::error(sprintf('Merging contacts %s into %s failed: %s', $remove->id, $keep->id, $e));
                    $this->Flash->error(__d(
                        'crm',
                        'Contacts could not be merged: {0}',
                        strtok(trim($e->getMessage()), "\n"),
                    ));
                }
            }
        }

        $fields = ContactsMerge::fields($kind);

        $this->set(compact('step', 'kind', 'contactA', 'contactB', 'fields', 'suggested'));

        return null;
    }

    /**
     * Autocomplete emails method
     *
     * @return object
     * @throws \Cake\Http\Exception\NotFoundException When no ajax call.
     */
    public function autocompleteEmail(): object
    {
        if ($this->getRequest()->is('ajax') || Configure::read('debug')) {
            $searchTerm = (string)$this->getRequest()->getQuery('term');

            $data = [];

            if (strlen($searchTerm) > 0) {
                $conditions = [
                    'OR' => [
                        'Contacts.title LIKE' => '%' . $searchTerm . '%',
                        'c.email LIKE' => '%' . $searchTerm . '%',
                    ],
                ];

                $kind = $this->getRequest()->getQuery('kind');
                if (!empty($kind)) {
                    $conditions['Contacts.kind'] = $kind;
                }

                $query = $this->Authorization->applyScope($this->Contacts->find(), 'index')
                    ->select($this->Contacts)
                    ->select(['Contacts__email' => 'c.email'])
                    ->where($conditions)
                    ->orderBy('title')
                    ->join([
                        'table' => 'contacts_emails',
                        'alias' => 'c',
                        'type' => 'INNER',
                        'conditions' => [
                            'c.contact_id = Contacts.id',
                        ],
                    ])
                    ->limit(50);
                $contacts = $query->all();

                foreach ($contacts as $c) {
                    $data[] = ['id' => $c->id, 'text' => $c->email, 'value' => $c->email, 'client' => $c];
                }
            } else {
                $this->Authorization->skipAuthorization();
            }

            $response = $this->getResponse()
                ->withType('application/json')
                ->withStringBody((string)json_encode($data));

            return $response;
        } else {
            throw new NotFoundException(__d('crm', 'Invalid Request'));
        }
    }

    /**
     * admin_autocomplete method
     *
     * @return object
     * @throws \Cake\Http\Exception\NotFoundException When no ajax call.
     */
    public function autocomplete(): object
    {
        if ($this->getRequest()->is('ajax') || Configure::read('debug')) {
            $searchTerm = (string)$this->getRequest()->getQuery('term');

            $data = [];

            if ($searchTerm) {
                $conditions = [
                    'Contacts.title LIKE' => '%' . $searchTerm . '%',
                ];

                $kind = $this->getRequest()->getQuery('kind');
                if (!empty($kind)) {
                    $conditions['Contacts.kind'] = $kind;
                }

                if ($this->getRequest()->getQuery('detailed')) {
                    $query = $this->Authorization->applyScope($this->Contacts->find(), 'index')
                        ->select()
                        ->where($conditions)
                        ->orderBy('title')
                        ->contain(['PrimaryAddresses', 'PrimaryAccounts', 'PrimaryEmails', 'PrimaryPhones'])
                        ->limit(50);
                    $contacts = $query->all();

                    foreach ($contacts as $c) {
                        $data[] = [
                            'id' => $c->id,
                            'text' => $c->title,
                            'label' => $c->title,
                            'value' => $c->title,
                            'client' => $c,
                        ];
                    }
                } elseif ($this->getRequest()->getQuery('full')) {
                    $query = $this->Authorization->applyScope($this->Contacts->find(), 'index')
                        ->select()
                        ->where($conditions)
                        ->orderBy('title')
                        ->contain(['ContactsAddresses', 'ContactsAccounts', 'ContactsEmails', 'ContactsPhones'])
                        ->limit(50);
                    $contacts = $query->all();

                    foreach ($contacts as $c) {
                        $data[] = [
                            'id' => $c->id,
                            'text' => $c->title,
                            'label' => $c->title,
                            'value' => $c->title,
                            'client' => $c,
                        ];
                    }
                } else {
                    $result = $this->Authorization->applyScope($this->Contacts->find(), 'index')
                        ->select()
                        ->where($conditions)
                        ->orderBy('title')
                        ->limit(50)
                        ->all()
                        ->combine('id', 'title')
                        ->toArray();

                    foreach ($result as $k => $c) {
                        $data[] = ['id' => $k, 'text' => $c, 'label' => $c, 'value' => $c];
                    }
                }
            } else {
                $this->Authorization->skipAuthorization();
            }

            $response = $this->getResponse()
                ->withType('application/json')
                ->withStringBody((string)json_encode($data));

            return $response;
        } else {
            throw new NotFoundException(__d('crm', 'Invalid Request'));
        }
    }

    /**
     * setSyncable method
     *
     * @param string $id Contacts id.
     * @param bool $syncable Syncable flag.
     * @return \Cake\Http\Response|null
     */
    public function setSyncable(string $id, bool $syncable): ?Response
    {
        if ($this->getRequest()->is('ajax')) {
            if (!empty($id)) {
                /** @var \Crm\Model\Entity\Contact $contact */
                $contact = $this->Contacts->get($id);

                $this->Authorization->authorize($contact, 'edit');

                $contact->syncable = $syncable;
                $this->Contacts->save($contact);

                return $this->response;
            }
        }
        throw new NotFoundException(__d('crm', 'Invalid ajax call or contact does not exist.'));
    }

    /**
     * inetis method
     *
     * @param string $ddv VAT number.
     * @return mixed Response.
     */
    public function inetis(string $ddv): mixed
    {
        $this->Authorization->skipAuthorization();

        $search = ['iskalni_niz' => $ddv];
        $data = [];

        try {
            $client = new SoapClient('http://ddv.inetis.com/Iskalnik.asmx?WSDL');

            $result = $client->Isci($search);
            if (isset($result->IsciResult->anyType)) {
                $result = $result->IsciResult->anyType->enc_value;

                $street = $result->xmlNaslov;
                $zip = '';
                $city = '';

                $postPos = mb_strrpos($street, ', ');
                if ($postPos !== false) {
                    $zip = mb_substr($street, $postPos + 2, 4);
                    $city = mb_substr($street, $postPos + 6);
                    $street = mb_substr($street, 0, $postPos);
                }

                /** @var \Crm\Model\Entity\Contact $c */
                $c = $this->Contacts->newEntity([
                    'title' => $result->xmlNaziv,
                    'mat_no' => $result->xmlMaticnaStevilka,
                    'tax_no' => $result->xmlDavcnaStevilka,
                    'tax_status' => $result->xmlPlacnikDDV,
                ]);

                $c->primary_address = $this->Contacts->ContactsAddresses->newEntity([
                    'street' => $street,
                    'zip' => $zip,
                    'city' => $city,
                    'country' => 'Slovenija',
                    'country_code' => 'SI',
                ]);

                $racun = null;
                if (isset($result->xmlTransakcijskiRacuni)) {
                    if (is_array($result->xmlTransakcijskiRacuni)) {
                        $racun = $result->xmlTransakcijskiRacuni[0]->xmlTransakcijskiRacun;
                    } else {
                        $racun = $result->xmlTransakcijskiRacuni->xmlTransakcijskiRacun;
                    }
                }

                $c->primary_account = null;
                if ($racun) {
                    if (is_array($racun)) {
                        $racun = reset($racun);
                    }
                    $bban = strtr($racun->xmlTRR, ['-' => '']);
                    $bankId = substr($bban, 0, 2);
                    $banks = Configure::read('Crm.banks');
                    $bic = isset($banks[$bankId]) ? $banks[$bankId]['bic'] : null;
                    $bank = isset($banks[$bankId]) ? $banks[$bankId]['name'] : null;

                    $c->primary_account = $this->Contacts->ContactsAccounts->newEntity([
                        'iban' => 'SI56' . $bban,
                        'bic' => $bic,
                        'bank' => $bank,
                    ]);
                }

                $data = $c;
            }

            $response = $this->getResponse()
                ->withType('application/json')
                ->withStringBody((string)json_encode($data));

            return $response;
        } catch (SoapFault $e) {
            throw new NotFoundException(__d('crm', 'Soap call failed'));
        }
    }
}
