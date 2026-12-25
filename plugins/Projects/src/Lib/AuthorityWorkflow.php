<?php
declare(strict_types=1);

namespace Projects\Lib;

use Cake\Datasource\EntityInterface;
use Cake\I18n\Date;
use Cake\ORM\Entity;
use Cake\ORM\TableRegistry;

/**
 * Derive procedure state from immutable events, not editable status fields.
 */
class AuthorityWorkflow
{
    /**
     * Events that are proved by a document of the project.
     */
    public const DOCUMENT_KINDS = ['conditions', 'opinion', 'request', 'permit', 'rejection'];

    /**
     * Events that make no sense without the event they refer to.
     */
    public const PARENT_REQUIRED_KINDS = ['supplement', 'fulfilment', 'final', 'void'];

    /**
     * Responses that are linked to the event they answer when no related event is chosen.
     */
    private const LINKED_KINDS = [
        'conditions', 'opinion', 'request', 'demand', 'permit', 'rejection', 'other', 'final',
    ];

    /**
     * @param string|null $type Only the kinds of this procedure type, in the order they are offered.
     * @return array<string, string>
     */
    public static function kinds(?string $type = null): array
    {
        $kinds = [
            'submission' => __d('projects', 'Application submitted'),
            'conditions' => __d('projects', 'Conditions received'),
            'opinion' => __d('projects', 'Opinion received'),
            'request' => __d('projects', 'Supplement requested'),
            'supplement' => __d('projects', 'Supplement submitted'),
            'demand' => __d('projects', 'Other demand'),
            'fulfilment' => __d('projects', 'Demand fulfilled'),
            'permit' => __d('projects', 'Permit issued'),
            'final' => __d('projects', 'Permit became final'),
            'rejection' => __d('projects', 'Application rejected or dismissed'),
            'other' => __d('projects', 'Other response'),
            'void' => __d('projects', 'Event invalidated'),
        ];

        return $type === null ? $kinds : array_replace(array_flip(AuthorityType::kinds($type)), array_intersect_key(
            $kinds,
            array_flip(AuthorityType::kinds($type)),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function states(): array
    {
        return [
            'unsubmitted' => __d('projects', 'Not submitted'),
            'waiting' => __d('projects', 'Waiting for response'),
            'supplement' => __d('projects', 'Supplement required'),
            'complete' => __d('projects', 'Opinion received'),
            'followup' => __d('projects', 'Conditions received'),
            'demand' => __d('projects', 'Open demand'),
            'issued' => __d('projects', 'Issued, not yet final'),
            'final' => __d('projects', 'Permit final'),
            'rejected' => __d('projects', 'Application rejected'),
            'expired' => __d('projects', 'Validity expired'),
            'exempt' => __d('projects', 'Not required'),
        ];
    }

    /**
     * Parent links must remain in one case.
     * An invalidation can itself be invalidated, which restores the original event.
     *
     * @param string $kind New kind.
     * @param string $parentKind Parent kind.
     * @return bool
     */
    public static function canFollow(string $kind, string $parentKind): bool
    {
        return in_array($parentKind, self::parentKinds($kind), true);
    }

    /**
     * @param string $kind Event kind.
     * @return array<string> Kinds of events it can refer to.
     */
    public static function parentKinds(string $kind): array
    {
        return match ($kind) {
            'supplement' => ['request'],
            'fulfilment' => ['demand'],
            'final' => ['permit'],
            'void' => array_keys(self::kinds()),
            'conditions', 'opinion', 'request', 'demand', 'permit', 'rejection', 'other' =>
                ['submission', 'supplement', 'fulfilment'],
            default => [],
        };
    }

    /**
     * Load a complete history after project authorization.
     *
     * @param string $projectId Project ID.
     * @return array<\Cake\Datasource\EntityInterface>
     */
    public function cases(string $projectId): array
    {
        $project = TableRegistry::getTableLocator()->get('Projects.Projects')->get($projectId);

        return TableRegistry::getTableLocator()->get('Projects.ProjectsAuthorityCases')->find()
            ->where(['ProjectsAuthorityCases.project_id' => $projectId])
            ->contain(['Authorities' => [
                'queryBuilder' => fn($query) => $query->where([
                    'Authorities.owner_id' => $project->owner_id, 'Authorities.kind' => 'C',
                ]),
            ], 'Users', 'Events' => ['Users', 'EventDocuments' => ['Documents' => [
                'queryBuilder' => fn($query) => $query->where([
                    'Documents.project_id' => $projectId, 'Documents.owner_id' => $project->owner_id,
                ]),
                'Attachments',
            ]]]])
            ->orderBy([
                'ProjectsAuthorityCases.sort_order' => 'ASC',
                'ProjectsAuthorityCases.title' => 'ASC',
                'ProjectsAuthorityCases.id' => 'ASC',
            ])
            ->all()->toList();
    }

    /**
     * A case excluded from the review by an explicit reason.
     *
     * @param \Cake\Datasource\EntityInterface $case Case.
     * @return bool
     */
    public static function isExempt(EntityInterface $case): bool
    {
        return trim((string)$case->exempt_reason) !== '';
    }

    /**
     * Invalidation also invalidates dependent responses and approvals; invalidating the
     * invalidation restores them.
     *
     * @param array<\Cake\Datasource\EntityInterface> $events Events in sequence order.
     * @return array<\Cake\Datasource\EntityInterface>
     */
    public function effectiveEvents(array $events): array
    {
        $state = $this->resolve($events);

        return array_values(array_filter(
            $events,
            fn($event) => $event->kind !== 'void' && $state['valid']($event),
        ));
    }

    /**
     * Events that can be chosen as a parent: effective events and active invalidations.
     *
     * @param array<\Cake\Datasource\EntityInterface> $events Events in sequence order.
     * @return array<\Cake\Datasource\EntityInterface>
     */
    public function selectableEvents(array $events): array
    {
        $state = $this->resolve($events);

        return array_values(array_filter(
            $events,
            fn($event) => $event->kind === 'void' ? $state['active']($event) : $state['valid']($event),
        ));
    }

    /**
     * @param array<\Cake\Datasource\EntityInterface> $events Events in sequence order.
     * @return array{valid: \Closure, active: \Closure}
     */
    private function resolve(array $events): array
    {
        $byId = [];
        $voidsOf = [];
        foreach ($events as $event) {
            $byId[$event->id] = $event;
            if ($event->kind === 'void' && $event->parent_id) {
                $voidsOf[$event->parent_id][] = $event;
            }
        }
        $memo = [];
        $active = null;
        $valid = null;
        // Parents always precede their children, so the recursion terminates; the memo guards bad data.
        $active = function (EntityInterface $void) use (&$active, $voidsOf, &$memo): bool {
            $key = 'a' . $void->id;
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $memo[$key] = true;
            foreach ($voidsOf[$void->id] ?? [] as $cancel) {
                if ($active($cancel)) {
                    return $memo[$key] = false;
                }
            }

            return true;
        };
        $valid = function (EntityInterface $event) use (&$valid, $active, $voidsOf, $byId, &$memo): bool {
            $key = 'v' . $event->id;
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $memo[$key] = true;
            foreach ($voidsOf[$event->id] ?? [] as $void) {
                if ($active($void)) {
                    return $memo[$key] = false;
                }
            }
            $parent = $event->parent_id ? ($byId[$event->parent_id] ?? null) : null;
            if ($parent && $parent->kind !== 'void' && !$valid($parent)) {
                return $memo[$key] = false;
            }

            return true;
        };

        return ['valid' => $valid, 'active' => $active];
    }

    /**
     * Fingerprint document membership, metadata and attachments of an event.
     *
     * @param \Cake\Datasource\EntityInterface $event Event with its document links.
     * @param string $projectId Expected project.
     * @param string $ownerId Expected company.
     * @return string|null Null if a linked document is missing or has moved to another project.
     */
    public function documentsHash(EntityInterface $event, string $projectId, string $ownerId): ?string
    {
        $documents = [];
        foreach ($event->event_documents ?? [] as $link) {
            $document = $link->document;
            if (!$document || $document->project_id !== $projectId || $document->owner_id !== $ownerId) {
                return null;
            }
            $attachments = [];
            foreach ($document->attachments ?? [] as $attachment) {
                $attachments[] = $attachment->toArray();
            }
            usort($attachments, fn($a, $b) => strcmp($a['id'], $b['id']));
            $data = $document->toArray();
            unset($data['attachments']);
            $documents[$link->id] = [$link->role, $data, $attachments];
        }
        ksort($documents);

        return $this->hash($documents);
    }

    /**
     * Received conditions or an opinion whose last day of validity has passed.
     *
     * @param \Cake\Datasource\EntityInterface|null $response Received conditions or opinion.
     * @return bool
     */
    public static function isExpired(?EntityInterface $response): bool
    {
        $valid = $response?->date_valid;
        if (!$valid) {
            return false;
        }

        return self::day($valid) < Date::today()->format('Y-m-d');
    }

    /**
     * A received opinion completes the procedure; a new submission or request reopens it
     * until it is answered again.
     *
     * Events are read in the order in which things happened (their date), then in the order
     * in which they were recorded, so a late entry of an earlier application cannot reopen the case.
     *
     * @param \Cake\Datasource\EntityInterface $case Case with events.
     * @param string $phase DPP (conditions) or DGD (opinion).
     * @return array<string, mixed>
     */
    public function phase(EntityInterface $case, string $phase): array
    {
        $effective = $this->effectiveEvents($case->events ?? []);
        $last = $effective ? $effective[array_key_last($effective)] : null;
        $expectedKind = $phase === 'DPP' ? 'conditions' : 'opinion';
        $pending = [];
        $requests = [];
        $received = null;
        foreach ($this->chronological($effective) as $event) {
            if (in_array($event->kind, ['conditions', 'opinion'], true)) {
                $this->answer($pending, $event);
                if ($event->kind === $expectedKind) {
                    $received = $event;
                }
                continue;
            }
            switch ($event->kind) {
                case 'submission':
                case 'supplement':
                    unset($requests[(string)$event->parent_id]);
                    $pending[$event->id] = $event;
                    break;
                case 'request':
                    $this->answer($pending, $event);
                    $requests[$event->id] = $event;
                    break;
                case 'other':
                    // Any answer ends the wait; it only completes nothing by itself.
                    $this->answer($pending, $event);
                    break;
            }
        }
        // An opinion answers every application recorded before it, even one dated later than the
        // opinion itself (a response is often entered after the application, with the document's older date).
        if ($received && $expectedKind === 'opinion') {
            $pending = array_filter(
                $pending,
                fn($event) => (int)$event->sequence > (int)$received->sequence,
            );
        }
        $state = $received ? 'complete' : 'unsubmitted';
        if ($pending) {
            $state = 'waiting';
        }
        if ($requests) {
            $state = 'supplement';
        }

        return compact('state', 'last', 'pending', 'requests', 'received');
    }

    /**
     * State of an application for a permit: supplements and other demands can repeat and overlap, a decision
     * closes everything recorded or dated before it, and only the finality of the permit completes the procedure.
     *
     * @param \Cake\Datasource\EntityInterface $case Case with events.
     * @return array<string, mixed>
     */
    public function permit(EntityInterface $case): array
    {
        $effective = $this->effectiveEvents($case->events ?? []);
        $last = $effective ? $effective[array_key_last($effective)] : null;
        $pending = [];
        $requests = [];
        $demands = [];
        $submitted = null;
        $received = null;
        $rejected = null;
        $final = null;
        foreach ($this->chronological($effective) as $event) {
            switch ($event->kind) {
                case 'submission':
                case 'supplement':
                    unset($requests[(string)$event->parent_id]);
                    // One application is decided once, so only the latest thing sent waits for an answer.
                    $pending = [$event->id => $event];
                    if ($event->kind === 'submission') {
                        $submitted = $event;
                    }
                    break;
                case 'request':
                    $pending = [];
                    $requests[$event->id] = $event;
                    break;
                case 'demand':
                    // E.g. a payment: the application itself is still being decided.
                    $demands[$event->id] = $event;
                    break;
                case 'fulfilment':
                    unset($demands[(string)$event->parent_id]);
                    if (!$pending && !$received && !$rejected) {
                        $pending = [$event->id => $event];
                    }
                    break;
                case 'permit':
                case 'rejection':
                    $pending = $requests = $demands = [];
                    $received = $event->kind === 'permit' ? $event : null;
                    $rejected = $event->kind === 'rejection' ? $event : null;
                    $final = null;
                    break;
                case 'final':
                    if ($received && $event->parent_id === $received->id) {
                        $final = $event;
                    }
                    break;
            }
        }
        // As with opinions, a decision also answers what was recorded before it with a later date.
        $decision = $received ?? $rejected;
        if ($decision) {
            $later = fn($event) => (int)$event->sequence > (int)$decision->sequence;
            $pending = array_filter($pending, $later);
            $requests = array_filter($requests, $later);
            $demands = array_filter($demands, $later);
        }
        $state = match (true) {
            $requests !== [] => 'supplement',
            $demands !== [] => 'demand',
            $pending !== [] => 'waiting',
            $final !== null => 'final',
            $received !== null => 'issued',
            $rejected !== null => 'rejected',
            default => 'unsubmitted',
        };

        return compact(
            'state',
            'last',
            'pending',
            'requests',
            'demands',
            'submitted',
            'received',
            'rejected',
            'final',
        );
    }

    /**
     * State of a case as shown to the user, for every type of procedure.
     *
     * @param \Cake\Datasource\EntityInterface $case Case with events.
     * @return array<string, mixed> Status, the last event, open requests and demands, the nearest open deadline and
     *   the state of the procedure: DPP and DGD for opinions, permit for permits.
     */
    public function row(EntityInterface $case): array
    {
        if (AuthorityType::isPermit(AuthorityType::of($case))) {
            $permit = $this->permit($case);
            $status = $permit['state'];
            if (in_array($status, ['issued', 'final'], true) && self::isExpired($permit['received'])) {
                $status = 'expired';
            }
            $row = ['permit' => $permit];
            $state = $permit;
        } else {
            $dpp = $this->phase($case, 'DPP');
            $dgd = $this->phase($case, 'DGD');
            $status = $dgd['state'];
            // Conditions answer the applications recorded before them; if nothing newer is open, they are in.
            if (
                !$dgd['received'] && $dpp['received'] && $status !== 'supplement' && !array_filter(
                    $dgd['pending'],
                    fn($event) => (int)$event->sequence > (int)$dpp['received']->sequence,
                )
            ) {
                $status = 'followup';
            }
            if ($status === 'complete' && self::isExpired($dgd['received'])) {
                $status = 'expired';
            } elseif ($status === 'followup' && self::isExpired($dpp['received'])) {
                $status = 'expired';
            }
            $row = ['DPP' => $dpp, 'DGD' => $dgd];
            $state = $dgd + ['demands' => []];
        }

        return $row + [
            'status' => self::isExempt($case) ? 'exempt' : $status,
            'last' => $state['last'],
            'pending' => $state['pending'],
            'requests' => $state['requests'],
            'demands' => $state['demands'],
            'deadline' => $this->nearestDeadline($state),
        ];
    }

    /**
     * The earliest deadline that still matters: of an open request or demand, or of the last event.
     *
     * @param array<string, mixed> $state State with last, requests and demands.
     * @return \Cake\Datasource\EntityInterface|null Event with the deadline.
     */
    private function nearestDeadline(array $state): ?EntityInterface
    {
        $candidates = array_values($state['requests'] + $state['demands']);
        // A request or a demand counts only while it is open.
        if ($state['last'] && !in_array($state['last']->kind, ['request', 'demand'], true)) {
            $candidates[] = $state['last'];
        }

        return $this->earliestDue(array_filter($candidates, fn($event) => (bool)$event->date_due));
    }

    /**
     * @param array<\Cake\Datasource\EntityInterface> $events Events.
     * @return \Cake\Datasource\EntityInterface|null The one due first; events without a deadline come last.
     */
    private function earliestDue(array $events): ?EntityInterface
    {
        $first = null;
        $firstDay = '';
        foreach ($events as $event) {
            $day = $event->date_due ? self::day($event->date_due) : '9999-12-31';
            if (!$first || $day < $firstDay) {
                [$first, $firstDay] = [$event, $day];
            }
        }

        return $first;
    }

    /**
     * The event that usually comes next, offered as the default of the event form.
     *
     * @param \Cake\Datasource\EntityInterface $case Case with events.
     * @return array{kind: string, parent_id: string|null}
     */
    public function nextStep(EntityInterface $case): array
    {
        $row = $this->row($case);
        $open = $this->earliestDue(array_values($row['requests'] + $row['demands']));
        if ($open) {
            return ['kind' => $open->kind === 'request' ? 'supplement' : 'fulfilment', 'parent_id' => $open->id];
        }
        $kind = 'submission';
        if (isset($row['permit'])) {
            $permit = $row['permit'];
            if ($permit['state'] === 'issued') {
                return ['kind' => 'final', 'parent_id' => $permit['received']->id];
            }
            if ($permit['state'] === 'waiting') {
                // The first answer is usually a request to supplement the application.
                $kind = array_filter(
                    $this->effectiveEvents($case->events ?? []),
                    fn($event) => $event->kind === 'request',
                ) ? 'permit' : 'request';
            }
        } elseif ($row['DGD']['state'] === 'waiting' && $row['status'] !== 'followup') {
            $kind = $row['DPP']['received'] ? 'opinion' : 'conditions';
        }

        // The answered application is found when the event is saved (defaultParent).
        return ['kind' => $kind, 'parent_id' => null];
    }

    /**
     * The event a new response without an explicit related event refers to: the open application, or the
     * permit that has become final.
     *
     * Conditions arrive before opinions, so they answer the oldest open application and
     * every other response answers the latest one.
     *
     * @param array<\Cake\Datasource\EntityInterface> $events Events of the case in sequence order.
     * @param string $kind Kind of the new response.
     * @param string $type Type of the procedure.
     * @return string|null Event ID, or null if nothing is open.
     */
    public function defaultParent(array $events, string $kind, string $type = AuthorityType::OPINION): ?string
    {
        if (!in_array($kind, self::LINKED_KINDS, true)) {
            return null;
        }
        if (AuthorityType::isPermit($type)) {
            $permit = $this->permit(new Entity(['events' => $events]));

            return $kind === 'final' ? $permit['received']?->id : $this->pendingKey($permit['pending'], $kind);
        }
        $pending = $this->phase(new Entity(['events' => $events]), 'DGD')['pending'];

        return $this->pendingKey($pending, $kind);
    }

    /**
     * Close the application a response answers: the related one, or else the one it most likely refers to.
     *
     * @param array<string, \Cake\Datasource\EntityInterface> $pending Open applications.
     * @param \Cake\Datasource\EntityInterface $response Response event.
     * @return void
     */
    private function answer(array &$pending, EntityInterface $response): void
    {
        $key = $response->parent_id ? (string)$response->parent_id : $this->pendingKey($pending, $response->kind);
        if ($key !== null) {
            unset($pending[$key]);
        }
    }

    /**
     * @param array<string, \Cake\Datasource\EntityInterface> $pending Open applications in order.
     * @param string $kind Kind of the response.
     * @return string|null
     */
    private function pendingKey(array $pending, string $kind): ?string
    {
        if (!$pending) {
            return null;
        }

        return (string)($kind === 'conditions' ? array_key_first($pending) : array_key_last($pending));
    }

    /**
     * @param mixed $date Date object or ISO date string.
     * @return string Y-m-d
     */
    private static function day(mixed $date): string
    {
        // Cake's Date is not a DateTimeInterface and its string form is localized.
        return is_object($date) && method_exists($date, 'format') ?
            $date->format('Y-m-d') : substr((string)$date, 0, 10);
    }

    /**
     * Sort by event date, keeping the recorded order of events on the same day.
     *
     * @param array<\Cake\Datasource\EntityInterface> $events Events in recorded order.
     * @return array<\Cake\Datasource\EntityInterface>
     */
    private function chronological(array $events): array
    {
        $day = fn(EntityInterface $event): string => self::day($event->event_date);
        $indexed = [];
        foreach (array_values($events) as $position => $event) {
            $indexed[] = [$day($event), $position, $event];
        }
        usort($indexed, fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($indexed, 2);
    }

    /**
     * @param \Cake\Datasource\EntityInterface $project Project.
     * @param array<\Cake\Datasource\EntityInterface> $cases Cases.
     * @param array<\Cake\Datasource\EntityInterface> $reviews Reviews ordered by creation.
     * @return array<string, mixed>
     */
    public function summary(EntityInterface $project, array $cases, array $reviews): array
    {
        $list = [];
        $history = [];
        $opinionList = [];
        $opinionHistory = [];
        $rows = [];
        $missing = [];
        $required = 0;
        $complete = 0;
        $determined = true;
        $blocked = false;
        $exempt = 0;
        foreach ($cases as $case) {
            $data = $case->toArray();
            // The display order is not part of the procedure: reordering must not withdraw a confirmation.
            unset($data['events'], $data['authority'], $data['user'], $data['created'], $data['modified']);
            // The type decides below whether the case counts; confirmations older than it stay valid.
            unset($data['sort_order'], $data['type']);
            $data['contact_available'] = $case->authority !== null;
            $isOpinion = AuthorityType::of($case) === AuthorityType::OPINION;
            $list[$case->id] = $data;
            if ($isOpinion) {
                $opinionList[$case->id] = $data;
            }
            foreach ($case->events ?? [] as $event) {
                $eventData = $event->toArray();
                unset($eventData['user'], $eventData['event_documents']);
                $history[$event->id] = [
                    $eventData, $this->documentsHash($event, $project->id, $project->owner_id),
                ];
                if ($isOpinion) {
                    $opinionHistory[$event->id] = $history[$event->id];
                }
            }
            $row = $this->row($case);
            $rows[$case->id] = $row;
            // Only opinions are collected before the application for a permit.
            if (!$isOpinion) {
                continue;
            }
            if (self::isExempt($case)) {
                $exempt++;
                continue;
            }
            if (!$case->authority) {
                $determined = false;
            }
            $required++;
            if ($row['DGD']['state'] === 'complete' && !self::isExpired($row['DGD']['received'])) {
                $complete++;
            } else {
                $missing[] = $case->title;
            }
            foreach ([$row['DPP'], $row['DGD']] as $phaseState) {
                $blocked = $blocked || (bool)$phaseState['pending'] || (bool)$phaseState['requests'];
            }
        }
        // Forms are checked against all procedures, the readiness only against the opinions it confirms.
        $snapshotHash = $this->snapshot($list, $history);
        $readyHash = $this->snapshot($opinionList, $opinionHistory);
        $readyReview = null;
        foreach ($reviews as $review) {
            if ($review->kind === 'ready' || $review->kind === 'revoke') {
                $readyReview = $review;
            }
        }
        $collected = $determined && $opinionList !== [] && !$blocked && $required === $complete;
        $ready = $collected && $readyReview && $readyReview->kind === 'ready' &&
            $readyReview->snapshot_hash === $readyHash;

        return compact(
            'rows',
            'missing',
            'required',
            'complete',
            'exempt',
            'determined',
            'blocked',
            'snapshotHash',
            'readyHash',
            'collected',
            'ready',
            'readyReview',
        );
    }

    /**
     * @param array<string, mixed> $list Cases by ID.
     * @param array<string, mixed> $history Events by ID.
     * @return string
     */
    private function snapshot(array $list, array $history): string
    {
        ksort($list);
        ksort($history);

        return $this->hash([$this->hash($list), $history]);
    }

    /**
     * Describe the authority cases of a project (conditions, opinions, permits, deadlines) in plain scalars.
     *
     * The state is derived exactly as in the project view, so the AI assistant reports what users see.
     *
     * @param \Cake\Datasource\EntityInterface $project Project.
     * @param array<\Cake\Datasource\EntityInterface> $cases Cases with events, as loaded by cases().
     * @param array<\Cake\Datasource\EntityInterface> $reviews Reviews ordered by creation.
     * @return array<string, mixed>
     */
    public function toAIArray(EntityInterface $project, array $cases, array $reviews): array
    {
        $summary = $this->summary($project, $cases, $reviews);
        $states = self::states();
        $kinds = self::kinds();
        $types = AuthorityType::labels();
        $today = Date::today()->format('Y-m-d');
        $date = fn(mixed $value): ?string => $value ? self::day($value) : null;
        $response = function (?EntityInterface $event, string $kind) use ($date): ?array {
            if (!$event || $event->kind !== $kind) {
                return null;
            }

            return [
                'event_id' => $event->id,
                'date' => $date($event->event_date),
                'valid_until' => $date($event->date_valid),
                'expired' => self::isExpired($event),
                'documents' => $this->documentsToAIArray($event),
            ];
        };

        $caseList = [];
        foreach ($cases as $case) {
            $row = $summary['rows'][$case->id];
            $effective = $this->effectiveEvents($case->events ?? []);
            $effectiveIds = array_flip(array_map(fn($event) => (string)$event->id, $effective));
            $type = AuthorityType::of($case);
            $permit = $row['permit'] ?? null;

            $events = [];
            foreach ($case->events ?? [] as $event) {
                $events[] = [
                    'id' => $event->id,
                    'kind' => $event->kind,
                    'kind_label' => $kinds[$event->kind] ?? $event->kind,
                    'event_date' => $date($event->event_date),
                    'date_due' => $date($event->date_due),
                    'date_valid' => $date($event->date_valid),
                    'parent_id' => $event->parent_id,
                    'descript' => $event->descript,
                    // An invalidated event, or one that depends on it, no longer counts.
                    'effective' => $event->kind !== 'void' && isset($effectiveIds[(string)$event->id]),
                    'documents' => $this->documentsToAIArray($event),
                ];
            }

            $openItems = fn(array $items): array => array_values(array_map(function ($item) use ($date, $today) {
                $due = $date($item->date_due);

                return [
                    'event_id' => $item->id,
                    'event_date' => $date($item->event_date),
                    'date_due' => $due,
                    'overdue' => $due !== null && $due < $today,
                    'descript' => $item->descript,
                ];
            }, $items));

            $nextDue = null;
            if ($row['deadline']) {
                $due = $date($row['deadline']->date_due);
                $nextDue = [
                    'event_id' => $row['deadline']->id,
                    'kind' => $row['deadline']->kind,
                    'kind_label' => $kinds[$row['deadline']->kind] ?? $row['deadline']->kind,
                    'date_due' => $due,
                    'overdue' => $due < $today,
                ];
            }

            $caseList[] = [
                'id' => $case->id,
                'type' => $type,
                'type_label' => $types[$type] ?? $type,
                'title' => $case->title,
                'reference' => $case->reference,
                'descript' => $case->descript,
                'authority' => $case->authority?->title,
                'authority_available' => $case->authority !== null,
                'responsible' => $case->user?->name,
                'exempt_reason' => self::isExempt($case) ? $case->exempt_reason : null,
                'status' => $row['status'],
                'status_label' => $states[$row['status']] ?? $row['status'],
            ] + ($permit ? [
                'submitted' => $date($permit['submitted']?->event_date),
                'permit' => $response($permit['received'], 'permit'),
                'permit_final_since' => $date($permit['final']?->event_date),
                'rejection' => $response($permit['rejected'], 'rejection'),
                'open_demands' => $openItems($row['demands']),
            ] : [
                'conditions' => $response($row['DPP']['received'], 'conditions'),
                'opinion' => $response($row['DGD']['received'], 'opinion'),
            ]) + [
                'open_supplement_requests' => $openItems($row['requests']),
                'awaiting_response_since' => array_values(array_map(
                    fn($event) => $date($event->event_date),
                    $row['pending'],
                )),
                'next_due' => $nextDue,
                'events' => $events,
            ];
        }

        $review = $summary['readyReview'];

        return [
            'required_cases' => $summary['required'],
            'complete_cases' => $summary['complete'],
            'exempt_cases' => $summary['exempt'],
            'missing' => $summary['missing'],
            'authority_contact_missing' => !$summary['determined'],
            'responses_outstanding' => $summary['blocked'],
            'all_opinions_received' => $summary['collected'],
            'ready_for_submission' => $summary['ready'],
            'readiness_confirmed' => $review && $review->kind === 'ready' ? [
                'date' => (string)$review->created,
                'by' => $review->user?->name,
            ] : null,
            'cases' => $caseList,
        ];
    }

    /**
     * @param \Cake\Datasource\EntityInterface $event Event with its document links.
     * @return array<int, array<string, mixed>>
     */
    private function documentsToAIArray(EntityInterface $event): array
    {
        $documents = [];
        foreach ($event->event_documents ?? [] as $link) {
            if (!$link->document) {
                continue;
            }
            $documents[] = [
                'id' => $link->document_id,
                'role' => $link->role,
                'no' => $link->document->no,
                'title' => $link->document->title,
                'dat_issue' => $link->document->dat_issue ? self::day($link->document->dat_issue) : null,
            ];
        }

        return $documents;
    }

    /**
     * @param mixed $value Snapshot value.
     * @return string
     */
    private function hash(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }
}
