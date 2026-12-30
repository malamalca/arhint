<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\User;
use App\Service\UserAccess;
use App\Service\UserProperties;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use InvalidArgumentException;

/**
 * Users Controller
 *
 * @property \App\Model\Table\UsersTable $Users
 * @method \Cake\Datasource\Paging\PaginatedInterface<int, mixed> paginate($object = null, array $settings = [])
 */
class UsersController extends AppController
{
    /**
     * BeforeFilter method.
     *
     * @param \Cake\Event\EventInterface $event Cake Event object.
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        $this->Authentication->allowUnauthenticated(['login', 'reset', 'changePassword', 'avatar']);

        if ($this->getRequest()->getParam('action') == 'login') {
            $this->FormProtection->setConfig('validate', false);
        }
    }

    /**
     * This method will display login form
     *
     * @return \Cake\Http\Response|null
     */
    public function login(): ?Response
    {
        $this->Authorization->skipAuthorization();

        $result = $this->Authentication->getResult();

        // regardless of POST or GET, redirect if user is logged in
        if ($result && $result->isValid()) {
            /** @var \App\Model\Entity\User $user */
            $user = $this->Authentication->getIdentity();

            // A page that sent the user to log in (e.g. the OAuth consent of an AI assistant) comes first;
            // the user's own start page only when no page asked for the login.
            $redirect = $this->Authentication->getLoginRedirect() ?: $user->login_redirect;
            if (empty($redirect)) {
                $redirect = '/';
            }

            return $this->redirect($redirect);
        }

        // display error if user submitted and authentication failed
        if ($this->getRequest()->is(['post']) && (!$result || $result->isValid() !== true)) {
            $this->Flash->error('Invalid username or password');
        }

        return null;
    }

    /**
     * Logout method
     *
     * @return \Cake\Http\Response|null
     */
    public function logout(): ?Response
    {
        $this->Authorization->skipAuthorization();
        $this->Authentication->logout();

        return $this->redirect('/');
    }

    /**
     * Reset method
     *
     * @return \Cake\Http\Response|null
     */
    public function reset(): ?Response
    {
        $this->Authorization->skipAuthorization();

        if ($this->getRequest()->is('post')) {
            /** @var \App\Model\Entity\User|null $user */
            $user = $this->Users->find()
                ->select()
                ->where(['email' => $this->getRequest()->getData('email')])
                ->first();

            if ($user) {
                $user->reset_key = uniqid();
                if ($this->Users->save($user)) {
                    $this->Users->sendResetEmail($user);
                    $this->Flash->success(__('An email with password reset instructions has been sent.'));
                }
            } else {
                $this->Flash->error(__('No user with specified email has been found.'));
            }
        }

        return null;
    }

    /**
     * Change users password
     *
     * @param string $resetKey Auto generated reset key.
     * @return \Cake\Http\Response|null
     */
    public function changePassword(?string $resetKey = null): ?Response
    {
        $this->Authorization->skipAuthorization();

        if (!$resetKey) {
            throw new NotFoundException(__('Reset key does not exist.'));
        }

        /** @var \App\Model\Entity\User $user */
        $user = $this->Users->find()
            ->select()
            ->where(['reset_key' => $resetKey])
            ->first();

        if ($user == null) {
            throw new NotFoundException(__('User does not exist.'));
        }

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $this->Users->patchEntity($user, $this->getRequest()->getData(), ['validate' => 'resetPassword']);
            $user->passwd = $this->getRequest()->getData('passwd');

            if (!$user->getErrors() && $this->Users->save($user)) {
                $this->Flash->success(__('Password has been changed.'));
                $this->redirect('/');
            } else {
                $this->Flash->error(__('Please verify that the information is correct.'));
            }
        }

        $this->set(compact('user'));

        return null;
    }

    /**
     * Index method
     *
     * @return \Cake\Http\Response|null
     */
    public function index(): ?Response
    {
        $q = $this->Authorization->applyScope($this->Users->find())
            ->orderBy('name');

        $filter = $this->Users->filter($q, $this->getRequest());
        $users = $q->all();

        $this->set(compact('users', 'filter'));

        return null;
    }

    /**
     * View method
     *
     * @param string|null $id User id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function view(?string $id = null): ?Response
    {
        $user = $this->Users->get($id);

        $this->Authorization->authorize($user);

        if ($this->getCurrentUser()->can('edit', $user)) {
            $access = new UserAccess($this->Users, $user);
            $assignments = [];
            foreach (UserAccess::groups() as $kind => $label) {
                $assignments[$kind] = $access->assigned($kind);
            }
            $this->set('assignments', $assignments);
        }
        $this->set('user', $user);

        return null;
    }

    /** The picker searches available items. Selecting one opens its own protected form. */
    public function assignment(string $id, string $kind, ?string $targetId = null): ?Response
    {
        $user = $this->Users->get($id);
        $this->Authorization->authorize($user, 'edit');
        $access = new UserAccess($this->Users, $user);
        $request = $this->getRequest();
        if ($targetId === null) {
            $request->allowMethod('get');
            $term = $request->getQuery('q', '');
            $items = $access->suggestions($kind, is_string($term) ? trim($term) : '');

            return $this->getResponse()->withType('json')->withStringBody(json_encode($items, JSON_THROW_ON_ERROR));
        }

        $request->allowMethod(['get', 'post']);
        $target = $access->resource($kind, $targetId);
        $member = null;
        $disciplines = [];
        if ($kind === 'project') {
            $members = $access->members();
            $member = $target->link_id ? $members->get($target->link_id) :
                $members->newEntity(['project_id' => $targetId, 'user_id' => $id]);
            $disciplines = $members->disciplinesFor($targetId);
        }
        if ($request->is('post')) {
            if ($member !== null) {
                $data = $request->getData();
                if (empty($data['cde_role'])) {
                    $data['cde_discipline'] = null;
                    $data['cde_stages'] = [];
                }
                $access->members()->patchEntity($member, $data, [
                    'fields' => ['cde_role', 'cde_discipline', 'cde_stages'], 'associated' => [],
                ]);
            }
            if ($access->grant($kind, $targetId, $member)) {
                $this->Flash->success(__('Access saved.'));
                if ($request->is('ajax')) {
                    return $this->getResponse()->withType('json')->withStringBody('{"saved":true}');
                }

                return $this->redirect(['action' => 'view', $id, '#' => $kind]);
            }
            $this->set('failed', true);
        }
        $this->set(compact('user', 'kind', 'target', 'member', 'disciplines'));

        return null;
    }

    /** Remove an explicit user assignment. */
    public function revoke(string $id, string $kind, string $targetId): ?Response
    {
        $this->getRequest()->allowMethod('post');
        $user = $this->Users->get($id);
        $this->Authorization->authorize($user, 'edit');
        (new UserAccess($this->Users, $user))->revoke($kind, $targetId);
        $this->Flash->success(__('Assignment removed.'));
        if ($this->getRequest()->is('ajax')) {
            return $this->getResponse()->withType('json')->withStringBody('{"saved":true}');
        }

        return $this->redirect(['action' => 'view', $id, '#' => $kind]);
    }

    /**
     * Immediatelly login as specified user
     *
     * @param string $id User id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function loginAs(string $id): ?Response
    {
        $user = $this->Users->get($id);
        $this->Authorization->authorize($user, 'edit');
        $this->Authentication->setIdentity($user);

        return $this->redirect('/');
    }

    /**
     * Edit method
     *
     * @param string|null $id User id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function edit(?string $id = null): ?Response
    {
        if ($id) {
            $user = $this->Users->get($id);
        } else {
            /** @var \App\Model\Entity\User $user  */
            $user = $this->Users->newEmptyEntity();
            $user->company_id = $this->getCurrentUser()->get('company_id');
            $user->privileges = 15;
            $user->active = true;
        }

        $this->Authorization->authorize($user);
        $access = new UserAccess($this->Users, $user);
        $privileges = UserAccess::privileges();
        if (!$user->isNew() && !isset($privileges[$user->privileges])) {
            $privileges = [$user->privileges => UserAccess::role($user)] + $privileges;
        }
        $properties = UserProperties::forEditor($user->properties);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $data = $this->getRequest()->getData();
            $fields = ['name', 'email', 'username', 'active', 'privileges', 'login_redirect', 'email_hourly'];
            if (($data['passwd'] ?? '') !== '') {
                $fields[] = 'passwd';
            }
            $this->Users->patchEntity($user, array_intersect_key($data, array_flip($fields)));
            if (!isset($privileges[$user->privileges])) {
                $user->setError('privileges', __('Invalid access selection.'));
            }
            if ($user->isNew() && empty($user->passwd)) {
                $user->setError('passwd', __('Must not be empty.'));
            }
            if (($data['passwd'] ?? '') !== ($data['repeat_passwd'] ?? '')) {
                $user->setError('repeat_passwd', __('Passwords do not match.'));
            }
            if (array_key_exists('properties', $data) && $data['properties'] !== $properties) {
                try {
                    $user->properties = UserProperties::fromEditor($data['properties'], $user->properties);
                    $properties = $data['properties'];
                } catch (InvalidArgumentException $exception) {
                    $user->setError('properties', $exception->getMessage());
                    $properties = is_string($data['properties']) ? $data['properties'] : '';
                }
            }
            if (array_key_exists('modules', $data)) {
                $access->setModules($data['modules']);
            }
            if ($this->Users->save($user)) {
                $this->Flash->success(__('The user has been saved.'));

                return $this->redirect(['action' => 'view', $user->id]);
            }
            $this->Flash->error(__('The user could not be saved. Please, try again.'));
        }

        $this->set(compact('user', 'privileges', 'properties'));

        return null;
    }

    /**
     * Properties method is for users editing their own data.
     *
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function properties(): ?Response
    {
        $user = $this->Users->get($this->getCurrentUser()->get('id'));

        $this->Authorization->authorize($user);

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            // Build AI assistant config from individual form fields and merge into properties JSON.
            $aiConfig = $this->buildAiConfig($user);
            $requestData = $this->getRequest()->getData();

            // Merge or remove ai_assistant into the properties JSON before patching.
            if (!empty($requestData['properties'])) {
                $properties = json_decode($requestData['properties'], true) ?? [];
            } else {
                $properties = $user->properties !== null ? (json_decode($user->properties, true) ?? []) : [];
            }

            // Only store ai_assistant when a provider other than 'none' is selected.
            if ($aiConfig['provider'] !== 'none') {
                $properties['ai_assistant'] = $aiConfig;
            } else {
                unset($properties['ai_assistant']);
            }
            $requestData['properties'] = json_encode($properties);

            $requestData['id'] = $user->id;
            $user = $this->Users->patchEntity($user, $requestData, [
                'validate' => 'properties',
                'fields' => ['email', 'login_redirect', 'email_hourly', 'properties'],
            ]);

            $avatarFile = $requestData['avatar_file'] ?? null;
            if ($avatarFile) {
                if ($avatarFile->getError() == UPLOAD_ERR_OK) {
                    $avatarData = (string)file_get_contents($avatarFile->getStream()->getMetadata('uri'));
                    $user->avatar = base64_encode($avatarData);
                }
                if ($avatarFile->getError() == UPLOAD_ERR_NO_FILE) {
                    unset($user->avatar);
                    $user->setDirty('avatar', false);
                }
            }

            if (empty($requestData['passwd'])) {
                unset($user->passwd);
            } else {
                $user->passwd = $requestData['passwd'];
            }

            if ($this->Users->save($user)) {
                $this->Flash->success(__('Properties have been saved.'));

                return $this->redirect(['action' => 'view', $user->id]);
            }
            $this->Flash->error(__('Properties could not be saved. Please, try again.'));
        }

        // Prefill AI config for the form.
        $aiConfig = $this->getAiConfig($user);
        $this->set(compact('user', 'aiConfig'));

        return null;
    }

    /**
     * Parse existing ai_assistant config from user properties.
     *
     * @param \App\Model\Entity\User $user User entity.
     * @return array<string, mixed> AI config array with defaults.
     */
    protected function getAiConfig(User $user): array
    {
        $aiAssistant = $user->getProperty('ai_assistant');

        return [
            'provider' => is_object($aiAssistant) ? ($aiAssistant->provider ?? 'local') : 'local',
            'url' => is_object($aiAssistant) ? ($aiAssistant->url ?? '') : '',
            'model' => is_object($aiAssistant) ? ($aiAssistant->model ?? '') : '',
            'api_key' => is_object($aiAssistant) ? ($aiAssistant->api_key ?? '') : '',
            'native_tool_calls' => is_object($aiAssistant) ? (bool)($aiAssistant->native_tool_calls ?? false) : false,
        ];
    }

    /**
     * Build AI assistant config from form data.
     *
     * @param \App\Model\Entity\User $user User entity.
     * @return array<string, mixed> AI config array.
     */
    protected function buildAiConfig(User $user): array
    {
        $requestData = $this->getRequest()->getData();
        $provider = (string)($requestData['ai_provider'] ?? 'none');

        if ($provider === 'openai') {
            return [
                'provider' => 'openai',
                'model' => 'gpt-5.6-terra',
                'api_key' => (string)($requestData['ai_api_key'] ?? ''),
                'native_tool_calls' => true,
            ];
        }

        if ($provider === 'local') {
            return [
                'provider' => 'local',
                'url' => (string)($requestData['ai_url'] ?? ''),
                'model' => (string)($requestData['ai_model'] ?? ''),
                'api_key' => (string)($requestData['ai_api_key'] ?? ''),
                'native_tool_calls' => !empty($requestData['ai_native_tool_calls']),
            ];
        }

        return [
            'provider' => 'none',
        ];
    }

    /**
     * Delete method
     *
     * @param string|null $id User id.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['get']);
        $user = $this->Users->get($id);
        $this->Authorization->authorize($user);

        if ($this->Users->delete($user)) {
            $this->Flash->success(__('The user has been deleted.'));
        } else {
            $this->Flash->error(__('The user could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * Avatar method
     *
     * @param string|null $id User id.
     * @return \Cake\Http\Response
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function avatar(?string $id = null): Response
    {
        if (!empty($id)) {
            $user = $this->Users->get($id);
            $this->Authorization->authorize($user, 'view');

            $imageData = $user->getAvatarImage();
        } else {
            $this->Authorization->skipAuthorization();
        }

        if (empty($imageData)) {
            $imageData = file_get_contents(constant('WWW_ROOT') . 'img' . DS . 'avatar.png');
        }

        $response = $this->getResponse()
            ->withStringBody((string)$imageData)
            ->withType('png')
            ->withCache('-1 day', '+30 days');

        return $response;
    }
}
