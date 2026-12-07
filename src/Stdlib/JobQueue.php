<?php declare(strict_types=1);

namespace JobQueue\Stdlib;

use DateTime;
use Doctrine\DBAL\Connection;
use JobQueue\Job\DispatchStrategy\Queue;
use Laminas\EventManager\Event;
use Laminas\Log\Logger;
use Omeka\Entity\Job;
use Omeka\Job\DispatchStrategy\StrategyInterface;
use Psr\Container\ContainerInterface;

/**
 * Queue of the background jobs, without daemon.
 *
 * - A job dispatched again with the same args before it starts is merged into
 *   the queued one (see Policy).
 * - A job of a limited group waits while the group is full, and a job with a
 *   rule waits while the same job is running.
 * - The queue is processed when a job ends, when a job is dispatched, when the
 *   list of jobs is displayed, by the task of the module Cron and by a script
 *   for the server cron.
 *
 * The named lock of the database protects the queue between processes, and it
 * is released by the database when a process dies.
 */
class JobQueue
{
    const LOCK = 'omeka_job_queue';

    const STATE_QUEUED = 'queued';
    const STATE_RUNNING = 'running';

    /**
     * Delay after which a job that did not start is released, in seconds.
     */
    const NOT_STARTED_DELAY = 900;

    /**
     * Number of killed jobs kept to estimate the limit of the server.
     */
    const KILLED_MAX = 20;

    /**
     * @var \Psr\Container\ContainerInterface
     */
    protected $services;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \JobQueue\Stdlib\Policy
     */
    protected $policy;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var array
     */
    protected $limits;

    /**
     * @var \Omeka\Job\DispatchStrategy\StrategyInterface|null
     */
    protected $strategy;

    /**
     * Group and key of the job being dispatched, between the event and the
     * strategy.
     *
     * @var array|null
     */
    protected $pending;

    /**
     * @var int
     */
    protected $lockLevel = 0;

    /**
     * Ids of the killed jobs to resume once the lock is released.
     *
     * @var int[]
     */
    protected $toResume = [];

    public function __construct(
        ContainerInterface $services,
        Connection $connection,
        Policy $policy,
        Logger $logger,
        array $limits
    ) {
        $this->services = $services;
        $this->connection = $connection;
        $this->policy = $policy;
        $this->logger = $logger;
        $this->limits = $limits;
    }

    public function getPolicy(): Policy
    {
        return $this->policy;
    }

    public function setPolicy(Policy $policy): self
    {
        $this->policy = $policy;
        return $this;
    }

    public function setLimits(array $limits): self
    {
        $this->limits = $limits;
        return $this;
    }

    /**
     * Strategy that starts the jobs, by default the one of the config.
     */
    public function getStrategy(): StrategyInterface
    {
        return $this->strategy
            ?? $this->strategy = $this->services->get('Omeka\Job\DispatchStrategy');
    }

    public function setStrategy(StrategyInterface $strategy): self
    {
        $this->strategy = $strategy;
        return $this;
    }

    public function limit(string $group): int
    {
        return max(0, (int) ($this->limits[$group] ?? 0));
    }

    /**
     * Merge the job into a queued one or route it to the queue.
     *
     * Listener of the event "job.dispatch.pre" of the dispatcher of Common.
     */
    public function onDispatchPre(Event $event): ?Job
    {
        // A strategy set by the caller is kept, for example the synchronous one
        // in the upgrade of a module or in the tests.
        if ($event->getParam('strategy')
            || $this->getStrategy() instanceof \Omeka\Job\DispatchStrategy\Synchronous
        ) {
            return null;
        }

        $class = (string) $event->getParam('class');
        $args = $event->getParam('args');
        $args = is_array($args) ? $args : null;
        $group = $this->policy->group($class, $args);
        $owner = $this->services->get('Omeka\AuthenticationService')->getIdentity();
        $key = $this->policy->key($class, $args, $owner ? (int) $owner->getId() : null);
        if ($key === null && !$this->limit($group)) {
            return null;
        }

        $this->lock();

        if ($key !== null) {
            $queued = $this->connection->fetchAssociative(
                <<<'SQL'
                    SELECT job_queue.job_id, job.args
                    FROM job_queue
                    INNER JOIN job ON job.id = job_queue.job_id
                    WHERE job_queue.queue_key = :key
                        AND job_queue.state = :state
                        AND job.status = :status
                    ORDER BY job_queue.id
                    LIMIT 1
                    SQL,
                ['key' => $key, 'state' => self::STATE_QUEUED, 'status' => Job::STATUS_STARTING]
            );
            if ($queued) {
                $merged = $this->policy->merge($class, json_decode((string) $queued['args'], true) ?: null, $args);
                $this->connection->update(
                    'job',
                    ['args' => $merged ? json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null],
                    ['id' => $queued['job_id']]
                );
                $this->unlock();
                $entityManager = $this->services->get('Omeka\EntityManager');
                $job = $entityManager->find(Job::class, (int) $queued['job_id']);
                if ($job) {
                    $entityManager->refresh($job);
                    // A job without lists of ids to merge is the same job, so
                    // the user is warned that it is not added twice.
                    if (empty($this->policy->rule($class)['merge'])) {
                        $this->warnDuplicate($job);
                    }
                }
                return $job;
            }
        }

        // The lock is kept until the job is created and sent to the queue, so
        // the same job cannot be queued twice by concurrent requests.
        $this->pending = ['group' => $group, 'key' => $key, 'overlap' => !empty($this->policy->rule($class)['overlap'])];
        $event->setParam('strategy', new Queue($this));
        return null;
    }

    /**
     * Warn that a job is not added, since the same job is already queued.
     */
    protected function warnDuplicate(Job $job): void
    {
        $message = new \Common\Stdlib\PsrMessage(
            'The same job is already waiting to start (job #{job_id}), so it is not added again.', // @translate
            ['job_id' => $job->getId()]
        );
        $this->logger->notice($message->getMessage(), $message->getContext());
        if (PHP_SAPI !== 'cli') {
            $this->services->get('ControllerPluginManager')->get('messenger')->addWarning($message);
        }
    }

    /**
     * Start the job or queue it.
     *
     * Called by the strategy Queue.
     */
    public function send(Job $job): void
    {
        $pending = $this->pending ?? [
            'group' => $this->policy->group($job->getClass(), $job->getArgs()),
            'key' => null,
            'overlap' => false,
        ];
        $this->pending = null;

        if (!$this->lockLevel) {
            $this->lock();
        }
        try {
            $start = $this->canStart($pending['group'], $pending['key'], $pending['overlap']);
            $this->connection->insert('job_queue', [
                'job_id' => $job->getId(),
                'job_group' => $pending['group'],
                'queue_key' => $pending['key'],
                'state' => $start ? self::STATE_RUNNING : self::STATE_QUEUED,
                'created' => (new DateTime('now'))->format('Y-m-d H:i:s'),
                'started' => $start ? (new DateTime('now'))->format('Y-m-d H:i:s') : null,
            ]);
        } finally {
            $this->unlock(true);
        }

        if ($start) {
            $this->getStrategy()->send($job);
            return;
        }

        $this->logger->notice(
            'The job #{job_id} is queued in the group "{group}": it will start when a place is available.', // @translate
            ['job_id' => $job->getId(), 'group' => $pending['group']]
        );
    }

    /**
     * Start the queued jobs that can run.
     *
     * @return int Number of started jobs.
     */
    public function process(): int
    {
        if (!$this->hasRows()) {
            return 0;
        }

        $this->lock();
        try {
            $this->releaseEnded();

            $outside = $this->runningOutsideQueue();
            $running = $outside['groups'];
            $runningKeys = $outside['keys'];
            foreach ($this->connection->fetchAllAssociative(
                'SELECT job_group, queue_key FROM job_queue WHERE state = ?',
                [self::STATE_RUNNING]
            ) as $row) {
                $running[$row['job_group']] = ($running[$row['job_group']] ?? 0) + 1;
                if ($row['queue_key'] !== null) {
                    $runningKeys[$row['queue_key']] = true;
                }
            }

            $toStart = [];
            $now = (new DateTime('now'))->format('Y-m-d H:i:s');
            $rows = $this->connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT job_queue.id, job_queue.job_id, job_queue.job_group, job_queue.queue_key, job.class, job.status
                    FROM job_queue
                    INNER JOIN job ON job.id = job_queue.job_id
                    WHERE job_queue.state = ?
                    ORDER BY job_queue.id
                    SQL,
                [self::STATE_QUEUED]
            );
            foreach ($rows as $row) {
                // A queued job stopped by the user never starts.
                if ($row['status'] !== Job::STATUS_STARTING) {
                    $this->connection->delete('job_queue', ['id' => $row['id']]);
                    if ($row['status'] === Job::STATUS_STOPPING) {
                        $this->connection->update(
                            'job',
                            ['status' => Job::STATUS_STOPPED, 'ended' => $now],
                            ['id' => $row['job_id']]
                        );
                    }
                    continue;
                }
                $group = $row['job_group'];
                $limit = $this->limit($group);
                if ($limit && ($running[$group] ?? 0) >= $limit) {
                    continue;
                }
                $key = $row['queue_key'];
                if ($key !== null
                    && isset($runningKeys[$key])
                    && empty($this->policy->rule($row['class'])['overlap'])
                ) {
                    continue;
                }
                $this->connection->update(
                    'job_queue',
                    ['state' => self::STATE_RUNNING, 'started' => $now],
                    ['id' => $row['id']]
                );
                $running[$group] = ($running[$group] ?? 0) + 1;
                if ($key !== null) {
                    $runningKeys[$key] = true;
                }
                $toStart[] = (int) $row['job_id'];
            }
        } finally {
            $this->unlock(true);
        }

        $this->resumeKilledJobs();

        if (!$toStart) {
            return 0;
        }

        $entityManager = $this->services->get('Omeka\EntityManager');
        $dispatcher = $this->services->get(\Omeka\Job\Dispatcher::class);
        $started = 0;
        foreach ($toStart as $jobId) {
            $job = $entityManager->find(Job::class, $jobId);
            if (!$job) {
                $this->connection->delete('job_queue', ['job_id' => $jobId]);
                continue;
            }
            $dispatcher->send($job, $this->getStrategy());
            ++$started;
        }
        return $started;
    }

    /**
     * Release the place of an ended job and start the next ones.
     *
     * Called at the end of the process of a job.
     */
    public function onJobEnd(int $jobId): void
    {
        try {
            $this->connection->delete('job_queue', ['job_id' => $jobId]);
            $this->process();
        } catch (\Throwable $e) {
            $this->logger->err(
                'The queue of jobs cannot be processed: {message}', // @translate
                ['message' => $e->getMessage()]
            );
        }
    }

    /**
     * Start all the queued jobs without limit, for example on uninstall.
     */
    public function flush(): int
    {
        if (!$this->hasRows()) {
            return 0;
        }
        $this->limits = [];
        $this->policy = new Policy([]);
        $this->connection->executeStatement(
            'UPDATE job_queue SET queue_key = NULL WHERE state = ?',
            [self::STATE_QUEUED]
        );
        return $this->process();
    }

    protected function canStart(string $group, ?string $key, bool $overlap): bool
    {
        $this->releaseEnded();
        $outside = $this->runningOutsideQueue();
        $limit = $this->limit($group);
        if ($limit) {
            $running = (int) $this->connection->fetchOne(
                'SELECT COUNT(id) FROM job_queue WHERE state = ? AND job_group = ?',
                [self::STATE_RUNNING, $group]
            );
            $running += $outside['groups'][$group] ?? 0;
            if ($running >= $limit) {
                return false;
            }
        }
        if ($key !== null && !$overlap) {
            if (isset($outside['keys'][$key])) {
                return false;
            }
            return !$this->connection->fetchOne(
                'SELECT id FROM job_queue WHERE state = ? AND queue_key = ? LIMIT 1',
                [self::STATE_RUNNING, $key]
            );
        }
        return true;
    }

    /**
     * List the jobs that run outside the queue, by group and by key.
     *
     * A job may be dispatched without the queue, for example by the script
     * "task.php" of the module Easy Admin, by the script "perform-job.php" of
     * the core or with an explicit strategy, so it is counted too, else the
     * limit of a group could be exceeded.
     *
     * Only the jobs with a living process are counted: an install may keep
     * hundreds of old jobs left "in progress" in the database after a crash,
     * and they must never block the queue. When the processes cannot be
     * checked on this server, no job is counted, for the same reason.
     *
     * @return array Keys "groups" (count by group) and "keys" (used keys).
     */
    protected function runningOutsideQueue(): array
    {
        $result = ['groups' => [], 'keys' => []];
        if (!$this->canCheckProcesses()) {
            return $result;
        }
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT job.class, job.args, job.owner_id, job.pid
                FROM job
                LEFT JOIN job_queue ON job_queue.job_id = job.id
                WHERE job.status IN (?, ?)
                    AND job.pid IS NOT NULL
                    AND job_queue.id IS NULL
                SQL,
            [Job::STATUS_IN_PROGRESS, Job::STATUS_STOPPING]
        );
        foreach ($rows as $row) {
            if (!$this->isProcessAlive((int) $row['pid'])) {
                continue;
            }
            $args = $row['args'] ? json_decode((string) $row['args'], true) : [];
            $args = is_array($args) ? $args : [];
            $group = $this->policy->group($row['class'], $args);
            $result['groups'][$group] = ($result['groups'][$group] ?? 0) + 1;
            $key = $this->policy->key($row['class'], $args, $row['owner_id'] === null ? null : (int) $row['owner_id']);
            if ($key !== null) {
                $result['keys'][$key] = true;
            }
        }
        return $result;
    }

    /**
     * Release the places of the jobs that ended, crashed or never started.
     */
    protected function releaseEnded(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT job_queue.id, job_queue.job_id, job_queue.started, job.status, job.pid
                FROM job_queue
                LEFT JOIN job ON job.id = job_queue.job_id
                WHERE job_queue.state = ?
                SQL,
            [self::STATE_RUNNING]
        );
        $notStarted = time() - self::NOT_STARTED_DELAY;
        foreach ($rows as $row) {
            $release = false;
            if (!in_array($row['status'], [Job::STATUS_STARTING, Job::STATUS_IN_PROGRESS, Job::STATUS_STOPPING], true)) {
                $release = true;
            } elseif ($row['pid']) {
                if (!$this->isProcessAlive((int) $row['pid'])) {
                    $release = true;
                    $this->closeKilledJob((int) $row['job_id']);
                }
            } elseif ($row['status'] === Job::STATUS_STARTING && strtotime((string) $row['started']) < $notStarted) {
                $release = true;
                $this->logger->warn(
                    'The job #{job_id} did not start: its place in the queue is released. Check the php-cli.', // @translate
                    ['job_id' => $row['job_id']]
                );
            }
            if ($release) {
                $this->connection->delete('job_queue', ['id' => $row['id']]);
            }
        }
    }

    /**
     * Close a job whose process died without closing it, and keep its duration.
     *
     * A process killed by the server, for example by a limit of duration on a
     * shared host, cannot close its job, so it remains "in progress" forever.
     */
    protected function closeKilledJob(int $jobId): void
    {
        $job = $this->connection->fetchAssociative(
            'SELECT class, args, status, started FROM job WHERE id = ?',
            [$jobId]
        );
        if (!$job) {
            return;
        }

        $now = new DateTime('now');
        $duration = $job['started'] ? max(0, $now->getTimestamp() - strtotime((string) $job['started'])) : null;
        $status = $job['status'] === Job::STATUS_STOPPING ? Job::STATUS_STOPPED : Job::STATUS_ERROR;
        // Same format than the log writer of the jobs.
        $message = sprintf(
            '%s ERR (3): The process of the job ended without closing it after %s seconds: the server may limit the duration of the processes.',
            $now->format('c'),
            $duration ?? '?'
        );
        $this->connection->executeStatement(
            'UPDATE job SET status = ?, ended = ?, log = CONCAT(COALESCE(log, ""), ?) WHERE id = ?',
            [$status, $now->format('Y-m-d H:i:s'), $message . PHP_EOL, $jobId]
        );

        $this->logger->err(
            'The process of the job #{job_id} ended without closing it after {duration} seconds: the job is set as error and its place in the queue is released. The server may limit the duration of the processes.', // @translate
            ['job_id' => $jobId, 'duration' => $duration ?? '?']
        );

        if ($status === Job::STATUS_ERROR && $this->isResumable($job['class'], (string) $job['args'])) {
            $this->toResume[] = $jobId;
        }

        if ($duration !== null && $status === Job::STATUS_ERROR) {
            $settings = $this->services->get('Omeka\Settings');
            $killed = $settings->get('jobqueue_killed_jobs') ?: [];
            array_unshift($killed, [
                'job_id' => $jobId,
                'class' => $job['class'],
                'duration' => $duration,
                'date' => $now->format('Y-m-d H:i:s'),
            ]);
            $settings->set('jobqueue_killed_jobs', array_slice($killed, 0, self::KILLED_MAX));
        }
    }

    /**
     * Save the state of a running job, so it can be resumed if it is killed.
     *
     * The state is stored in the arg "jobqueue_resume" of the job, that the job
     * reads when it starts. The job should save it after each step that is
     * committed, for example the last processed id.
     */
    public function checkpoint(int $jobId, array $state): void
    {
        $args = $this->connection->fetchOne('SELECT args FROM job WHERE id = ?', [$jobId]);
        $args = $args ? json_decode((string) $args, true) : [];
        $args = is_array($args) ? $args : [];
        $args['jobqueue_resume'] = $state;
        $this->connection->update(
            'job',
            ['args' => json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            ['id' => $jobId]
        );
    }

    /**
     * Check if a killed job can be resumed: its rule allows it, the maximum
     * number of attempts is not reached and it progressed since its start.
     */
    protected function isResumable(string $class, string $args): bool
    {
        $max = (int) ($this->policy->rule($class)['resume'] ?? 0);
        if ($max <= 0) {
            return false;
        }
        $args = json_decode($args, true);
        if (!is_array($args) || empty($args['jobqueue_resume'])) {
            return false;
        }
        return (int) ($args['jobqueue_resume_attempt'] ?? 0) < $max
            && $args['jobqueue_resume'] !== ($args['jobqueue_resume_start'] ?? null);
    }

    /**
     * Dispatch again the killed jobs from their last state, with their owner.
     */
    protected function resumeKilledJobs(): void
    {
        $jobIds = array_unique($this->toResume);
        $this->toResume = [];
        if (!$jobIds) {
            return;
        }
        $dispatcher = $this->services->get(\Omeka\Job\Dispatcher::class);
        $entityManager = $this->services->get('Omeka\EntityManager');
        $storage = $this->services->get('Omeka\AuthenticationService')->getStorage();
        $identity = $storage->read();
        foreach ($jobIds as $jobId) {
            $job = $this->connection->fetchAssociative('SELECT class, args, owner_id FROM job WHERE id = ?', [$jobId]);
            if (!$job) {
                continue;
            }
            $args = json_decode((string) $job['args'], true) ?: [];
            $args['jobqueue_resume_attempt'] = (int) ($args['jobqueue_resume_attempt'] ?? 0) + 1;
            $args['jobqueue_resume_start'] = $args['jobqueue_resume'];
            // The job runs with the rights of its owner, set at creation.
            $owner = $job['owner_id'] ? $entityManager->find(\Omeka\Entity\User::class, (int) $job['owner_id']) : null;
            $storage->write($owner);
            try {
                $newJob = $dispatcher->dispatch($job['class'], $args);
            } catch (\Throwable $e) {
                $this->logger->err(
                    'The job #{job_id} cannot be resumed: {message}', // @translate
                    ['job_id' => $jobId, 'message' => $e->getMessage()]
                );
                continue;
            } finally {
                $storage->write($identity);
            }
            $this->logger->notice(
                'The job #{job_id} is resumed from its last state as job #{job_id_new} (attempt {attempt}).', // @translate
                ['job_id' => $jobId, 'job_id_new' => $newJob->getId(), 'attempt' => $args['jobqueue_resume_attempt']]
            );
        }
    }

    /**
     * Get the jobs killed recently, most recent first.
     */
    public function getKilledJobs(): array
    {
        return $this->services->get('Omeka\Settings')->get('jobqueue_killed_jobs') ?: [];
    }

    /**
     * Check if a process runs on this server. When it cannot be checked, the
     * process is considered as alive.
     */
    protected function canCheckProcesses(): bool
    {
        return function_exists('posix_kill') || @is_dir('/proc/1');
    }

    protected function isProcessAlive(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }
        if (@is_dir('/proc/1')) {
            return file_exists('/proc/' . $pid);
        }
        return true;
    }

    protected function hasRows(): bool
    {
        return (bool) $this->connection->fetchOne('SELECT id FROM job_queue LIMIT 1');
    }

    protected function lock(): void
    {
        if ($this->lockLevel++) {
            return;
        }
        if (!$this->connection->fetchOne('SELECT GET_LOCK(?, 30)', [self::LOCK])) {
            $this->lockLevel = 0;
            throw new \RuntimeException('The queue of jobs is locked by another process.');
        }
    }

    protected function unlock(bool $all = false): void
    {
        if (!$this->lockLevel) {
            return;
        }
        $this->lockLevel = $all ? 0 : $this->lockLevel - 1;
        if (!$this->lockLevel) {
            $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }
}
