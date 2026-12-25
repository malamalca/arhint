<?php
declare(strict_types=1);

namespace Documents\Controller\Api;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\Controller\Controller;
use Cake\Http\Response;
use Cake\I18n\Date;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Documents\Lib\EslogImport;
use Documents\Lib\EslogInvoiceBuilder;
use Documents\Lib\InvoicesExport;
use Documents\Model\Entity\ApiRequest;
use Documents\Model\Entity\DocumentsCounter;
use Documents\Model\Entity\Invoice;
use Documents\Model\Entity\InvoicesTaxConfirmation;
use Documents\Model\Table\ApiRequestsTable;
use Throwable;

/**
 * Invoices API - external systems post an eSlog 2.0 invoice and receive the issued (tax confirmed) PDF.
 *
 * POST /documents/api/invoices?counter=<counter id>
 *   Authorization: Basic <username:password>
 *   Content-Type: application/xml   (body: eSlog 2.0 document)
 *   Idempotency-Key: <unique key>   (optional, see docs/api-invoices.md)
 *
 * 201 application/pdf on success (X-Invoice-Id, X-Invoice-No, X-Tax-Zoi and X-Tax-Eor headers),
 * otherwise a JSON error `{"error": "<code>", "message": "..."}`.
 *
 * @property \Authentication\Controller\Component\AuthenticationComponent $Authentication
 */
class InvoicesController extends Controller
{
    /**
     * Initialize API-specific components.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();

        // identity is optional at the component level; the action answers with a JSON 401 itself
        $this->loadComponent('Authentication.Authentication', ['requireIdentity' => false]);
    }

    /**
     * POST /documents/api/invoices
     *
     * @return \Cake\Http\Response
     */
    public function create(): Response
    {
        $identity = $this->Authentication->getIdentity();
        if ($identity === null) {
            return $this->error(401, 'unauthorized', 'Authentication required.')
                ->withHeader('WWW-Authenticate', 'Basic realm="arhint"');
        }

        /** @var \App\Model\Entity\User $user */
        $user = $identity->getOriginalData();
        if (!$user->hasAccess(AppPluginsEnum::Documents) || !$user->hasRole('editor')) {
            return $this->error(403, 'forbidden', 'The user is not allowed to issue invoices.');
        }

        /** @var \Documents\Model\Table\DocumentsCountersTable $Counters */
        $Counters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counterId = (string)$this->getRequest()->getQuery('counter');
        /** @var \Documents\Model\Entity\DocumentsCounter|null $counter */
        $counter = $counterId === '' ? null : $Counters->find()
            ->where(['id' => $counterId, 'owner_id' => $user->company_id])
            ->first();
        if (!$counter) {
            return $this->error(404, 'counter_not_found', 'Counter not found.');
        }
        if ($counter->kind !== 'Invoices' || $counter->direction !== 'issued' || !$counter->active) {
            return $this->error(422, 'invalid_counter', 'The counter must be an active counter of issued invoices.');
        }

        $key = $this->getRequest()->getHeaderLine('Idempotency-Key');
        if ($key !== '' && !preg_match('/^[\x21-\x7E]{1,255}$/', $key)) {
            return $this->error(
                400,
                'invalid_idempotency_key',
                'The Idempotency-Key must have 1 to 255 printable ASCII characters.',
            );
        }

        $xml = (string)$this->getRequest()->getBody();
        if (trim($xml) === '') {
            return $this->error(400, 'empty_body', 'The request body must contain an eSlog 2.0 XML document.');
        }
        $hash = hash('sha256', $counterId . "\n" . $xml);
        $implicit = $key === '';
        // A space cannot occur in a client key. Retain the implicit claim only until
        // a PDF succeeds, so two ordinary, identical unkeyed orders still work.
        if ($implicit) {
            $key = ' pending-' . $hash;
        }
        /** @var \Documents\Model\Table\ApiRequestsTable $requests */
        $requests = TableRegistry::getTableLocator()->get('Documents.ApiRequests');
        [$status, $claim] = $requests->claim((string)$user->id, $key, $hash);
        if ($status === ApiRequestsTable::MISMATCH) {
            return $this->error(422, 'idempotency_key_reused', 'The key was used with a different request.');
        }
        if ($status === ApiRequestsTable::IN_PROGRESS) {
            return $this->error(409, 'request_in_progress', 'The request is already being processed.')
                ->withHeader('Retry-After', '5');
        }
        // Completed orders must survive changes in validation rules and company VAT levels.
        if ($status === ApiRequestsTable::REPLAY) {
            $response = $this->replay((string)$claim->invoice_id, $user, $counter);
        } else {
            try {
                $response = $this->createInvoice($user, $counter, $xml, $claim);
            } finally {
                // Only an unbound reservation can be released. Committed errors retain the invoice ID.
                $requests->release($claim);
            }
        }
        if ($implicit && in_array($response->getStatusCode(), [200, 201], true)) {
            $requests->deleteAll(['id' => $claim->id]);

            return $response->withStatus(201);
        }

        return $response;
    }

    /** Apply current validation rules only to a newly claimed order. */
    private function createInvoice(User $user, DocumentsCounter $counter, string $xml, ApiRequest $claim): Response
    {
        $parser = new EslogImport();
        $data = $parser->parse($xml, legacyApi: true);
        if ($data === null) {
            return $this->error(400, 'invalid_xml', (string)$parser->lastError);
        }
        if (empty($data['items'])) {
            return $this->error(422, 'invalid_invoice', 'The invoice has no items.');
        }
        if (empty($data['buyer']['title'] ?? $data['receiver']['title'] ?? null)) {
            return $this->error(422, 'invalid_invoice', 'The invoice has no buyer.');
        }

        // unknown VAT rates would be reported to the tax authority as VAT exempt, so they are refused
        /** @var \Documents\Model\Table\VatsTable $Vats */
        $Vats = TableRegistry::getTableLocator()->get('Documents.Vats');
        $rates = [];
        foreach ($Vats->levels((string)$user->company_id) as $vat) {
            $rates[] = (float)$vat->percent;
        }
        foreach ($data['items'] as $item) {
            $percent = (float)($item['vat_percent'] ?? 0);
            $known = array_filter($rates, fn($rate) => abs($rate - $percent) < 0.000001);
            if (!$known) {
                return $this->error(
                    422,
                    'invalid_invoice',
                    sprintf('The VAT rate %s %% is not defined for the company.', (float)$percent),
                );
            }
        }

        $reference = array_intersect_key($data['invoice'], array_flip(['pmt_type', 'pmt_module', 'pmt_ref']));
        if ($reference) {
            $validator = TableRegistry::getTableLocator()->get('Documents.Invoices')->getValidator();
            $errors = $validator->validate($reference, false);
            $noReference = ($reference['pmt_type'] ?? '') === 'SI' && ($reference['pmt_module'] ?? '') === '99';
            if (
                $errors || empty($reference['pmt_type']) || !isset($reference['pmt_module'])
                || (!$noReference && trim((string)$reference['pmt_ref']) === '')
            ) {
                return $this->error(422, 'invalid_invoice', 'Invalid payment reference.', ['errors' => $errors]);
            }
        }

        $result = $this->issue($user, $counter, $data, $claim);
        if ($result instanceof Response) {
            return $result;
        }

        return $this->pdfResponse($result[0], $result[1], $result[2], 201);
    }

    /**
     * Commit the invoice, prepared request and idempotency mapping before delivery.
     *
     * @param \App\Model\Entity\User $user User.
     * @param \Documents\Model\Entity\DocumentsCounter $counter Counter.
     * @param array<string, mixed> $data Parsed eSlog data.
     * @return \Cake\Http\Response|array{0: string, 1: string|null, 2: string|null} Error response or
     *   invoice id, ZOI and EOR.
     */
    private function issue(User $user, DocumentsCounter $counter, array $data, ApiRequest $claim): Response|array
    {
        /** @var \Documents\Model\Table\InvoicesTable $Invoices */
        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');

        $conn = $Invoices->getConnection();
        $conn->begin();
        try {
            // issuer is always the company of the user; the counter and templates are the counter's
            $invoice = $Invoices->parseRequest($this->getRequest()->withQueryParams(['counter' => $counter->id]));
            $invoice->user_id = $user->id;
            $invoice->tpl_header_id = $counter->tpl_header_id;
            $invoice->tpl_body_id = $counter->tpl_body_id;
            $invoice->tpl_footer_id = $counter->tpl_footer_id;

            unset($data['issuer']);
            $invoice = (new EslogInvoiceBuilder())->apply($invoice, $data, (string)$user->company_id);

            $today = Date::today();
            $invoice->dat_issue ??= $today;
            $invoice->dat_service ??= $invoice->dat_issue;
            // Legacy website orders treat a zero counter term as the eight-day fallback.
            $invoice->dat_expire ??= $invoice->dat_issue->addDays((int)$counter->pmt_days ?: 8);
            $invoice->location ??= $invoice->issuer->city ?? null;
            if (empty($invoice->title)) {
                $invoice->title = (string)$counter->title;
            }
            $invoice->descript = (string)($invoice->descript ?: $counter->template_descript);

            $invoice->getNextCounterNo();

            if (
                $invoice->hasErrors() || $invoice->documents_counter->direction !== 'issued'
                || $counter->tax_confirmation !== $invoice->documents_counter->tax_confirmation
            ) {
                $conn->rollback();

                return $this->error(422, 'invalid_invoice', 'Check the counter and invoice data.', [
                    'errors' => $invoice->getErrors(),
                ]);
            }
            $saved = $Invoices->save($invoice, [
                'associated' => ['Issuers', 'Buyers', 'Receivers', 'InvoicesItems', 'InvoicesTaxes'],
            ]);
            if (!$saved) {
                $conn->rollback();

                return $this->error(422, 'invoice_not_saved', 'The invoice could not be saved.', [
                    'errors' => $invoice->getErrors(),
                ]);
            }

            /** @var \Documents\Model\Table\InvoicesTaxConfirmationsTable $confirmations */
            $confirmations = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations');
            if ($counter->tax_confirmation) {
                $prepared = $confirmations->findForInvoice($invoice->id);
                if (!$prepared || !$prepared->last_request) {
                    $conn->rollback();

                    return $this->error(
                        422,
                        'tax_confirmation_failed',
                        (string)($prepared?->error_message ?: 'Tax preparation failed.'),
                        ['tax_error_code' => $prepared?->error_code],
                    );
                }
            }
            /** @var \Documents\Model\Table\ApiRequestsTable $requests */
            $requests = TableRegistry::getTableLocator()->get('Documents.ApiRequests');
            $requests->complete($claim, (string)$invoice->id);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            Log::error('Invoice API save failed: ' . $e->getMessage());

            return $this->error(500, 'server_error', 'The invoice could not be created.');
        }

        $confirmation = $confirmations->findForInvoice($invoice->id);
        if ($confirmation && !$confirmation->isConfirmed()) {
            return $this->pending($confirmation);
        }

        return [(string)$invoice->id, $confirmation?->zoi, $confirmation?->eor];
    }

    /** Return the durable invoice identity when confirmation is still outstanding. */
    private function pending(InvoicesTaxConfirmation $row): Response
    {
        return $this->error(
            502,
            'tax_confirmation_failed',
            (string)($row->error_message ?: 'Confirmation pending. Retry with the same key.'),
            ['invoice_id' => $row->invoice_id, 'tax_error_code' => $row->error_code, 'tax_zoi' => $row->zoi],
        );
    }

    /**
     * Response for a repeated request: the PDF of the invoice created by the first one.
     *
     * @param string $invoiceId Invoice id.
     * @return \Cake\Http\Response
     */
    private function replay(string $invoiceId, User $user, DocumentsCounter $counter): Response
    {
        /** @var \Documents\Model\Table\InvoicesTable $Invoices */
        $Invoices = TableRegistry::getTableLocator()->get('Documents.Invoices');
        if (!$Invoices->exists(['id' => $invoiceId, 'counter_id' => $counter->id, 'owner_id' => $user->company_id])) {
            return $this->error(410, 'invoice_removed', 'The original invoice is no longer available.');
        }

        /** @var \Documents\Model\Table\InvoicesTaxConfirmationsTable $Confirmations */
        $Confirmations = TableRegistry::getTableLocator()->get('Documents.InvoicesTaxConfirmations');
        $confirmation = $Confirmations->findForInvoice($invoiceId);

        if ($confirmation && !$confirmation->isConfirmed()) {
            $confirmation = $Confirmations->signAndSend($invoiceId, (string)$user->id);
            if (!$confirmation->isConfirmed()) {
                return $this->pending($confirmation);
            }
        }

        return $this->pdfResponse($invoiceId, $confirmation?->zoi, $confirmation?->eor, 200)
            ->withHeader('Idempotent-Replayed', 'true');
    }

    /**
     * Render the committed invoice to PDF.
     *
     * @param string $invoiceId Invoice id.
     * @param string|null $zoi ZOI, if tax confirmed.
     * @param string|null $eor EOR, if tax confirmed.
     * @param int $status HTTP status of a successful response.
     * @return \Cake\Http\Response
     */
    private function pdfResponse(string $invoiceId, ?string $zoi, ?string $eor, int $status): Response
    {
        $exporter = new InvoicesExport();
        $invoiceNo = '';
        $pdf = false;

        try {
            $invoice = $exporter->find(['id' => $invoiceId])->first();
            if ($invoice instanceof Invoice) {
                $invoiceNo = (string)$invoice->no;
                $pdf = $exporter->export('pdf', [$invoice]);
            }
        } catch (Throwable $e) {
            $pdf = false;
            Log::error('Invoice API PDF export failed: ' . $e->getMessage());
        }

        if (empty($pdf)) {
            Log::error('Invoice API PDF export failed: ' . (string)$exporter->lastError);
            // the invoice already exists (and is confirmed), so the client must not blindly retry
            return $this->error(500, 'pdf_failed', 'The invoice was created but its PDF could not be rendered.', [
                'invoice_id' => $invoiceId,
                'tax_zoi' => $zoi,
                'tax_eor' => $eor,
            ]);
        }

        $response = $exporter->response('pdf', (string)$pdf, [
            'download' => true,
            'filename' => 'racun-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoiceNo),
        ])
            ->withStatus($status)
            ->withHeader('X-Invoice-Id', $invoiceId)
            ->withHeader('X-Invoice-No', rawurlencode($invoiceNo));

        if ($zoi) {
            $response = $response->withHeader('X-Tax-Zoi', $zoi);
        }
        if ($eor) {
            $response = $response->withHeader('X-Tax-Eor', $eor);
        }

        return $response;
    }

    /**
     * JSON error response.
     *
     * @param int $status HTTP status.
     * @param string $code Machine readable error code.
     * @param string $message Human readable message.
     * @param array<string, mixed> $extra Additional fields.
     * @return \Cake\Http\Response
     */
    private function error(int $status, string $code, string $message, array $extra = []): Response
    {
        return $this->getResponse()
            ->withType('json')
            ->withStatus($status)
            ->withStringBody((string)json_encode(['error' => $code, 'message' => $message] + $extra));
    }
}
