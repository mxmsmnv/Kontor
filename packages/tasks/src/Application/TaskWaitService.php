<?php

declare(strict_types=1);

namespace Kontor\Tasks\Application;

use Kontor\Core\Infrastructure\Persistence\OrganizationRepository;
use Kontor\SDK\ValueObjects\Uid;

/**
 * A task can wait for another task, or for something outside Kontor
 * written as a few words.
 *
 * Nothing is stored on the task. A wait is a row in kontor_relations, and a
 * task is waiting for as long as the task it points at is open, or until a
 * written wait is ended by hand. So finishing one task frees the next with
 * no extra step.
 */
final class TaskWaitService
{
    private const TYPE = 'waits_for';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly OrganizationRepository $organizations,
    ) {
    }

    public function waitForTask(string $organizationUid, string $taskUid, string $otherUid, ?int $userId = null): string
    {
        if ($taskUid === $otherUid) {
            throw new \InvalidArgumentException('A task cannot wait for itself.');
        }
        // Two tasks waiting for each other would both vanish from the list.
        if (in_array($taskUid, $this->chainFrom($organizationUid, $otherUid), true)) {
            throw new \InvalidArgumentException('That task is already waiting for this one.');
        }
        foreach ($this->waitsOf($organizationUid, $taskUid) as $wait) {
            if ($wait['taskUid'] === $otherUid) {
                return $wait['uid'];
            }
        }

        return $this->insert($organizationUid, $taskUid, 'task', $otherUid, [], $userId);
    }

    public function waitForNote(string $organizationUid, string $taskUid, string $text, ?int $userId = null): string
    {
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Say what the task is waiting for.');
        }

        return $this->insert($organizationUid, $taskUid, 'note', Uid::generate()->toString(), ['text' => $text], $userId);
    }

    public function stop(string $organizationUid, string $taskUid, string $waitUid): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE kontor_relations SET archived_at = :now
             WHERE uid = :uid AND organization_id = :organization_id
               AND source_type = \'task\' AND source_uid = :task AND relation_type = :type'
        );
        $statement->execute([
            'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'uid' => $waitUid,
            'organization_id' => $this->organizations->internalIdOf($organizationUid),
            'task' => $taskUid,
            'type' => self::TYPE,
        ]);
    }

    /**
     * What a task waits for, whether or not each wait is still holding it up.
     *
     * @return array<int, array{uid: string, taskUid: ?string, label: string, holding: bool}>
     */
    public function waitsOf(string $organizationUid, string $taskUid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT r.uid, r.target_type, r.target_uid, r.metadata_json, t.title, t.status, t.archived_at
             FROM kontor_relations r
             LEFT JOIN kontor_tasks t ON r.target_type = \'task\' AND t.uid = r.target_uid
             WHERE r.organization_id = :organization_id AND r.archived_at IS NULL
               AND r.relation_type = :type AND r.source_type = \'task\' AND r.source_uid = :task
             ORDER BY r.id'
        );
        $statement->execute([
            'organization_id' => $this->organizations->internalIdOf($organizationUid),
            'type' => self::TYPE,
            'task' => $taskUid,
        ]);
        $waits = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $isTask = $row['target_type'] === 'task';
            $metadata = $row['metadata_json'] !== null ? json_decode((string) $row['metadata_json'], true) : [];
            $waits[] = [
                'uid' => (string) $row['uid'],
                'taskUid' => $isTask ? (string) $row['target_uid'] : null,
                'label' => $isTask ? (string) ($row['title'] ?? 'A task that has gone') : (string) ($metadata['text'] ?? ''),
                'holding' => !$isTask
                    || (in_array($row['status'], ['open', 'in_progress'], true) && $row['archived_at'] === null),
            ];
        }

        return $waits;
    }

    /**
     * Open tasks that wait for this one.
     *
     * @return array<int, array{uid: string, title: string}>
     */
    public function waitingOn(string $organizationUid, string $taskUid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.uid, t.title FROM kontor_relations r
             JOIN kontor_tasks t ON t.uid = r.source_uid
             WHERE r.organization_id = :organization_id AND r.archived_at IS NULL
               AND r.relation_type = :type AND r.source_type = \'task\'
               AND r.target_type = \'task\' AND r.target_uid = :task
               AND t.status IN (\'open\', \'in_progress\') AND t.archived_at IS NULL
             ORDER BY t.due_at IS NULL, t.due_at, t.id'
        );
        $statement->execute([
            'organization_id' => $this->organizations->internalIdOf($organizationUid),
            'type' => self::TYPE,
            'task' => $taskUid,
        ]);

        return array_map(
            static fn (array $row): array => ['uid' => (string) $row['uid'], 'title' => (string) $row['title']],
            $statement->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    /**
     * Every task that is being held up now, with what it waits for.
     *
     * @return array<string, string> task uid => what it waits for
     */
    public function waiting(string $organizationUid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT r.source_uid, r.target_type, r.metadata_json, t.title
             FROM kontor_relations r
             LEFT JOIN kontor_tasks t ON r.target_type = \'task\' AND t.uid = r.target_uid
             WHERE r.organization_id = :organization_id AND r.archived_at IS NULL
               AND r.relation_type = :type AND r.source_type = \'task\'
               AND (r.target_type = \'note\'
                 OR (t.status IN (\'open\', \'in_progress\') AND t.archived_at IS NULL))
             ORDER BY r.id'
        );
        $statement->execute([
            'organization_id' => $this->organizations->internalIdOf($organizationUid),
            'type' => self::TYPE,
        ]);
        $waiting = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $metadata = $row['metadata_json'] !== null ? json_decode((string) $row['metadata_json'], true) : [];
            $label = $row['target_type'] === 'task' ? (string) $row['title'] : (string) ($metadata['text'] ?? '');
            $uid = (string) $row['source_uid'];
            $waiting[$uid] = isset($waiting[$uid]) ? $waiting[$uid] . '; ' . $label : $label;
        }

        return $waiting;
    }

    /**
     * A task and everything it waits for, directly or through other tasks.
     *
     * @return string[]
     */
    private function chainFrom(string $organizationUid, string $taskUid): array
    {
        $seen = [$taskUid];
        $queue = [$taskUid];
        while ($queue !== []) {
            foreach ($this->waitsOf($organizationUid, array_shift($queue)) as $wait) {
                if ($wait['taskUid'] !== null && !in_array($wait['taskUid'], $seen, true)) {
                    $seen[] = $wait['taskUid'];
                    $queue[] = $wait['taskUid'];
                }
            }
        }

        return $seen;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function insert(
        string $organizationUid,
        string $taskUid,
        string $targetType,
        string $targetUid,
        array $metadata,
        ?int $userId,
    ): string {
        $uid = Uid::generate()->toString();
        $statement = $this->pdo->prepare(
            'INSERT INTO kontor_relations
                (uid, organization_id, source_type, source_uid, target_type, target_uid, relation_type, direction,
                 metadata_json, created_at, created_by)
             VALUES
                (:uid, :organization_id, \'task\', :source_uid, :target_type, :target_uid, :type, \'directed\',
                 :metadata_json, :created_at, :created_by)'
        );
        $statement->execute([
            'uid' => $uid,
            'organization_id' => $this->organizations->internalIdOf($organizationUid),
            'source_uid' => $taskUid,
            'target_type' => $targetType,
            'target_uid' => $targetUid,
            'type' => self::TYPE,
            'metadata_json' => $metadata !== [] ? json_encode($metadata, JSON_THROW_ON_ERROR) : null,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'created_by' => $userId,
        ]);

        return $uid;
    }
}
