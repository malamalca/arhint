<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Http\Response;
use Documents\Lib\TravelDistance;
use Documents\Lib\TravelSettlement;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * TravelOrdersMileages Controller
 *
 * @property \Documents\Model\Table\TravelOrdersMileagesTable $TravelOrdersMileages
 */
class TravelOrdersMileagesController extends AppController
{
    /**
     * Edit method
     *
     * @param string|null $id TravelOrdersMileage id.
     * @return \Cake\Http\Response|null
     */
    public function edit(?string $id = null): ?Response
    {
        if (empty($id)) {
            $mileage = $this->TravelOrdersMileages->newEmptyEntity();
            $mileage->travel_order_id = $this->getRequest()->getQuery('travel_order_id')
                ?? $this->getRequest()->getData('travel_order_id');
        } else {
            $mileage = $this->TravelOrdersMileages->get($id);
        }

        $this->Authorization->authorize($mileage);

        if ($mileage->isNew() && $this->getRequest()->is('get')) {
            $order = $this->TravelOrdersMileages->TravelOrders->get($mileage->travel_order_id);
            $mileage->start_time = $order->departure;
            $mileage->end_time = $order->arrival;
            $mileage->price_per_km = Configure::read('Documents.mileageRate') ?? TravelSettlement::mileageRate($order);
            $mileage->road_description = TravelDistance::suggestRoute((string)$order->descript);
        }

        $redirect = $this->getRequest()->getQuery('redirect');

        if ($this->getRequest()->is(['patch', 'post', 'put'])) {
            $fields = ['start_time', 'end_time', 'road_description', 'distance_km', 'price_per_km'];
            $mileage = $this->TravelOrdersMileages->patchEntity($mileage, $this->getRequest()->getData(), [
                'fields' => $fields,
            ]);

            if ($this->TravelOrdersMileages->save($mileage, ['user' => $this->getCurrentUser()])) {
                $this->Flash->success(__d('documents', 'The mileage entry has been saved.'));

                $redirect = $this->getRequest()->getData('redirect') ?: $redirect;
                if ($redirect) {
                    return $this->redirect($redirect);
                }

                return $this->redirect([
                    'plugin' => 'Documents',
                    'controller' => 'TravelOrders',
                    'action' => 'view',
                    $mileage->travel_order_id,
                ]);
            } else {
                $this->Flash->error(__d('documents', 'The mileage entry could not be saved. Please, try again.'));
            }
        }

        $distanceEnabled = $this->routeKey() !== '';
        $this->set(compact('mileage', 'redirect', 'distanceEnabled'));

        return null;
    }

    /**
     * Suggest the driving distance for the supplied route.
     */
    public function distance(string $id): Response
    {
        $this->getRequest()->allowMethod(['post']);
        $mileage = $this->TravelOrdersMileages->newEmptyEntity();
        $mileage->travel_order_id = $id;
        $this->Authorization->authorize($mileage, 'edit');
        $key = $this->routeKey();
        $route = $this->getRequest()->getData('route');
        $response = $this->getResponse()->withType('json')->withHeader('Cache-Control', 'no-store');
        try {
            if (!$key || !is_string($route)) {
                throw new RuntimeException();
            }
            $result = (new TravelDistance(new Client(), $key))->calculate($route);
        } catch (InvalidArgumentException $exception) {
            $result = ['error' => $exception->getMessage()];
            $response = $response->withStatus(422);
        } catch (Throwable) {
            $result = ['error' => __d('documents', 'Route unavailable. Check the stops or enter kilometres manually.')];
            $response = $response->withStatus(503);
        }

        return $response->withStringBody(json_encode($result, JSON_THROW_ON_ERROR));
    }

    /**
     * Support existing installations that only have the environment variable set.
     */
    private function routeKey(): string
    {
        return trim((string)Configure::read('ORS_API_KEY', env('ORS_API_KEY', '')));
    }

    /**
     * Delete method
     *
     * @param string|null $id TravelOrdersMileage id.
     * @return \Cake\Http\Response|null
     */
    public function delete(?string $id = null): ?Response
    {
        $this->getRequest()->allowMethod(['post', 'delete']);
        $mileage = $this->TravelOrdersMileages->get($id);
        $this->Authorization->authorize($mileage);

        $redirect = $this->getRequest()->getQuery('redirect');

        if ($this->TravelOrdersMileages->delete($mileage, ['user' => $this->getCurrentUser()])) {
            $this->Flash->success(__d('documents', 'The mileage entry has been deleted.'));
        } else {
            $this->Flash->error(__d('documents', 'The mileage entry could not be deleted. Please, try again.'));
        }

        if ($redirect) {
            return $this->redirect($redirect);
        }

        return $this->redirect([
            'plugin' => 'Documents',
            'controller' => 'TravelOrders',
            'action' => 'view',
            $mileage->travel_order_id,
        ]);
    }
}
