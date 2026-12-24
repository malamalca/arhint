<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use Cake\Core\Configure;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Marketing\Lib\ClickFilter;

/**
 * @method \Marketing\Model\Entity\MarketingClick newEmptyEntity()
 */
class MarketingClicksTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_clicks');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
    }

    /**
     * Serialize the unique-click check with other visits to this link and counter rebuilds.
     *
     * @param array{campaign_id:string,link_id:string,message_id:string,user_agent:string,ip:string} $data Request.
     * @return void
     */
    public function record(array $data): void
    {
        $db = $this->getConnection();
        $db->transactional(function () use ($db, $data): void {
            $link = ['id' => $data['link_id']];
            $db->execute('SELECT id FROM marketing_links WHERE id = :id FOR UPDATE', $link)->fetch();
            $fields = ClickFilter::fields(ClickFilter::agentReason($data['user_agent']));
            $first = !$fields['is_bot'] && !$this->exists([
                'link_id' => $data['link_id'], 'message_id' => $data['message_id'], 'is_bot' => false,
            ]);
            $this->saveOrFail($this->newEntity($data + $fields));
            if ($fields['is_bot']) {
                $db->execute('UPDATE marketing_links SET bot_clicks = bot_clicks + 1 WHERE id = :id', $link);

                return;
            }
            $db->execute(
                'UPDATE marketing_links SET clicks = clicks + 1, unique_clicks = unique_clicks + :extra WHERE id = :id',
                $link + ['extra' => (int)$first],
            );
            $db->execute('UPDATE marketing_messages SET clicks = clicks + 1 WHERE id = :id', [
                'id' => $data['message_id'],
            ]);
        });
    }

    /**
     * @param bool $all Include previously analyzed campaigns.
     * @param int|null $limit Maximum campaigns to process on a timer tick.
     * @param string|null $subscriberId Limit to the history of this subscriber.
     * @param \Cake\ORM\Query\SelectQuery|null $campaigns Restrict to the campaigns in a report.
     * @return int Number of campaigns processed.
     */
    public function analyzeCampaigns(
        bool $all = false,
        ?int $limit = null,
        ?string $subscriberId = null,
        ?SelectQuery $campaigns = null,
    ): int {
        $query = $this->find()->select(['campaign_id'])->distinct()->orderByAsc('campaign_id');
        if (!$all) {
            $query->where(['analyzed' => false]);
        }
        if ($campaigns !== null) {
            $query->where(['campaign_id IN' => $campaigns]);
        }
        if ($subscriberId !== null) {
            $history = TableRegistry::getTableLocator()->get('Marketing.MarketingMessages')->find()
                ->select(['campaign_id'])->where(['subscriber_id' => $subscriberId]);
            $query->where(['campaign_id IN' => $history]);
        }
        if ($limit !== null) {
            $query->limit($limit);
        }
        $ids = $query->all()->extract('campaign_id')->toList();
        foreach ($ids as $id) {
            $this->analyze($id, true);
        }

        return count($ids);
    }

    /**
     * Revisit earlier clicks too, as a second message can establish a repeated scan.
     *
     * @param string $campaignId Campaign id.
     * @param bool $force Rebuild even without pending visits.
     * @return void
     */
    public function analyze(string $campaignId, bool $force = false): void
    {
        $scope = ['campaign_id' => $campaignId];
        if (!$force && !$this->exists($scope + ['analyzed' => false])) {
            return;
        }
        $db = $this->getConnection();
        $db->transactional(function () use ($db, $scope, $campaignId): void {
            $links = $db->execute(
                'SELECT id FROM marketing_links WHERE campaign_id = :campaign_id FOR UPDATE',
                $scope,
            )->fetchAll();
            $rows = $db->execute(
                'SELECT c.id, c.message_id, c.link_id, c.user_agent, c.created, m.sent
                 FROM marketing_clicks c
                 LEFT JOIN marketing_messages m ON m.id = c.message_id AND m.campaign_id = c.campaign_id
                 WHERE c.campaign_id = :campaign_id ORDER BY c.message_id, c.created, c.id',
                $scope,
            )->fetchAll('assoc');
            $reasons = ClickFilter::classify(
                $rows,
                count($links),
                (int)Configure::read('Marketing.clickWindowSeconds', 5),
                (int)Configure::read('Marketing.clickMinMessages', 2),
                (int)Configure::read('Marketing.clickAfterSendSeconds', 30),
            );
            $this->updateAll(ClickFilter::fields(null) + ['analyzed' => true], $scope);
            foreach (array_unique($reasons) as $reason) {
                $ids = array_keys($reasons, $reason, true);
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->updateAll(ClickFilter::fields($reason), ['id IN' => $chunk]);
                }
            }
            $this->recount($campaignId);
        });
    }

    /**
     * @param string $campaignId Campaign id.
     * @return void
     */
    private function recount(string $campaignId): void
    {
        $db = $this->getConnection();
        $params = ['source' => $campaignId, 'target' => $campaignId];
        $db->execute(
            'UPDATE marketing_links l LEFT JOIN (
                SELECT link_id, SUM(is_bot) bots, COUNT(*) - SUM(is_bot) clicks,
                       COUNT(DISTINCT CASE WHEN is_bot = 0 THEN message_id END) recipients
                FROM marketing_clicks WHERE campaign_id = :source GROUP BY link_id
             ) c ON c.link_id = l.id
             SET l.clicks = COALESCE(c.clicks, 0), l.bot_clicks = COALESCE(c.bots, 0),
                 l.unique_clicks = COALESCE(c.recipients, 0)
             WHERE l.campaign_id = :target',
            $params,
        );
        $db->execute(
            'UPDATE marketing_messages m LEFT JOIN (
                SELECT message_id, COUNT(*) clicks FROM marketing_clicks
                WHERE campaign_id = :source AND is_bot = 0 GROUP BY message_id
             ) c ON c.message_id = m.id
             SET m.clicks = COALESCE(c.clicks, 0)
             WHERE m.campaign_id = :target AND m.clicks <> COALESCE(c.clicks, 0)',
            $params,
        );
    }
}
