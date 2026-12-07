<?php declare(strict_types=1);

/*
 * Copyright 2026 Daniel Berthereau
 *
 * This software is governed by the CeCILL license under French law and abiding
 * by the rules of distribution of free software. You can use, modify and/or
 * redistribute the software under the terms of the CeCILL license as circulated
 * by CEA, CNRS and INRIA at the following URL "http://www.cecill.info".
 *
 * As a counterpart to the access to the source code and rights to copy, modify
 * and redistribute granted by the license, users are provided only with a
 * limited warranty and the software’s author, the holder of the economic
 * rights, and the successive licensors have only limited liability.
 *
 * In this respect, the user’s attention is drawn to the risks associated with
 * loading, using, modifying and/or developing or reproducing the software by
 * the user in light of its specific status of free software, that may mean that
 * it is complicated to manipulate, and that also therefore means that it is
 * reserved for developers and experienced professionals having in-depth
 * computer knowledge. Users are therefore encouraged to load and test the
 * software’s suitability as regards their requirements in conditions enabling
 * the security of their systems and/or data to be ensured and, more generally,
 * to use and operate it in the same conditions as regards security.
 *
 * The fact that you are presently reading this means that you have had
 * knowledge of the CeCILL license and that you accept its terms.
 */

namespace JobQueue;

// Common may be installed but not registered in autoloader, in particular
// during upgrade. So dynamically register all classes of the module.
if (!defined('COMMON_PSR4_FALLBACK')) {
    foreach ([
        OMEKA_PATH . '/modules/Common/src',
        OMEKA_PATH . '/composer-addons/modules/Common/src',
        dirname(__DIR__) . '/Common/src',
    ] as $commonSrc) {
        if (file_exists($commonSrc . '/TraitModule.php')) {
            define('COMMON_PSR4_FALLBACK', $commonSrc);
            spl_autoload_register(static function ($class): void {
                if (str_starts_with($class, 'Common\\')) {
                    $file = COMMON_PSR4_FALLBACK . '/' . strtr(substr($class, 7), '\\', '/') . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });
            break;
        }
    }
}

use Common\TraitModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\MvcEvent;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Module\AbstractModule;

/**
 * Job Queue.
 *
 * Queue the background jobs without daemon: merge the duplicate jobs dispatched
 * by successive requests and limit the number of jobs running at the same time
 * by group.
 *
 * @see https://github.com/omeka/omeka-s/issues/1669
 *
 * @copyright Daniel Berthereau, 2026
 * @license http://www.cecill.info/licences/Licence_CeCILL_V2.1-en.txt
 */
class Module extends AbstractModule
{
    use TraitModule {
        getConfigForm as protected getConfigFormTrait;
    }

    public const NAMESPACE = __NAMESPACE__;

    protected function preInstall(): void
    {
        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');

        if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Common', '3.4.98'
            );
            throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message);
        }
    }

    protected function preUninstall(): void
    {
        // The queued jobs are started, else they would never run.
        $this->getServiceLocator()->get('JobQueue\JobQueue')->flush();
    }

    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);

        // In the process of a job, release its place at the end and start the
        // next jobs.
        if (PHP_SAPI === 'cli'
            && basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'perform-job.php'
        ) {
            $jobId = (int) (getopt('', ['job-id:'])['job-id'] ?? 0);
            if ($jobId) {
                $jobQueue = $this->getServiceLocator()->get('JobQueue\JobQueue');
                register_shutdown_function([$jobQueue, 'onJobEnd'], $jobId);
            }
        }
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        $sharedEventManager->attach(
            \Omeka\Job\Dispatcher::class,
            'job.dispatch.pre',
            fn (Event $event) => $this->getServiceLocator()->get('JobQueue\JobQueue')->onDispatchPre($event)
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Job',
            'view.browse.before',
            [$this, 'processQueue']
        );
        $sharedEventManager->attach(
            'Cron\Job\CronTasks',
            'cron.execute',
            [$this, 'handleCronExecute']
        );
        $sharedEventManager->attach(
            'EasyAdmin\Job\CronTasks',
            'easyadmin.cron.execute',
            [$this, 'handleCronExecute']
        );
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $this->warnKilledJobs();
        return $this->getConfigFormTrait($renderer);
    }

    /**
     * Warn about the jobs killed recently, that may reveal a limit of duration.
     */
    protected function warnKilledJobs(): void
    {
        $services = $this->getServiceLocator();
        $killed = $services->get('JobQueue\JobQueue')->getKilledJobs();
        if (!$killed) {
            return;
        }
        $durations = array_column($killed, 'duration');
        $message = new \Common\Stdlib\PsrMessage(
            'Recently, {count} jobs ended without closing after {min} to {max} seconds (last: job #{job_id} on {date}). If the durations are similar, the server probably limits the duration of the processes: split the long tasks into small batches.', // @translate
            [
                'count' => count($killed),
                'min' => min($durations),
                'max' => max($durations),
                'job_id' => $killed[0]['job_id'],
                'date' => $killed[0]['date'],
            ]
        );
        $services->get('ControllerPluginManager')->get('messenger')->addWarning($message);
    }

    public function processQueue(): void
    {
        $this->getServiceLocator()->get('JobQueue\JobQueue')->process();
    }

    public function handleCronExecute(Event $event): void
    {
        if ($event->getParam('task_id') !== 'jobqueue_process') {
            return;
        }
        $this->processQueue();
        $event->setParam('handled', true);
    }
}
