<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;

/**
 * DocumentsLinks Controller
 *
 * @property \Documents\Model\Table\DocumentsLinksTable $DocumentsLinks
 */
class DocumentsLinksController extends AppController
{
    /**
     * BeforeFilter event handler
     *
     * @param \Cake\Event\EventInterface $event Event interface
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if (in_array($this->getRequest()->getParam('action'), ['link'])) {
            $this->FormProtection->setConfig('unlockedFields', ['document_id', 'model']);
        }
    }

    /** Require edit access to each document participating in a link. */
    private function authorizeTarget(string $model, string $id): void
    {
        $target = $this->DocumentsLinks->target($model, $id);
        if (!$target) {
            throw new NotFoundException();
        }
        $this->Authorization->authorize($target, 'edit');
    }

    /** Create both memberships as a pair. */
    public function link(string $model, string $documentId): ?Response
    {
        $this->authorizeTarget($model, $documentId);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $this->authorizeTarget(
                (string)$this->getRequest()->getData('model'),
                (string)$this->getRequest()->getData('document_id'),
            );
            if (
                (bool)$this->DocumentsLinks->two(
                    $model,
                    $documentId,
                    $this->getRequest()->getData('model'),
                    $this->getRequest()->getData('document_id'),
                )
            ) {
                $this->Flash->success(__d('documents', 'Documents have been successfully linked.'));

                $referer = $this->getRequest()->getData('referer');

                return $this->redirect(!empty($referer) ? $referer : ['action' => 'index']);
            } else {
                $this->Flash->error(__d('documents', 'The link could not be established. Please, try again.'));
            }
        }

        return null;
    }

    /**
     * Delete method
     *
     * @param string $documentId Documents id.
     * @param string $id Documents Link id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function delete(string $documentId, string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $documentsLink = $this->DocumentsLinks->get($id);
        $members = $this->DocumentsLinks->find()->where(['link_id' => $documentsLink->link_id])->all();
        $bound = false;
        foreach ($members as $member) {
            $this->authorizeTarget($member->model, $member->document_id);
            $bound = $bound || $member->document_id === $documentId;
        }
        if (!$bound) {
            throw new NotFoundException();
        }

        if ($this->DocumentsLinks->delete($documentsLink)) {
            $this->Flash->success(__d('documents', 'The documents link has been deleted.'));
        } else {
            $this->Flash->error(__d('documents', 'The documents link could not be deleted. Please, try again.'));
        }

        return $this->redirect($this->getRequest()->referer() ?? ['action' => 'index']);
    }
}
