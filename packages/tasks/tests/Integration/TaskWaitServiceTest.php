<?php

declare(strict_types=1);

namespace Kontor\Tasks\Tests\Integration;

use Kontor\Core\Infrastructure\Persistence\OrganizationRepository;
use Kontor\Tasks\Application\TaskWaitService;
use Kontor\Tasks\Application\TaskWorkflowService;
use Kontor\Tasks\Domain\Task;
use Kontor\Tasks\Infrastructure\Persistence\TaskRepository;

final class TaskWaitServiceTest extends DatabaseTestCase
{
    private TaskWaitService $waits;
    private TaskRepository $tasks;
    private string $first;
    private string $second;
    private string $third;

    protected function setUp(): void
    {
        parent::setUp();

        $organizations = new OrganizationRepository($this->pdo);
        $this->tasks = new TaskRepository($this->pdo, $organizations);
        $this->waits = new TaskWaitService($this->pdo, $organizations);

        foreach (['first', 'second', 'third'] as $name) {
            $task = Task::create($this->organizationUid, ucfirst($name) . ' task', assignedTo: 7);
            $this->tasks->save($task);
            $this->{$name} = $task->uid->toString();
        }
    }

    public function test_a_task_waits_until_the_other_task_is_done(): void
    {
        $this->waits->waitForTask($this->organizationUid, $this->second, $this->first);

        $this->assertSame([$this->second => 'First task'], $this->waits->waiting($this->organizationUid));
        $this->assertSame(
            [$this->second],
            array_column($this->waits->waitingOn($this->organizationUid, $this->first), 'uid'),
        );

        (new TaskWorkflowService($this->tasks))->complete($this->first);

        $this->assertSame([], $this->waits->waiting($this->organizationUid));
        $this->assertFalse($this->waits->waitsOf($this->organizationUid, $this->second)[0]['holding']);
    }

    public function test_archiving_the_other_task_frees_the_one_waiting(): void
    {
        $this->waits->waitForTask($this->organizationUid, $this->second, $this->first);
        $this->tasks->archive($this->first);

        $this->assertSame([], $this->waits->waiting($this->organizationUid));
    }

    public function test_asking_twice_records_one_wait(): void
    {
        $wait = $this->waits->waitForTask($this->organizationUid, $this->second, $this->first);

        $this->assertSame($wait, $this->waits->waitForTask($this->organizationUid, $this->second, $this->first));
        $this->assertCount(1, $this->waits->waitsOf($this->organizationUid, $this->second));
    }

    public function test_a_task_cannot_wait_for_itself(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->waits->waitForTask($this->organizationUid, $this->first, $this->first);
    }

    public function test_a_circle_of_waiting_tasks_is_refused(): void
    {
        $this->waits->waitForTask($this->organizationUid, $this->second, $this->first);
        $this->waits->waitForTask($this->organizationUid, $this->third, $this->second);

        $this->expectException(\InvalidArgumentException::class);
        $this->waits->waitForTask($this->organizationUid, $this->first, $this->third);
    }

    public function test_a_written_wait_holds_until_it_is_ended(): void
    {
        $wait = $this->waits->waitForNote($this->organizationUid, $this->second, ' A reply from the client ');

        $this->assertSame(
            [$this->second => 'A reply from the client'],
            $this->waits->waiting($this->organizationUid),
        );

        // Another task cannot end it.
        $this->waits->stop($this->organizationUid, $this->third, $wait);
        $this->assertArrayHasKey($this->second, $this->waits->waiting($this->organizationUid));

        $this->waits->stop($this->organizationUid, $this->second, $wait);
        $this->assertSame([], $this->waits->waiting($this->organizationUid));
    }

    public function test_an_empty_written_wait_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->waits->waitForNote($this->organizationUid, $this->second, '   ');
    }

    public function test_a_waiting_task_is_left_out_of_the_assignee_open_list(): void
    {
        $this->waits->waitForTask($this->organizationUid, $this->second, $this->first);

        $open = array_map(
            static fn (Task $task): string => $task->uid->toString(),
            $this->tasks->openForAssignee($this->organizationUid, 7, 50),
        );

        $this->assertContains($this->first, $open);
        $this->assertNotContains($this->second, $open);
    }
}
