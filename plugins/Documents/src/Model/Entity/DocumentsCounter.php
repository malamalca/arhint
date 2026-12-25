<?php
declare(strict_types=1);

namespace Documents\Model\Entity;

use App\Lib\AISerializableInterface;
use Cake\ORM\Entity;

/**
 * DocumentsCounter Entity.
 *
 * @property string $id
 * @property string|null $owner_id
 * @property string|null $kind
 * @property string|null $direction
 * @property string|null $doc_type
 * @property int|null $expense
 * @property int $counter
 * @property string|null $title
 * @property string|null $mask
 * @property string|null $pmt_mod
 * @property string|null $pmt_ref
 * @property int|null $pmt_days
 * @property string|null $template_descript
 * @property string|null $tpl_header_id
 * @property string|null $tpl_body_id
 * @property string|null $tpl_footer_id
 * @property bool $tax_confirmation
 * @property string|null $tax_premise_id
 * @property string|null $device_no
 * @property bool $primary
 * @property bool $active
 * @property bool $ai_processing
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 */
class DocumentsCounter extends Entity implements AISerializableInterface
{
    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        '*' => true,
        'id' => false,
    ];

    /**
     * Magic method __toString
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string)$this->title;
    }

    /** Legacy counters can use lowercase controller names. */
    protected function _getKind(?string $value): ?string
    {
        return match (strtolower((string)$value)) {
            'documents' => 'Documents',
            'invoices' => 'Invoices',
            'travelorders' => 'TravelOrders',
            default => $value,
        };
    }

    /** Keep explicit zero-day terms and default only missing terms. */
    public function paymentDays(): int
    {
        return $this->pmt_days ?? 8;
    }

    /**
     * Checks if current document is Document
     *
     * @return bool
     */
    public function isInvoice(): bool
    {
        return $this->kind == 'Invoices';
    }

    /**
     * @inheritDoc
     */
    public function toAIArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'kind' => $this->kind,
            'active' => $this->active,
        ];
    }
}
