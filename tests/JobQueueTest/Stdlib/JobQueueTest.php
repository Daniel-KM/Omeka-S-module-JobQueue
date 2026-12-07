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

    /**
     * A job without ids to merge is the same job: it is not added twice, and
     * the user is warned.
     */
    public function testSameJobWithoutIdsToMergeIsNotAddedTwiceWithAWarning(): void
    {
        $writer = new \Laminas\Log\Writer\Mock();
        $this->getApplicationServiceLocator()->get('Omeka\Logger')->addWriter($writer);
        $this->jobQueue->setPolicy(new Policy([
            DummyJob::class => ['group' => 'test'],
        ]));

        $this->dispatchJob(['file' => 'a.csv']);
        $queued = $this->dispatchJob(['file' => 'b.csv']);
        $duplicate = $this->dispatchJob(['file' => 'b.csv']);

        $this->assertSame($queued->getId(), $duplicate->getId());
        $messages = array_column($writer->events, 'message');
        $this->assertCount(1, array_filter($messages, fn ($message) => strpos($message, 'is not added again') !== false));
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

    public function testKilledJobIsSetAsErrorWithItsDuration(): void
    {
        $settings = $this->getApplicationServiceLocator()->get('Omeka\Settings');
        $settings->delete('jobqueue_killed_jobs');
        $running = $this->dispatchJob(['ids' => [1]]);

        // A process killed by the server after three minutes.
        $started = (new \DateTime('-180 seconds'))->format('Y-m-d H:i:s');
        $this->connection()->update('job', ['status' => Job::STATUS_IN_PROGRESS, 'pid' => 4194305, 'started' => $started], ['id' => $running->getId()]);
        $this->jobQueue->process();

        $job = $this->connection()->fetchAssociative('SELECT status, ended, log FROM job WHERE id = ?', [$running->getId()]);
        $this->assertSame(Job::STATUS_ERROR, $job['status']);
        $this->assertNotNull($job['ended']);
        $this->assertStringContainsString('ended without closing it after', (string) $job['log']);
        $this->assertNull($this->state($running));

        $killed = $this->jobQueue->getKilledJobs();
        $this->assertSame($running->getId(), $killed[0]['job_id']);
        $this->assertGreaterThanOrEqual(180, $killed[0]['duration']);
        $this->assertLessThan(200, $killed[0]['duration']);
        $settings->delete('jobqueue_killed_jobs');
    }

    public function testKilledJobIsResumedFromItsCheckpoint(): void
    {
        $this->jobQueue->setPolicy(new Policy([
            DummyJob::class => ['group' => 'test', 'resume' => 2],
        ]));
        $running = $this->dispatchJob(['ids' => [1]]);
        $this->jobQueue->checkpoint($running->getId(), ['last_id' => 25]);

        $this->killJob($running);
        $this->jobQueue->process();

        $this->assertCount(2, $this->strategy->started);
        $resumedId = end($this->strategy->started);
        $this->jobIds[] = $resumedId;
        $resumed = $this->connection()->fetchAssociative('SELECT args, owner_id FROM job WHERE id = ?', [$resumedId]);
        $args = json_decode($resumed['args'], true);
        $this->assertSame(['last_id' => 25], $args['jobqueue_resume']);
        $this->assertSame(['last_id' => 25], $args['jobqueue_resume_start']);
        $this->assertSame(1, $args['jobqueue_resume_attempt']);
        $this->assertSame([1], $args['ids']);
        $this->assertEquals($running->getOwner()->getId(), $resumed['owner_id']);
    }

    public function testKilledJobWithoutProgressIsNotResumed(): void
    {
        $this->jobQueue->setPolicy(new Policy([
            DummyJob::class => ['group' => 'test', 'resume' => 2],
        ]));
        $running = $this->dispatchJob([
            'ids' => [1],
            'jobqueue_resume' => ['last_id' => 25],
            'jobqueue_resume_start' => ['last_id' => 25],
            'jobqueue_resume_attempt' => 1,
        ]);

        $this->killJob($running);
        $this->jobQueue->process();

        $this->assertSame([$running->getId()], $this->strategy->started);
        $this->assertSame(Job::STATUS_ERROR, $this->connection()->fetchOne('SELECT status FROM job WHERE id = ?', [$running->getId()]));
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

    /**
     * An install may keep hundreds of old jobs left "in progress" in the
     * database after a crash, without any process: they must never fill a
     * group and block the queue.
     */
    public function testOldJobsWithoutProcessDoNotBlockTheQueue(): void
    {
        $stalled = $this->insertStalledJobs(5, 4194305);

        $running = $this->dispatchJob(['ids' => [1]]);

        $this->assertSame([$running->getId()], $this->strategy->started);
        $this->assertSame(JobQueue::STATE_RUNNING, $this->state($running));
        $this->assertSame(count($stalled), (int) $this->connection()->fetchOne(
            'SELECT COUNT(id) FROM job WHERE id IN (' . implode(',', $stalled) . ') AND status = ?',
            [Job::STATUS_IN_PROGRESS]
        ));
    }

    /**
     * A job dispatched outside the queue, for example by a script, fills the
     * group too, else the limit would be exceeded.
     */
    public function testJobRunningOutsideTheQueueFillsTheGroup(): void
    {
        $outside = $this->insertStalledJobs(1, getmypid())[0];

        $queued = $this->dispatchJob(['ids' => [1]]);

        $this->assertSame([], $this->strategy->started);
        $this->assertSame(JobQueue::STATE_QUEUED, $this->state($queued));

        // The job ends: the next one starts.
        $this->connection()->update('job', ['status' => Job::STATUS_COMPLETED], ['id' => $outside]);
        $this->assertSame(1, $this->jobQueue->process());
        $this->assertSame([$queued->getId()], $this->strategy->started);
    }

    /**
     * @return int[] The ids of the jobs.
     */
    protected function insertStalledJobs(int $count, int $pid): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $this->connection()->insert('job', [
                'status' => Job::STATUS_IN_PROGRESS,
                'class' => DummyJob::class,
                'args' => json_encode(['ids' => [900 + $i]]),
                'pid' => $pid,
                'started' => (new \DateTime('-1 year'))->format('Y-m-d H:i:s'),
            ]);
            $id = (int) $this->connection()->lastInsertId();
            $ids[] = $id;
            $this->jobIds[] = $id;
        }
        return $ids;
    }

    protected function dispatchJob(array $args): Job
    {
        $job = $this->dispatcher()->dispatch(DummyJob::class, $args);
        $this->jobIds[] = $job->getId();
        return $job;
    }

    protected function killJob(Job $job): void
    {
        // A process that does not exist.
        $this->connection()->update(
            'job',
            ['status' => Job::STATUS_IN_PROGRESS, 'pid' => 4194305, 'started' => (new \DateTime('-180 seconds'))->format('Y-m-d H:i:s')],
            ['id' => $job->getId()]
        );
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
