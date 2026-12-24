<?php
declare(strict_types=1);

namespace Marketing\Controller;

use Cake\Http\Response;
use Marketing\Model\Entity\MarketingProvider;

/**
 * Sending providers with their credentials (stored encrypted) and rate limits.
 *
 * @property \Marketing\Model\Table\MarketingProvidersTable $MarketingProviders
 */
class ProvidersController extends AppController
{
    /**
     * @var string|null
     */
    protected ?string $defaultTable = 'Marketing.MarketingProviders';

    /**
     * @return void
     */
    public function index(): void
    {
        $search = trim((string)$this->getRequest()->getQuery('q', ''));
        $providers = $this->MarketingProviders->find()
            ->where(['owner_id' => $this->ownerId()])
            ->orderBy(['is_default' => 'DESC', 'title' => 'ASC', 'id' => 'ASC']);
        if ($search !== '') {
            $providers->where(['title LIKE' => '%' . addcslashes($search, '%_\\') . '%']);
        }
        $providers = $this->paginate($providers);

        $this->set(compact('providers'));
    }

    /**
     * Credentials come in `credentials[<kind>][<field>]`; an empty secret field keeps the stored secret.
     *
     * @param string|null $id Provider id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        $kind = (string)$this->getRequest()->getQuery('kind', MarketingProvider::SES);
        /** @var \Marketing\Model\Entity\MarketingProvider $provider */
        $provider = $id
            ? $this->MarketingProviders->find()->where(['id' => $id, 'owner_id' => $this->ownerId()])->firstOrFail()
            : $this->MarketingProviders->newEntity(
                ['kind' => $kind, 'active' => true] + (MarketingProvider::LIMITS[$kind] ?? []),
                ['validate' => false],
            );

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $data = (array)$this->getRequest()->getData();
            $provider = $this->MarketingProviders->patchEntity($provider, $data, [
                'fields' => ['title', 'kind', 'per_second', 'per_hour', 'per_day', 'is_default', 'active'],
            ]);
            if ($provider->isNew()) {
                $provider->owner_id = $this->ownerId();
            }
            $provider->setCredentials($this->credentials(
                $provider,
                (array)($data['credentials'][$provider->kind] ?? []),
            ));

            if ($this->MarketingProviders->save($provider)) {
                $this->Flash->success(__d('marketing', 'The provider has been saved.'));

                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error(__d('marketing', 'The provider could not be saved. Please, try again.'));
        }

        $credentials = $provider->credentials();
        $this->set(compact('provider', 'credentials'));

        return null;
    }

    /**
     * Credentials of the provider's kind from the form; empty secrets keep their stored value.
     *
     * @param \Marketing\Model\Entity\MarketingProvider $provider Provider.
     * @param array<string, mixed> $input Form values.
     * @return array<string, string>
     */
    private function credentials(MarketingProvider $provider, array $input): array
    {
        // Secrets of another kind are not kept when the kind changes.
        $stored = $provider->isDirty('kind') ? [] : $provider->credentials();
        $credentials = [];
        foreach (MarketingProvider::FIELDS[$provider->kind] ?? [] as $name => $field) {
            $value = (string)($input[$name] ?? '');
            if (empty($field['secret'])) {
                $value = trim($value);
            }
            if (!empty($field['secret']) && $value === '') {
                $value = $stored[$name] ?? '';
            }
            $credentials[$name] = $value;
        }

        return $credentials;
    }

    /**
     * @param string $id Provider id.
     * @return \Cake\Http\Response|null
     */
    public function delete(string $id): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $provider = $this->MarketingProviders->find()
            ->where(['id' => $id, 'owner_id' => $this->ownerId()])
            ->firstOrFail();
        if ($this->MarketingProviders->delete($provider)) {
            $this->Flash->success(__d('marketing', 'The provider has been deleted.'));
        } else {
            $errors = $provider->getError('id');
            $this->Flash->error((string)(reset($errors) ?: __d('marketing', 'The provider could not be deleted.')));
        }

        return $this->redirect(['action' => 'index']);
    }
}
