<?php declare(strict_types=1);

namespace JobQueue\Service\Stdlib;

use JobQueue\Stdlib\JobQueue;
use JobQueue\Stdlib\Policy;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class JobQueueFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config')['jobqueue'] ?? [];
        $settings = $services->get('Omeka\Settings');

        // The limits of the main groups are set in the config form.
        $limits = $config['groups'] ?? [];
        foreach (array_keys($config['config'] ?? []) as $name) {
            $value = $settings->get($name);
            if ($value !== null && strpos($name, 'jobqueue_limit_') === 0) {
                $limits[substr($name, 15)] = (int) $value;
            }
        }

        return new JobQueue(
            $services,
            $services->get('Omeka\Connection'),
            new Policy($config['jobs'] ?? [], $config['aliases'] ?? []),
            $services->get('Omeka\Logger'),
            $limits
        );
    }
}
