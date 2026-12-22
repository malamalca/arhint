<?php
declare(strict_types=1);

namespace Documents\Controller;

use Cake\Http\Client;
use Cake\Http\Response;
use Documents\Lib\TravelDistance;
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

        $distanceEnabled = (bool)env('ORS_API_KEY', '');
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
        $key = trim((string)env('ORS_API_KEY', ''));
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
     * Delete method
     *
     * @param string|null $id TravelOrdersMileage id.
     * @return \Cake\Http\Response|null
     */
    public function delete(?string $id = null): ?Response
    {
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
