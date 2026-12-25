<?php
declare(strict_types=1);

namespace Documents\Model\Entity;

use App\Lib\AISerializableInterface;
use Cake\I18n\Date;
use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;
use Documents\Lib\RfReference;
use Documents\Lib\SiReference;

/**
 * Invoice Entity.
 *
 * @property string $id
 * @property string|null $owner_id
 * @property string|null $user_id
 * @property string|null $contact_id
 * @property string $counter_id
 * @property string|null $project_id
 * @property string|null $doc_type
 * @property string|null $tpl_header_id
 * @property string|null $tpl_body_id
 * @property string|null $tpl_footer_id
 * @property int $attachments_count
 * @property int|null $counter
 * @property string|null $no
 * @property string|null $title
 * @property string|null $internal_note
 * @property string|null $descript
 * @property string|null $signed
 * @property string|null $signed_eslog20
 * @property \Cake\I18n\Date|null $dat_sign
 * @property \Cake\I18n\Date|null $dat_issue
 * @property \Cake\I18n\Date|null $dat_service
 * @property \Cake\I18n\Date|null $dat_expire
 * @property \Cake\I18n\Date|null $dat_approval
 * @property float|null $net_total
 * @property float|null $total
 * @property bool $inversed_tax
 * @property int|null $pmt_kind
 * @property string|null $pmt_sepa_type
 * @property string|null $pmt_type
 * @property string|null $pmt_module
 * @property string|null $pmt_ref
 * @property string|null $pmt_descript
 * @property string|null $location
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 *
 * @property \Documents\Model\Entity\DocumentsCounter $documents_counter
 * @property \Documents\Model\Entity\DocumentsClient $issuer
 * @property \Documents\Model\Entity\DocumentsClient $buyer
 * @property \Documents\Model\Entity\DocumentsClient $receiver
 * @property array $invoices_items
 * @property array $invoices_taxes
 * @property array $attachments
 *
 * @property array $deleteTaxesList
 * @property array $deleteItemsList
 */
class Invoice extends Entity implements AISerializableInterface
{
    use RichTextDescriptionTrait;

    /**
     * Keep private notes out of general entity serialization.
     *
     * @var list<string>
     */
    protected array $_hidden = ['internal_note'];

    /**
     * `pmt_kind` of an invoice that was paid in full before it was issued ("Račun je bil že plačan").
     */
    public const PMT_KIND_PAID = 2;
    public const PMT_KIND_WAIVED = 3;

    /** Calculate the payable balance, preserving the sign of credit notes. */
    public function outstanding(?float $gross = null): float
    {
        if (in_array((int)$this->pmt_kind, [self::PMT_KIND_PAID, self::PMT_KIND_WAIVED], true)) {
            return 0.0;
        }
        $gross ??= (float)($this->inversed_tax ? $this->net_total : $this->total);

        return $gross > 0 ? max(0.0, round($gross - (float)$this->prepaid, 2)) : round($gross, 2);
    }

    public const REVERSE_CHARGE_NOTICE = 'Obrnjena davčna obveznost po 76.a členu ZDDV-1. ' .
        'DDV obračuna in plača prejemnik. DDV ni vključen v znesek za plačilo.';

    /**
     * Domestic reverse charge is calculated once per rate, after line discounts.
     * Issued invoices have items, received invoices have VAT bases.
     *
     * @return array<string|int, array{base: float, amount: float, percent: float, title: string}>
     */
    public function reverseChargeBreakdown(): array
    {
        $groups = [];
        $received = ($this->documents_counter->direction ?? null) === 'received';
        $rows = $received ? $this->invoices_taxes : $this->invoices_items;
        foreach ((array)$rows as $row) {
            $rate = (float)$row->vat_percent;
            $key = (string)$rate;
            $groups[$key] ??= [
                'percent' => $rate,
                'base' => 0.0,
                'title' => (string)$row->vat_title,
                'amount' => 0.0,
            ];
            $groups[$key]['base'] += $received ? (float)$row->base : $row->net_total;
        }
        foreach ($groups as $key => $group) {
            $base = round($group['base'], 2);
            $groups[$key]['base'] = $base;
            $groups[$key]['amount'] = round($base * $group['percent'] / 100, 2);
        }

        return $groups;
    }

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
     * Populates "counter" and "no" fields from counter data. Increases
     *
     * @return void
     */
    public function getNextCounterNo(): void
    {
        /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
        $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');

        $DocumentsCounters->allocate($this);
    }

    /**
     * Payment reference of the document, built from its three payment fields.
     *
     * The electronic form is written without spaces and goes into the UPN QR, eSlog and
     * SEPA. The form the reference is written in separates the type and the model from the
     * content (SI12 0000002026023); an RF reference is written in groups of four
     * characters (RF71 2348 231).
     *
     * @param bool $visual Reference in the form it is written in.
     * @return string
     */
    public function paymentReference(bool $visual = false): string
    {
        $type = (string)$this->pmt_type . (string)$this->pmt_module;
        $content = (string)$this->pmt_ref;

        if (!$visual || $content === '') {
            return $type . $content;
        }

        if (RfReference::isSelected($this->pmt_type)) {
            return RfReference::visual($type . $content);
        }

        return trim($type . ' ' . $content);
    }

    /**
     * Fills payment type, model and reference with a generated payment reference.
     *
     * A Slovenian reference (SI) is generated, or a creditor reference by ISO 11649 when
     * the counter's `pmt_mod` is RF. Only issued documents with an empty reference are
     * filled, so an imported or a hand entered reference is never overwritten. The
     * reference is derived from the document number, which makes it the same every time it
     * is generated for the same document.
     *
     * @param \Documents\Model\Entity\DocumentsCounter $counter Counter of this document.
     * @return void
     */
    public function generatePaymentReference(DocumentsCounter $counter): void
    {
        if (
            $counter->direction !== 'issued' || (string)$this->pmt_ref !== ''
            || ($this->pmt_type === 'SI' && $this->pmt_module === SiReference::MODEL_NONE)
        ) {
            return;
        }

        if (RfReference::isSelected($counter->pmt_mod)) {
            $this->generateRfReference($counter);

            return;
        }

        $this->generateSiReference($counter);
    }

    /**
     * Fills the payment fields with a Slovenian reference (SI).
     *
     * @param \Documents\Model\Entity\DocumentsCounter $counter Counter of this document.
     * @return void
     */
    protected function generateSiReference(DocumentsCounter $counter): void
    {
        $model = SiReference::normalizeModel($counter->pmt_mod) ?? SiReference::MODEL_DEFAULT;
        $content = SiReference::generate($model, $this->paymentReferenceContent($counter, true));

        if ($content === null) {
            return;
        }

        $this->pmt_type = SiReference::PREFIX;
        $this->pmt_module = $model;
        $this->pmt_ref = $content;
    }

    /**
     * Fills the payment fields with a creditor reference by ISO 11649 (RF).
     *
     * @param \Documents\Model\Entity\DocumentsCounter $counter Counter of this document.
     * @return void
     */
    protected function generateRfReference(DocumentsCounter $counter): void
    {
        $content = substr(
            $this->paymentReferenceContent($counter, false),
            -RfReference::MAX_CONTENT_LENGTH,
        );
        $checkDigits = RfReference::checkDigits($content);

        if ($checkDigits === null) {
            return;
        }

        $this->pmt_type = RfReference::PREFIX;
        $this->pmt_module = $checkDigits;
        $this->pmt_ref = RfReference::normalizeContent($content);
    }

    /**
     * Content the generated reference is built from.
     *
     * Counter's `pmt_ref` template is used when set, otherwise the document number,
     * prefixed with the year of issue when it does not start with it already. Characters
     * that the reference does not allow are dropped: an SI reference keeps the digits, an
     * RF reference the digits and the letters.
     *
     * @param \Documents\Model\Entity\DocumentsCounter $counter Counter of this document.
     * @param bool $digitsOnly Keep the digits only.
     * @return string
     */
    protected function paymentReferenceContent(DocumentsCounter $counter, bool $digitsOnly): string
    {
        $no = (string)$this->no;
        $date = $this->dat_issue ?? Date::now();
        $year = (string)$date->i18nFormat('yyyy');
        $drop = $digitsOnly ? '/\D/' : '/[^A-Za-z0-9]/';

        if (!empty($counter->pmt_ref)) {
            return strtoupper((string)preg_replace($drop, '', strtr($counter->pmt_ref, [
                '[[year]]' => $year,
                '[[month]]' => (string)$date->i18nFormat('MM'),
                '[[no]]' => $no,
            ])));
        }

        $content = strtoupper(
            (string)preg_replace($drop, '', $no !== '' ? $no : (string)$this->counter),
        );

        return str_starts_with($content, $year) ? $content : $year . $content;
    }

    /**
     * @inheritDoc
     */
    public function toAIArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'project_id' => $this->project_id,
            'doc_type' => $this->doc_type,
            'no' => $this->no,
            'title' => $this->title,
            'dat_issue' => $this->dat_issue ? (string)$this->dat_issue : null,
            'dat_expire' => $this->dat_expire ? (string)$this->dat_expire : null,
            'net_total' => $this->net_total,
            'inversed_tax' => (bool)$this->inversed_tax,
            'total' => $this->total,
            'pmt_kind' => $this->pmt_kind,
            'pmt_sepa_type' => $this->pmt_sepa_type,
            'pmt_type' => $this->pmt_type,
            'pmt_module' => $this->pmt_module,
            'pmt_ref' => $this->pmt_ref,
            'view_url' => $this->view_url ?? null,
            'items' => array_map(fn($e) => $e->toAIArray(), $this->invoices_items ?? []),
            'taxes' => array_map(fn($e) => $e->toAIArray(), $this->invoices_taxes ?? []),
        ];
    }
}
