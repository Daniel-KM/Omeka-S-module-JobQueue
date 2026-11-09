<?php declare(strict_types=1);

namespace JobQueue\Job\DispatchStrategy;

use JobQueue\Stdlib\JobQueue;
use Omeka\Entity\Job;
use Omeka\Job\DispatchStrategy\StrategyInterface;

/**
 * Start the job or keep it in the queue.
 */
class Queue implements StrategyInterface
{
    /**
     * @var \JobQueue\Stdlib\JobQueue
     */
    protected $jobQueue;

    public function __construct(JobQueue $jobQueue)
    {
        $this->jobQueue = $jobQueue;
    }

    public function send(Job $job): void
    {
        $this->jobQueue->send($job);
    }
}
