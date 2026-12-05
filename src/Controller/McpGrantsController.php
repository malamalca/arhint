<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\McpGrant;
use App\Service\Exception\McpGrantException;
use App\Service\McpGrantService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Router;
use function Cake\I18n\__;

/**
 * "Connections with AI assistants": the MCP
 * grants of the user with their revocation, and a personal token for
 * Claude Code or development.
 */
class McpGrantsController extends AppController
{
    /**
     * The page exists only while the MCP server is on.
     *
     * @param \Cake\Event\EventInterface<\App\Controller\AppController> $event Event.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When the MCP server is off.
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        if (!Configure::read('Mcp.enabled')) {
            throw new NotFoundException();
        }
    }

    /**
     * The grants of the user and the form for a personal token.
     *
     * @return void
     */
    public function index(): void
    {
        $query = $this->Authorization->applyScope($this->fetchTable('McpGrants')->find(), 'index');
        $grants = $query->contain(['McpClients'])->orderBy(['McpGrants.created' => 'DESC'])->all();
        $this->set(['grants' => $grants]);
    }

    /**
     * Create a grant with a personal token; the token is shown once.
     *
     * @return \Cake\Http\Response|null
     */
    public function add(): ?Response
    {
        $this->request->allowMethod('post');
        $this->Authorization->skipAuthorization();
        $service = new McpGrantService();
        try {
            $grant = $service->create(
                $this->getCurrentUser(),
                (string)$this->request->getData('label'),
                null,
                (string)$this->request->getData('scope', McpGrant::SCOPE_WRITE),
            );
        } catch (McpGrantException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['action' => 'index']);
        }
        $this->set([
            'token' => $service->personalToken($grant),
            'grant' => $grant,
            'endpoint' => rtrim(Router::fullBaseUrl(), '/') . '/mcp',
        ]);

        return $this->render('token');
    }

    /**
     * Revoke a grant and every token of it.
     *
     * @param string $id Grant.
     * @return \Cake\Http\Response|null
     * @throws \Cake\Http\Exception\NotFoundException When the grant is not the user's.
     */
    public function revoke(string $id): ?Response
    {
        $this->request->allowMethod('post');
        $grant = (new McpGrantService())->ofOwner((string)$this->getCurrentUser()->id, $id);
        if ($grant === null) {
            throw new NotFoundException();
        }
        $this->Authorization->authorize($grant, 'delete');
        (new McpGrantService())->revoke($grant);
        $this->Flash->success(__('The connection was revoked.'));

        return $this->redirect(['action' => 'index']);
    }
}
