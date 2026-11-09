<?php declare(strict_types=1);

/**
 * Process the queue of jobs, for example from the server cron, as a safety net
 * when a job ended without processing the queue:
 *
 * ```sh
 * php modules/JobQueue/data/scripts/process.php --server-url https://example.org --base-path /
 * ```
 *
 * It should be run with the user of the web server. The server url and the base
 * path are passed to the jobs to build the urls.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';

$application = \Omeka\Mvc\Application::init(require OMEKA_PATH . '/application/config/application.config.php');
$services = $application->getServiceManager();

if (!$services->has('JobQueue\JobQueue')) {
    fwrite(STDERR, "The module Job Queue is not active.\n");
    exit(1);
}

$options = getopt('', ['server-url:', 'base-path:']);
$serverUrl = parse_url($options['server-url'] ?? 'http://localhost');
if (empty($serverUrl['scheme']) || empty($serverUrl['host'])) {
    fwrite(STDERR, "Invalid server url: use --server-url <scheme://host>.\n");
    exit(1);
}
$viewHelpers = $services->get('ViewHelperManager');
$viewHelpers->get('ServerUrl')
    ->setScheme($serverUrl['scheme'])
    ->setHost($serverUrl['host'])
    ->setPort($serverUrl['port'] ?? ($serverUrl['scheme'] === 'https' ? 443 : 80));
$basePath = rtrim((string) ($options['base-path'] ?? ''), '/');
$viewHelpers->get('BasePath')->setBasePath($basePath);
$services->get('Router')->setBaseUrl($basePath);

$started = $services->get('JobQueue\JobQueue')->process();
echo sprintf("%d job(s) started.\n", $started);
