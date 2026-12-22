<?php
declare(strict_types=1);

namespace Documents\Model\Entity;

use App\Lib\AISerializableInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;

/**
 * TravelOrder Entity
 *
 * @property string $id
 * @property string|null $owner_id
 * @property string|null $payer_id
 * @property string|null $employee_id
 * @property string|null $vehicle_id
 * @property string $counter_id
 * @property string|null $transport
 * @property int $revision
 * @property bool $was_issued
 * @property string|null $signed_by_id
 * @property \Cake\I18n\DateTime|null $signed_at
 * @property string|null $settlement_basis
 * @property string|null $cancellation_reason
 * @property float|string|null $taxable_total
 * @property string $status
 * @property string|null $entered_by_id
 * @property \Cake\I18n\DateTime|null $entered_at
 * @property string|null $approved_by_id
 * @property \Cake\I18n\DateTime|null $approved_at
 * @property string|null $processed_by_id
 * @property \Cake\I18n\DateTime|null $processed_at
 * @property string|null $doc_type
 * @property string|null $tpl_header_id
 * @property string|null $tpl_body_id
 * @property string|null $tpl_footer_id
 * @property int $attachment_count
 * @property int|null $counter
 * @property string|null $no
 * @property \Cake\I18n\Date|null $dat_issue
 * @property string|null $location
 * @property string|null $descript
 * @property string|null $title
 * @property string|null $taskee
 * @property \Cake\I18n\Date|null $dat_task
 * @property \Cake\I18n\DateTime|null $departure
 * @property \Cake\I18n\DateTime|null $arrival
 * @property string|null $vehicle_registration
 * @property string|null $vehicle_owner
 * @property string|null $advance
 * @property \Cake\I18n\Date|null $dat_advance
 * @property float|null $net_total
 * @property float|null $total
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 *
 * @property \Documents\Model\Entity\DocumentsCounter $documents_counter
 * @property \Documents\Model\Entity\DocumentsClient $payer
 * @property \App\Model\Entity\User|null $entered_by
 * @property \App\Model\Entity\User|null $approved_by
 * @property \App\Model\Entity\User|null $processed_by
 * @property \Documents\Model\Entity\TravelOrdersMileage[] $travel_orders_mileages
 * @property \Documents\Model\Entity\TravelOrdersExpense[] $travel_orders_expenses
 */
class TravelOrder extends Entity implements AISerializableInterface
{
    /**
     * Status constants
     */
    public const STATUS_DRAFT = 'draft';
    public const STATUS_WAITING_APPROVAL = 'waiting_approval';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_WAITING_PROCESSING = 'waiting_processing';
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const WORKFLOW_STATUSES = [
        'cancel' => self::STATUS_CANCELLED,
        'sign' => self::STATUS_WAITING_APPROVAL,
        'approve' => self::STATUS_APPROVED,
        'decline' => self::STATUS_DECLINED,
        'submit' => self::STATUS_WAITING_PROCESSING,
        'process' => self::STATUS_COMPLETED,
    ];

    /**
     * Apply a transition after the policy has authorized it.
     */
    public function applyWorkflowAction(string $action, string $userId): void
    {
        $this->status = self::WORKFLOW_STATUSES[$action];
        if ($action === 'sign') {
            $this->was_issued = true;
            $this->signed_by_id = $userId;
            $this->signed_at = new DateTime();
        } elseif ($action === 'approve') {
            $this->approved_by_id = $userId;
            $this->approved_at = new DateTime();
        } elseif ($action === 'process') {
            $this->processed_by_id = $userId;
            $this->processed_at = new DateTime();
        }
    }

    /**
     * Returns human-readable status labels.
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_DRAFT => __d('documents', 'Draft'),
            self::STATUS_WAITING_APPROVAL => __d('documents', 'Waiting Approval'),
            self::STATUS_DECLINED => __d('documents', 'Declined'),
            self::STATUS_APPROVED => __d('documents', 'Approved'),
            self::STATUS_WAITING_PROCESSING => __d('documents', 'Waiting Processing'),
            self::STATUS_CANCELLED => __d('documents', 'Cancelled'),
            self::STATUS_COMPLETED => __d('documents', 'Completed'),
        ];
    }

    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * Note that when '*' is set to true, this allows all unspecified fields to
     * be mass assigned. For security purposes, it is advised to set '*' to false
     * (or remove it), and explicitly make individual fields accessible as needed.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'owner_id' => true,
        'payer_id' => true,
        'employee_id' => true,
        'vehicle_id' => true,
        'counter_id' => true,
        'doc_type' => true,
        'tpl_header_id' => true,
        'tpl_body_id' => true,
        'tpl_footer_id' => true,
        'attachment_count' => true,
        'counter' => true,
        'no' => true,
        'dat_issue' => true,
        'location' => true,
        'descript' => true,
        'title' => true,
        'taskee' => true,
        'dat_task' => true,
        'departure' => true,
        'arrival' => true,
        'vehicle_registration' => true,
        'vehicle_owner' => true,
        'transport' => true,
        'vehicle_title' => true,
        'advance' => true,
        'dat_advance' => true,
        'net_total' => true,
        'total' => true,
        'status' => true,
        'entered_by_id' => true,
        'entered_at' => true,
        'approved_by_id' => true,
        'approved_at' => true,
        'processed_by_id' => true,
        'processed_at' => true,
        'created' => true,
        'modified' => true,
        'owner' => true,
        'payer' => true,
        'employee' => true,
        'vehicle' => true,
        'tpl_header' => true,
        'tpl_body' => true,
        'tpl_footer' => true,
        'travel_orders_mileages' => true,
        'travel_orders_expenses' => true,
    ];

    /**
     * Populates "counter" and "no" fields from counter data. Increases
     *
     * @return void
     */
    public function getNextCounterNo(): void
    {
        /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
        $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');

        // update documents counter
        $counter = $DocumentsCounters->get($this->counter_id);
        $this->counter = $counter->counter + 1;

        // generate documents' `no` according to counter's `mask`
        if (!empty($counter->mask)) {
            $this->no = (string)$DocumentsCounters->generateNo($counter->toArray());
        }

        // update counter
        $DocumentsCounters->updateAll(['counter' => $counter->counter + 1], ['id' => $counter->id]);
    }

    /**
     * @inheritDoc
     */
    public function toAIArray(): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'counter_id' => $this->counter_id,
            'no' => $this->no,
            'title' => $this->title,
            'status' => $this->status,
            'transport' => $this->transport,
            'revision' => $this->revision,
            'taxable_total' => $this->taxable_total,
            'dat_issue' => $this->dat_issue ? (string)$this->dat_issue : null,
            'departure' => $this->departure ? (string)$this->departure : null,
            'arrival' => $this->arrival ? (string)$this->arrival : null,
            'net_total' => $this->net_total,
            'total' => $this->total,
            'view_url' => $this->view_url ?? null,
            'mileages' => array_map(fn($e) => $e->toAIArray(), $this->travel_orders_mileages ?? []),
            'expenses' => array_map(fn($e) => $e->toAIArray(), $this->travel_orders_expenses ?? []),
        ];
    }
}
