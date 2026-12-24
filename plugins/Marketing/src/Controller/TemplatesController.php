<?php
declare(strict_types=1);

namespace Marketing\Controller;

use Cake\Http\Response;
use Marketing\Lib\CampaignRenderer;
use Marketing\Model\Entity\MarketingCampaign;

/**
 * E-mail templates.
 *
 * @property \Marketing\Model\Table\MarketingTemplatesTable $MarketingTemplates
 */
class TemplatesController extends AppController
{
    /**
     * @var string|null
     */
    protected ?string $defaultTable = 'Marketing.MarketingTemplates';

    /**
     * @return void
     */
    public function index(): void
    {
        $search = trim((string)$this->getRequest()->getQuery('q', ''));
        $templates = $this->MarketingTemplates->find()
            ->where(['owner_id' => $this->ownerId()])
            ->orderBy(['title' => 'ASC', 'id' => 'ASC']);
        if ($search !== '') {
            $templates->where(['title LIKE' => '%' . addcslashes($search, '%_\\') . '%']);
        }
        $templates = $this->paginate($templates);

        $this->set(compact('templates'));
    }

    /**
     * @param string|null $id Template id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $template = $id
            ? $this->MarketingTemplates->find()->where(['id' => $id, 'owner_id' => $this->ownerId()])->firstOrFail()
            : $this->MarketingTemplates->newEntity([
                'body' => '<table style="width:100%;max-width:640px;margin:0 auto"><tr><td>'
                    . '{{content}}</td></tr></table>',
            ], ['validate' => false]);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $template = $this->MarketingTemplates->patchEntity($template, $this->getRequest()->getData(), [
                'fields' => ['title', 'body', 'styles'],
            ]);
            if ($template->isNew()) {
                $template->owner_id = $this->ownerId();
            }
            if ($this->MarketingTemplates->save($template)) {
                $this->Flash->success(__d('marketing', 'The template has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('marketing', 'The template could not be saved. Please, try again.'));
        }

        $this->set(compact('template'));

        return null;
    }

    /**
     * Template with sample content, for the preview frame.
     *
     * @param string $id Template id.
     * @return \Cake\Http\Response
     */
    public function preview(string $id): Response
    {
        /** @var \Marketing\Model\Entity\MarketingTemplate $template */
        $template = $this->MarketingTemplates->find()
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        $campaign = new MarketingCampaign([
            'subject' => __d('marketing', 'Sample subject'),
            'content' => '<h1>' . __d('marketing', 'Sample content') . '</h1><p>Lorem ipsum dolor sit amet.</p>',
        ]);
        $html = (new CampaignRenderer($campaign, $template))
            ->render(['email' => 'janez@example.com', 'name' => 'Janez Novak'], '#')['html'];

        return $this->getResponse()->withType('html')->withStringBody($html)
            ->withHeader('Content-Security-Policy', "script-src 'none'");
    }

    /**
     * @param string $id Template id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $template = $this->MarketingTemplates->find()
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        if ($this->MarketingTemplates->delete($template)) {
            $this->Flash->success(__d('marketing', 'The template has been deleted.'));
        } else {
            $errors = $template->getError('id');
            $this->Flash->error((string)(reset($errors) ?: __d('marketing', 'The template could not be deleted.')));
        }

        return $this->redirect(['action' => 'index']);
    }
}
