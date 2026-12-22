<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\Routing\Router;

/**
 * Snapshot persisted columns, including the values before the first change of a legacy record.
 * All writers take the same parent lock and append within the ORM transaction.
 */
final class TravelOrderHistory
{
    /**
     * Use the transaction that updates the order.
     */
    public function __construct(private Connection $db)
    {
    }

    /**
     * Read the current version under the parent row lock.
     */
    public function lock(string $id): array
    {
        return $this->db->execute(
            'SELECT * FROM travel_orders WHERE id = ? FOR UPDATE',
            [$id],
        )->fetch('assoc') ?: [];
    }

    /**
     * Append the order, cost lines and attachment references.
     */
    public function record(string $id, string $event, ?string $actor = null): void
    {
        $order = $this->lock($id);
        $data = ['order' => $order];
        foreach (['mileages', 'expenses'] as $name) {
            $data[$name] = $this->db->execute(
                "SELECT * FROM travel_orders_{$name} WHERE travel_order_id = ? ORDER BY id FOR UPDATE",
                [$id],
            )->fetchAll('assoc');
        }
        $data['attachments'] = $this->db->execute(
            'SELECT id, filename, filesize FROM attachments WHERE model = ? AND foreign_id = ? ORDER BY id FOR UPDATE',
            ['TravelOrder', $id],
        )->fetchAll('assoc');
        $this->db->insert('travel_order_history', [
            'travel_order_id' => $id,
            'owner_id' => $order['owner_id'],
            'actor_id' => $actor ?? Router::getRequest()?->getAttribute('identity')?->get('id'),
            'event' => $event,
            'created' => (new DateTime())->format('Y-m-d H:i:s'),
            'snapshot' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Load the ordered snapshots for an authorized company.
     */
    public function entries(string $id, string $owner): array
    {
        $rows = $this->db->execute(
            'SELECT id, created, actor_id, event, snapshot FROM travel_order_history
            WHERE travel_order_id = ? AND owner_id = ? ORDER BY id',
            [$id, $owner],
        )->fetchAll('assoc');
        foreach ($rows as &$row) {
            $row['snapshot'] = json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $rows;
    }
}
