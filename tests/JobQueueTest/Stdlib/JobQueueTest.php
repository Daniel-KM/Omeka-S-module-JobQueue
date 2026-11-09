<?php declare(strict_types=1);

namespace JobQueueTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use JobQueue\Stdlib\JobQueue;
use JobQueue\Stdlib\Policy;
use JobQueueTest\Job\DummyJob;
use Omeka\Entity\Job;
use Omeka\Job\DispatchStrategy\StrategyInterface;

class JobQueueTest extends AbstractHttpControllerTestCase
{
    /**
     * @var \JobQueue\Stdlib\JobQueue
     */
    protected $jobQueue;

    /**
     * Strategy that records the started jobs instead of running them.
     *
     * @var \Omeka\Job\DispatchStrategy\StrategyInterface
     */
    protected $strategy;

    /**
     * @var int[]
     */
    protected $jobIds = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAsAdmin();

        $this->strategy = new class implements StrategyInterface {
            public $started = [];

            public function send(Job $job): void
            {
                $this->started[] = $job->getId();
            }
        };

        $this->jobQueue = $this->getApplicationServiceLocator()->get('JobQueue\JobQueue');
        $this->jobQueue
            ->setStrategy($this->strategy)
            ->setPolicy(new Policy([
                DummyJob::class => ['group' => 'test', 'group_all' => 'test_all', 'merge' => ['ids']],
            ]))
            ->setLimits(['test' => 1]);
    }

    public function tearDown(): void
    {
        if ($this->jobIds) {
            $this->connection()->executeStatement('DELETE FROM job WHERE id IN (' . implode(',', array_unique($this->jobIds)) . ')');
        }
        parent::tearDown();
    }

    public function testFirstJobStartsAndTheSameJobIsMergedWhileQueued(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $queued = $this->dispatchJob(['ids' => [2]]);
        $merged = $this->dispatchJob(['ids' => [2, 3]]);

        $this->assertSame([$running->getId()], $this->strategy->started);
        $this->assertSame(JobQueue::STATE_RUNNING, $this->state($running));
        $this->assertSame(JobQueue::STATE_QUEUED, $this->state($queued));
        $this->assertSame($queued->getId(), $merged->getId());
        $this->assertSame(['ids' => [2, 3]], $merged->getArgs());
        $this->assertSame(2, $this->countRows());
    }

    public function testGroupLimitQueuesTheOtherJobs(): void
    {
        $running = $this->dispatchJob(['ids' => [1], 'mode' => 'a']);
        $queued = $this->dispatchJob(['ids' => [1], 'mode' => 'b']);

        $this->assertSame([$running->getId()], $this->strategy->started);
        $this->assertSame(JobQueue::STATE_QUEUED, $this->state($queued));
    }

    public function testJobForAllUsesItsOwnGroup(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $all = $this->dispatchJob(['mode' => 'all']);

        $this->assertSame([$running->getId(), $all->getId()], $this->strategy->started);
        $this->assertSame('test_all', $this->connection()->fetchOne('SELECT job_group FROM job_queue WHERE job_id = ?', [$all->getId()]));
    }

    public function testEndOfAJobStartsTheNextOne(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $queued = $this->dispatchJob(['ids' => [2]]);

        $this->connection()->update('job', ['status' => Job::STATUS_COMPLETED], ['id' => $running->getId()]);
        $this->jobQueue->onJobEnd($running->getId());

        $this->assertSame([$running->getId(), $queued->getId()], $this->strategy->started);
        $this->assertNull($this->state($running));
        $this->assertSame(JobQueue::STATE_RUNNING, $this->state($queued));
    }

    public function testCrashedJobReleasesItsPlace(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $queued = $this->dispatchJob(['ids' => [2]]);

        // A process that does not exist.
        $this->connection()->update('job', ['status' => Job::STATUS_IN_PROGRESS, 'pid' => 4194305], ['id' => $running->getId()]);
        $this->assertSame(1, $this->jobQueue->process());

        $this->assertSame([$running->getId(), $queued->getId()], $this->strategy->started);
    }

    public function testQueuedJobStoppedByTheUserNeverStarts(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $queued = $this->dispatchJob(['ids' => [2]]);

        $this->connection()->update('job', ['status' => Job::STATUS_STOPPING], ['id' => $queued->getId()]);
        $this->connection()->update('job', ['status' => Job::STATUS_COMPLETED], ['id' => $running->getId()]);
        $this->assertSame(0, $this->jobQueue->process());

        $this->assertSame(0, $this->countRows());
        $this->assertSame(Job::STATUS_STOPPED, $this->connection()->fetchOne('SELECT status FROM job WHERE id = ?', [$queued->getId()]));
    }

    public function testExplicitStrategyBypassesTheQueue(): void
    {
        $job = $this->dispatcher()->dispatch(DummyJob::class, ['ids' => [1]], $this->strategy);
        $this->jobIds[] = $job->getId();

        $this->assertSame([$job->getId()], $this->strategy->started);
        $this->assertSame(0, $this->countRows());
    }

    public function testFlushStartsAllQueuedJobs(): void
    {
        $running = $this->dispatchJob(['ids' => [1]]);
        $queued = $this->dispatchJob(['ids' => [2]]);
        $other = $this->dispatchJob(['ids' => [3], 'mode' => 'b']);

        $this->assertSame(2, $this->jobQueue->flush());
        $this->assertSame([$running->getId(), $queued->getId(), $other->getId()], $this->strategy->started);
    }

    protected function dispatchJob(array $args): Job
    {
        $job = $this->dispatcher()->dispatch(DummyJob::class, $args);
        $this->jobIds[] = $job->getId();
        return $job;
    }

    protected function dispatcher(): \Omeka\Job\Dispatcher
    {
        return $this->getApplicationServiceLocator()->get(\Omeka\Job\Dispatcher::class);
    }

    protected function connection(): \Doctrine\DBAL\Connection
    {
        return $this->getApplicationServiceLocator()->get('Omeka\Connection');
    }

    protected function state(Job $job): ?string
    {
        return $this->connection()->fetchOne('SELECT state FROM job_queue WHERE job_id = ?', [$job->getId()]) ?: null;
    }

    protected function countRows(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(id) FROM job_queue WHERE job_id IN (' . implode(',', $this->jobIds ?: [0]) . ')'
        );
    }
}
