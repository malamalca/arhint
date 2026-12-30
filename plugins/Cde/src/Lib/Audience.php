<?php
declare(strict_types=1);

namespace Cde\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Projects\Lib\CdeRole;

/**
 * Check recipients both when queuing a notification and immediately before delivery.
 */
final class Audience
{
    use LocatorAwareTrait;

    /**
     * Shared between the portal, the notification list and the background sender.
     */
    public static function canRead(
        EntityInterface $revision,
        CdeRole $role,
        string $userId,
        ?string $discipline,
    ): bool {
        $doc = $revision->document;
        if ($role === CdeRole::Viewer) {
            return Issue::construction($revision);
        }
        if ($role->managesFiles() || in_array($revision->number, [$doc->published, $doc->shared], true)) {
            return true;
        }

        return $role === CdeRole::Reviewer ? $revision->reviewer_id === $userId :
            ($role === CdeRole::Contributor && $discipline && str_starts_with($doc->path, $discipline . '/'));
    }

    /**
     * These events stay visible to their recipients even after the snapshot becomes private.
     */
    public static function withdrawal(string $action): bool
    {
        return in_array($action, ['unshared', 'revoked'], true);
    }

    /**
     * Avoid sending obsolete review requests or forwarding private comments to release-only readers.
     */
    public static function interested(
        EntityInterface $revision,
        string $action,
        CdeRole $role,
        string $id,
        ?string $discipline,
    ): bool {
        // A withdrawal notice reaches the release audience without granting access to the snapshot.
        if ($action === 'unshared') {
            return $role !== CdeRole::Viewer && $revision->shared_at &&
                $revision->document->shared !== $revision->number;
        }
        if ($action === 'revoked') {
            return $revision->published_at && $revision->document->published !== $revision->number &&
                ($role !== CdeRole::Viewer || Issue::issuedForConstruction($revision));
        }
        if (!self::canRead($revision, $role, $id, $discipline)) {
            return false;
        }
        $doc = $revision->document;
        $author = $id === $revision->author_id || $id === ($revision->document_metadata['responsible_id'] ?? null);
        $internal = $role->managesFiles() ||
            ($role === CdeRole::Contributor && $discipline && str_starts_with($doc->path, $discipline . '/'));

        return match ($action) {
            'submitted' => !$revision->reviewer_id && Review::mine($revision, $role, $id),
            'assigned' => $revision->reviewer_id === $id && Review::mine($revision, $role, $id),
            'comment', 'returned', 'rejected' => $internal && $author,
            'note_reply', 'note_resolved', 'note_reopened' => ($internal && $author) ||
                $revision->reviewer_id === $id || (!$revision->reviewer_id && $role->managesFiles()),
            'shared' => $role !== CdeRole::Viewer && $doc->shared === $revision->number,
            'published' => $doc->published === $revision->number,
            default => false,
        };
    }

    /**
     * @return array<string, \App\Model\Entity\User>
     */
    public function recipients(EntityInterface $event, EntityInterface $revision, ?string $only = null): array
    {
        $space = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
            ->where(['Spaces.project_id' => $event->project_id])->first();
        if (!$space || !$space->project->active || $revision->document->project_id !== $event->project_id) {
            return [];
        }
        $stage = StageLayout::read($space->stages)[$event->stage] ?? null;
        if (
            !$stage || $revision->document->stage !== $event->stage ||
            !StageLayout::allows($stage, $revision->document->path, false)
        ) {
            return [];
        }
        $members = $this->fetchTable('Projects.ProjectsUsers')->find()->where(['project_id' => $event->project_id])
            ->all()->indexBy('user_id')->toArray();
        $filter = ['privileges <=' => 5];
        if ($members) {
            $filter['id IN'] = array_keys($members);
        }
        $users = $this->fetchTable('App.Users')->find()
            ->select(['id', 'email', 'active', 'privileges', 'access', 'company_id'])
            ->where(['active' => true, 'company_id' => $space->project->owner_id, 'OR' => $filter]);
        if ($only !== null) {
            $users->where(['id' => $only]);
        }
        $recipients = [];
        foreach ($users as $user) {
            if (
                !$user instanceof User || !$user->hasAccess(AppPluginsEnum::Projects) || $user->id === $event->actor_id
            ) {
                continue;
            }
            $member = $members[$user->id] ?? null;
            $admin = $user->hasRole('admin');
            $role = $admin ? CdeRole::Administrator : CdeRole::tryFrom((string)$member?->cde_role);
            $discipline = $member?->cde_discipline;
            if (
                !$role || (!$admin && !in_array($event->stage, (array)$member?->cde_stages, true)) ||
                ($role === CdeRole::Contributor && !in_array($discipline, $stage['disciplines'], true))
            ) {
                continue;
            }
            if (self::interested($revision, $event->action, $role, $user->id, $discipline)) {
                $recipients[$user->id] = $user;
            }
        }

        return $recipients;
    }
}
