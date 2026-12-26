<?php
declare(strict_types=1);

namespace Crm\Controller;

use Cake\Core\Configure;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Cake\Mailer\MailerAwareTrait;
use Cake\ORM\TableRegistry;
use Crm\Lib\AdremaDelivery;
use Crm\Model\Entity\AdremasContact;

/**
 * Adremas Controller
 *
 * @property \Crm\Model\Table\AdremasTable $Adremas
 */
class AdremasController extends AppController
{
    use MailerAwareTrait;

    /**
     * Index method
     *
     * @return \Cake\Http\Response|void
     */
    public function index()
    {
        $query = $this->Authorization->applyScope($this->Adremas->find())
            ->contain(['Projects']);

        if ($this->getRequest()->getQuery('project')) {
            $query->where(['Adremas.project_id' => $this->getRequest()->getQuery('project')]);
        }

        $adremas = $this->paginate($query, [
            'limit' => 20,
            'order' => ['Adremas.created' => 'DESC'],
        ]);

        /** @var \Projects\Model\Table\ProjectsTable $ProjectsTable */
        $ProjectsTable = TableRegistry::getTableLocator()->get('Projects.Projects');
        $projectsQuery = $this->getCurrentUser()->applyScope('index', $ProjectsTable->find());
        $projects = $ProjectsTable->findForOwner($this->getCurrentUser()->company_id, $projectsQuery);

        $this->set(compact('adremas', 'projects'));
    }

    /**
     * Edit method
     *
     * @param string|null $id Adrema id.
     * @return mixed Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit(?string $id = null)
    {
        if ($id) {
            $adrema = $this->Adremas->get($id);
        } else {
            $adrema = $this->Adremas->newEmptyEntity();
            $adrema->owner_id = $this->getCurrentUser()->get('company_id');
        }

        $this->Authorization->authorize($adrema);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            /** @var \Crm\Model\Entity\Adrema $adrema */
            $data = $this->getRequest()->getData();
            if (($data['kind'] ?? $adrema->kind) === 'labels') {
                $data['kind_type'] = $data['kind_type_label'] ?? $adrema->kind_type;
            }
            $adrema = $this->Adremas->patchEntity($adrema, $data, [
                'fields' => ['title', 'kind', 'kind_type', 'project_id'],
                'associated' => [],
            ]);

            $sourceId = (string)$this->getRequest()->getQuery('adrema');
            if ($sourceId !== '') {
                $this->Authorization->authorize($this->Adremas->get($sourceId), 'view');
            }
            $saved = $this->Adremas->getConnection()->transactional(function () use ($adrema, $sourceId) {
                return $this->Adremas->save($adrema)
                    && ($sourceId === '' || $this->Adremas->copyAddresses($sourceId, $adrema->id));
            });
            if ($saved) {
                $this->Flash->success(__d('crm', 'The adrema has been saved.'));

                return $this->redirect(['action' => 'adremaFields', $adrema->id]);
            } else {
                $this->Flash->error(__d('crm', 'The adrema could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('adrema'));
    }

    /**
     * adremaFields method
     *
     * @param string $id Adrema id.
     * @return mixed Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function adremaFields(string $id)
    {
        $adrema = $this->Adremas->get($id);
        $this->Authorization->authorize($adrema, 'edit');

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $adrema = $this->Adremas->patchEntity($adrema, $this->getRequest()->getData(), [
                'fields' => ['data'],
                'associated' => [],
            ]);
            if ($this->Adremas->save($adrema)) {
                $this->Flash->success(__d('crm', 'Adrema\'s fields have been saved.'));

                return $this->redirect(['action' => 'view', $adrema->id]);
            } else {
                $this->Flash->error(__d('crm', 'The adrema\'s fields could not be saved. Please, try again.'));
            }
        }

        $this->set(compact('adrema'));
    }

    /**
     * View method
     *
     * @param string|null $id Adrema id.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function view(?string $id = null)
    {
        $adrema = $this->Adremas->get($id, contain: ['Attachments', 'FormAttachments']);
        $this->Authorization->authorize($adrema);

        if ($this->getRequest()->getQuery('tab', 'addresses') === 'addresses') {
            $this->set('addresses', TableRegistry::getTableLocator()->get('Crm.AdremasContacts')
                ->find()
                ->where(['adrema_id' => $adrema->id])
                ->contain(['Contacts', 'ContactsAddresses', 'ContactsEmails'])
                ->orderBy(['AdremasContacts.id' => 'ASC'])
                ->all());
        }
        if ($this->getRequest()->getQuery('tab') === 'logs') {
            $this->set('logs', $this->paginate(
                TableRegistry::getTableLocator()->get('App.Logs')->find()->where([
                    'model' => 'Adrema',
                    'foreign_id' => $adrema->id,
                ])->contain(['Users']),
                ['limit' => 20, 'order' => ['Logs.created' => 'DESC']],
            ));
        }

        $this->set(compact('adrema'));
    }

    /**
     * Delete method
     *
     * @param string|null $id Adrema id.
     * @return mixed Redirects to index.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function delete(?string $id = null)
    {
        $adrema = $this->Adremas->get($id);
        $this->Authorization->authorize($adrema);

        if ($this->Adremas->delete($adrema)) {
            $this->Flash->success(__d('crm', 'The adrema has been deleted.'));
        } else {
            $this->Flash->error(__d('crm', 'The adrema could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'index']);
    }

    /** Display the exact recipients before a separate, protected POST. */
    public function email(string $adremaId): ?Response
    {
        $request = $this->getRequest();
        $request->allowMethod(['get', 'post']);
        $adrema = $this->Adremas->get($adremaId, contain: ['Attachments', 'FormAttachments']);
        $this->Authorization->authorize($adrema, 'send');
        $addresses = $this->Adremas->AdremasContacts->find()
            ->where(['AdremasContacts.adrema_id' => $adrema->id])
            ->contain(['Contacts', 'ContactsAddresses', 'ContactsEmails', 'Attachments'])
            ->orderBy(['AdremasContacts.id' => 'ASC'])->all()->toList();

        $delivery = new AdremaDelivery($this->Adremas->getConnection());
        $statuses = $delivery->statuses($adrema);
        $simulate = (bool)Configure::read('debug');
        $complete = $addresses && !in_array('sending', $statuses, true);
        foreach ($addresses as $address) {
            $email = $address->deliveryAddress();
            $complete = $complete && ($statuses[$email] ?? '') === 'sent';
        }
        $preview = hash('sha256', json_encode([$adrema, $addresses, $simulate], JSON_THROW_ON_ERROR));
        if ($request->is('post')) {
            if ($request->getData('preview') !== $preview) {
                $this->Flash->error(__d('crm', 'The mailing changed. Review it again.'));
            } elseif ($request->getData('action') === 'restart' && $complete && !$simulate) {
                $this->Adremas->updateAll(
                    ['mail_batch' => $adrema->mail_batch + 1],
                    ['id' => $adrema->id, 'mail_batch' => $adrema->mail_batch],
                );
            } elseif ($request->getData('action') === 'send' && !$complete) {
                $user = $this->getCurrentUser();
                $errors = $delivery->send($adrema, $addresses, function ($action, $row) use ($user, $adrema) {
                    $this->getMailer('Crm.Crm', ['user' => $user])->send($action, [$user, $row, $adrema]);
                }, $simulate);
                if ($errors) {
                    $this->Flash->error(implode(' ', $errors));
                } elseif ($simulate) {
                    $this->Flash->success(__d('crm', 'Simulation finished. No email was sent.'));
                }
            }

            return $this->redirect(['action' => 'email', $adremaId]);
        }
        $errors = $delivery->errors($adrema, $addresses);
        $this->set(compact('adrema', 'addresses', 'errors', 'statuses', 'complete', 'simulate', 'preview'));

        return null;
    }

    /**
     * Export label
     *
     * @param string $adremaId Adrema id.
     * @return void
     */
    public function labels(string $adremaId)
    {
        /** @var \Crm\Model\Entity\Adrema $adrema */
        $adrema = $this->Adremas->get($adremaId);
        $this->Authorization->authorize($adrema, 'view');

        if ($adrema->kind !== 'labels' || !isset(Configure::read('Crm.labelTemplates')[$adrema->kind_type])) {
            throw new BadRequestException(__d('crm', 'Invalid label template.'));
        }

        if ($adrema->kind_type === 'slo_povratnica') {
            $sender = $this->fetchTable('Crm.Contacts')->get($this->getCurrentUser()->company_id, contain: [
                'PrimaryAddresses',
            ]);
            $this->set(compact('sender'));
        }

        $settings = Configure::read('Crm.labels.' . $adrema->kind_type);
        unset($settings['form']);
        unset($settings['address']);

        // must be tcpdf because of the way the labels are constructed
        Configure::write('Pdf.pdfEngine', 'TCPDF');

        $this->viewBuilder()->setClassName('Pdf');
        $this->viewBuilder()->setOptions($settings);
        $this->viewBuilder()->setTemplate($adrema->kind_type);

        /** @var \Crm\Model\Table\AdremasContactsTable $AdremasContactsTable */
        $AdremasContactsTable = TableRegistry::getTableLocator()->get('Crm.AdremasContacts');
        $addresses = $AdremasContactsTable
            ->find()
            ->where(['adrema_id' => $adrema->id])
            ->contain(['Contacts', 'ContactsAddresses', 'ContactsEmails', 'Attachments'])
            ->all();

        foreach ($addresses as $address) {
            if (
                !$address instanceof AdremasContact ||
                !$address->belongsToMailing($adrema) ||
                !$address->contacts_address
            ) {
                throw new BadRequestException(__d('crm', 'Invalid mailing address.'));
            }
        }
        $this->set(compact('addresses', 'adrema'));

        $this->setResponse($this->getResponse()->withType('pdf'));
    }
}
