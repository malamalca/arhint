<?php
declare(strict_types=1);

namespace Documents\Form;

use App\Mailer\ArhintMailer;
use Cake\Database\Expression\QueryExpression;
use Cake\Form\Form;
use Cake\Form\Schema;
use Cake\Http\ServerRequest;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Documents\Lib\DocumentAttachments;
use Documents\Model\Entity\Document;
use Documents\Model\Entity\Invoice;
use Documents\Model\Entity\TravelOrder;

class EmailForm extends Form
{
    /**
     * @var \Cake\Http\ServerRequest $request
     */
    private ServerRequest $request;

    /**
     * @var mixed
     */
    private mixed $exporter;

    /**
     * Form constructor.
     *
     * @param \Cake\Http\ServerRequest $request Request object.
     * @param string $exporterClass Exporter class string
     * @return void
     */
    public function __construct(ServerRequest $request, string $exporterClass = '\\Documents\\Lib\\DocumentsExport')
    {
        $this->request = $request;
        $this->exporter = new $exporterClass();
    }

    /**
     * Schema definition.
     *
     * @param \Cake\Form\Schema $schema Schema object.
     * @return \Cake\Form\Schema
     */
    protected function _buildSchema(Schema $schema): Schema
    {
        return $schema->addField('name', 'string')
            ->addField('email', ['type' => 'string'])
            ->addField('body', ['type' => 'text']);
    }

    /**
     * Validator definition
     *
     * @param \Cake\Validation\Validator $validator Validator object.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->requirePresence('to')
            ->email('to');
    }

    /**
     * Form execute action
     *
     * @param array<array-key, mixed> $data Post data.
     * @return bool
     */
    protected function process(array $data): bool
    {
        $filter = (array)$this->request->getQuery();

        $identity = $this->request->getAttribute('identity');

        $documents = $this->exporter->find($filter);
        $identity->applyScope('index', $documents);
        $documents = $documents->toArray();

        if (count($documents) > 0) {
            $data = $this->exporter->export('pdf', $documents);

            if (!empty($data)) {
                /** @var \App\Model\Entity\User $currentUser */
                $currentUser = $this->request->getAttribute('identity');

                $email = new ArhintMailer(['user' => $currentUser]);
                $email
                    ->setFrom([(string)$currentUser->email => $currentUser->name])
                    ->setTo($this->request->getData('to'))
                    ->setSubject($this->request->getData('subject'));

                $cc = $this->request->getData('cc');
                if (!empty($cc)) {
                    $email->addCc($cc);
                }
                if ($this->request->getData('cc_me')) {
                    $email->addCc($currentUser->email);
                }

                // base attachments (document export)
                $attachments = [];

                if (count($documents) == 1) {
                    // do not attach base document with received invoiced
                    if ($documents[0]->documents_counter->direction != 'received') {
                        $attachmentName = $this->sanitizeAttachmentName((string)$documents[0]->title);

                        $attachments[$attachmentName] = [
                            'data' => $data,
                            'mimetype' => 'application/pdf',
                        ];
                    }
                } else {
                    $attachmentName = 'documents.pdf';
                    $attachments[$attachmentName] = [
                        'data' => $data,
                        'mimetype' => 'application/pdf',
                    ];
                }

                // eSlog 2.0 XML next to the PDF for every issued invoice
                foreach ($documents as $doc) {
                    if (!($doc instanceof Invoice) || $doc->documents_counter->direction == 'received') {
                        continue;
                    }

                    $xml = $this->exporter->export('eslog20', [$doc]);
                    if (empty($xml) || !is_string($xml)) {
                        continue;
                    }

                    $xmlName = $this->sanitizeAttachmentName((string)$doc->title) . '.eslog20.xml';
                    $attachments[DocumentAttachments::uniqueName($attachments, $xmlName)] = [
                        'data' => $xml,
                        'mimetype' => 'application/xml',
                    ];
                }

                // documents file attachments
                $AttachmentsTable = TableRegistry::getTableLocator()->get('App.Attachments');
                $docAttachments = $AttachmentsTable->find()
                    ->select(['id', 'model', 'filename'])
                    ->where(function (QueryExpression $exp, SelectQuery $query) use ($documents) {

                        $atchs = [];
                        foreach ($documents as $doc) {
                            $atchs[] = $query->expr()->and([
                                'model' => $this->getDocumentModelName($doc),
                                'foreign_id' => $doc->id,
                            ]);
                        }

                        return $exp->or($atchs);
                    })
                    ->all();

                foreach ($docAttachments as $attachment) {
                    /** @var \App\Model\Entity\Attachment $attachment */
                    if ($attachment->filename === null || $attachment->filename === '') {
                        continue;
                    }
                    $attachments[DocumentAttachments::uniqueName($attachments, $attachment->filename)] = [
                        'file' => $attachment->getFilePath(),
                    ];
                }

                $email->setAttachments($attachments);

                $result = $email->deliver((string)$this->request->getData('body'));

                if ($result) {
                    /** @var \App\Model\Table\LogsTable $LogsTable */
                    $LogsTable = TableRegistry::getTableLocator()->get('App.Logs');
                    foreach ($documents as $doc) {
                        $LogsTable::log(
                            model: $this->getDocumentModelName($doc),
                            foreignId: $doc->id,
                            userId: $currentUser->id,
                            action: 'DocumentEmail',
                            details: json_encode([
                                'to' => $this->request->getData('to'),
                                'cc' => $this->request->getData('cc'),
                                'subject' => $this->request->getData('subject'),
                            ], JSON_THROW_ON_ERROR),
                        );
                    }
                }

                return (bool)$result;
            }
        }

        return false;
    }

    /**
     * Strip characters that are unsafe in an attachment file name
     *
     * @param string $name Raw name.
     * @return string
     */
    private function sanitizeAttachmentName(string $name): string
    {
        $name = (string)mb_ereg_replace("([^\w\s\d\-_~,;\[\]\(\).])", '', $name);

        return (string)mb_ereg_replace("([\.]{2,})", '', $name);
    }

    /**
     * Get document model name
     *
     * @param \Documents\Model\Entity\Document|\Documents\Model\Entity\Invoice|\Documents\Model\Entity\TravelOrder $document Document entity
     * @return string
     */
    private function getDocumentModelName(Invoice|Document|TravelOrder $document): string
    {
        switch (get_class($document)) {
            case Invoice::class:
                return 'Invoice';
            case TravelOrder::class:
                return 'TravelOrder';
            default:
                return 'Document';
        }
    }
}
