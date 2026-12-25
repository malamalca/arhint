<?php
declare(strict_types=1);

namespace App\Policy;

use App\AppPluginsEnum;
use App\Model\Entity\Attachment;
use App\Model\Entity\User;
use Cake\ORM\TableRegistry;
use Documents\Model\Entity\TravelOrder;

/**
 * Attachment Policy Resolver
 */
class AttachmentPolicy
{
    /**
     * Authorize edit action
     *
     * @param \App\Model\Entity\User $authUser User
     * @param \App\Model\Entity\Attachment $attachment Attachment
     * @return bool
     */
    public function canEdit(User $authUser, Attachment $attachment): bool
    {
        if ($attachment->isAdremaAttachment()) {
            return $authUser->hasRole('editor') && $this->canView($authUser, $attachment);
        }

        // Campaign edits must check the delivery state and the complete set of files.
        if ($attachment->model === 'MarketingCampaign') {
            return false;
        }
        if ($attachment->model === 'TravelOrder') {
            $order = $this->travelOrder($authUser, $attachment);
            if (!$order || (!$authUser->hasRole('editor') && !$authUser->hasRole('admin'))) {
                return false;
            }
            if ($attachment->isNew()) {
                return !in_array($order->status, [TravelOrder::STATUS_COMPLETED, TravelOrder::STATUS_CANCELLED], true);
            }

            return $order->status === TravelOrder::STATUS_DRAFT && !$order->was_issued && !$order->signed_at;
        }

        return $authUser->hasRole('editor');
    }

    /**
     * Authorize view/preview action
     *
     * @param \App\Model\Entity\User $authUser User
     * @param \App\Model\Entity\Attachment $attachment Attachment
     * @return bool
     */
    public function canView(User $authUser, Attachment $attachment): bool
    {
        if ($attachment->isAdremaAttachment() && !$authUser->hasAccess(AppPluginsEnum::Crm)) {
            return false;
        }
        if ($attachment->model === 'MarketingCampaign' && !$authUser->hasRole('admin')) {
            return false;
        }
        if ($attachment->model === 'TravelOrder') {
            return $this->travelOrder($authUser, $attachment) !== null;
        }
        /** @var \App\Model\Table\AttachmentsTable $AttachmentsTable */
        $AttachmentsTable = TableRegistry::getTableLocator()->get('Attachments');

        return $AttachmentsTable->isOwnedBy($attachment, $authUser->company_id);
    }

    /**
     * Authorize download action
     *
     * @param \App\Model\Entity\User $authUser User
     * @param \App\Model\Entity\Attachment $attachment Attachment
     * @return bool
     */
    public function canDownload(User $authUser, Attachment $attachment): bool
    {
        return $this->canView($authUser, $attachment);
    }

    /**
     * Authorize reanalyze action (new AI analysis of the attachment's document)
     *
     * @param \App\Model\Entity\User $authUser User
     * @param \App\Model\Entity\Attachment $attachment Attachment
     * @return bool
     */
    public function canReanalyze(User $authUser, Attachment $attachment): bool
    {
        if ($attachment->isAdremaAttachment()) {
            return $this->canEdit($authUser, $attachment);
        }
        if ($attachment->model === 'MarketingCampaign') {
            return false;
        }
        /** @var \App\Model\Table\AttachmentsTable $AttachmentsTable */
        $AttachmentsTable = TableRegistry::getTableLocator()->get('Attachments');

        return $authUser->hasRole('editor') && $AttachmentsTable->isOwnedBy($attachment, $authUser->company_id);
    }

    /**
     * Authorize delete action
     *
     * @param \App\Model\Entity\User $authUser User
     * @param \App\Model\Entity\Attachment $attachment Attachment
     * @return bool
     */
    public function canDelete(User $authUser, Attachment $attachment): bool
    {
        return $this->canEdit($authUser, $attachment);
    }

    /**
     * Resolve the parent under the same company and author restrictions as the order itself.
     */
    private function travelOrder(User $user, Attachment $attachment): ?TravelOrder
    {
        $order = TableRegistry::getTableLocator()->get('Documents.TravelOrders')->find()
            ->where(['id' => $attachment->foreign_id, 'owner_id' => $user->company_id])->first();

        return $order instanceof TravelOrder && $user->can('view', $order) ? $order : null;
    }
}
