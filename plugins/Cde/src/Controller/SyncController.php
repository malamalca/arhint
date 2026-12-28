<?php
declare(strict_types=1);

namespace Cde\Controller;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\Validation\Validation;
use Cde\Lib\SyncPlan;
use Throwable;

/**
 * Machine endpoint for a scheduled DSM task. Browser sessions confer no permissions here.
 */
class SyncController extends AppController
{
    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['exchange']);
        $this->Authorization->skipAuthorization();
        $this->FormProtection->setConfig('unlockedActions', ['exchange']);
    }

    /**
     * Fetch desired access or acknowledge the exact snapshot that was processed.
     */
    public function exchange(string $company): Response
    {
        $request = $this->getRequest();
        $request->allowMethod(['get', 'post']);
        $key = Validation::uuid($company) ? SyncPlan::key($company) : null;
        $token = $request->getHeaderLine('X-Cde-Token');
        if (
            !$request->is('https') || !$key || strlen($token) < 32 ||
            !hash_equals($key, hash('sha256', $token))
        ) {
            throw new ForbiddenException();
        }
        $response = $this->getResponse()->withType('json')->withHeader('Cache-Control', 'no-store');
        try {
            $sync = new SyncPlan();
            $plan = $sync->company($company);
            if ($request->is('get')) {
                return $response->withStringBody(json_encode($plan, JSON_THROW_ON_ERROR));
            }
            $reports = json_decode((string)$request->getBody(), true);
            if (!is_array($reports) || !$sync->acknowledge($plan, $reports)) {
                return $response->withStatus(409)->withStringBody('{"accepted":false}');
            }

            return $response->withStringBody('{"accepted":true}');
        } catch (Throwable) {
            return $response->withStatus(503)->withStringBody('{"available":false}');
        }
    }
}
