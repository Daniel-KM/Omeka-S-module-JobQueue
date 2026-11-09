<?php declare(strict_types=1);

namespace JobQueueTest\Job;

use Omeka\Job\AbstractJob;

class DummyJob extends AbstractJob
{
    public function perform(): void
    {
    }
}
