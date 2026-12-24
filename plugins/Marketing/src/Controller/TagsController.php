<?php
declare(strict_types=1);

namespace Marketing\Controller;

use Cake\Http\Response;
use Marketing\Model\Entity\MarketingTag;

/**
 * @property \Marketing\Model\Table\MarketingTagsTable $MarketingTags
 */
class TagsController extends AppController
{
    /**
     * @var string|null
     */
    protected ?string $defaultTable = 'Marketing.MarketingTags';

    /**
     * @return void
     */
    public function index(): void
    {
        $search = trim((string)$this->getRequest()->getQuery('q', ''));
        $this->set('tags', $this->paginate($this->MarketingTags->catalogQuery($this->ownerId(), search: $search)));
    }

    /**
     * @param string|null $id Tag ID.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $tag = $id !== null ? $this->owned($id) : $this->MarketingTags->newEmptyEntity();
        if ($tag->isNew()) {
            $tag->owner_id = $this->ownerId();
            $tag->color = MarketingTag::DEFAULT_COLOR;
        }
        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $tag = $this->MarketingTags->patchEntity($tag, $this->getRequest()->getData(), [
                'fields' => ['name', 'color'],
            ]);
            if ($this->MarketingTags->save($tag)) {
                $this->Flash->success(__d('marketing', 'The tag has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('marketing', 'The tag could not be saved.'));
        }
        $this->set(compact('tag'));

        return null;
    }

    /**
     * @param string $id Tag ID.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        if ($this->MarketingTags->delete($this->owned($id))) {
            $this->Flash->success(__d('marketing', 'The tag has been deleted.'));
        } else {
            $this->Flash->error(__d('marketing', 'This tag is still in use.'));
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * @param string $id Tag ID.
     * @return \Marketing\Model\Entity\MarketingTag
     */
    private function owned(string $id): MarketingTag
    {
        /** @var \Marketing\Model\Entity\MarketingTag $tag */
        $tag = $this->MarketingTags->find()->where(['owner_id' => $this->ownerId(), 'id' => $id])->firstOrFail();

        return $tag;
    }
}
