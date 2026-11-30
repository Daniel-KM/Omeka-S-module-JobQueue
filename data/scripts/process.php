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

// Find the root of Omeka. The directory of the module may be a symbolic link,
// for example when modules are shared between instances, and php resolves it in
// __DIR__, so the path used to call the script is checked first, without
// resolving it. The module may be installed in "modules/" or in
// "composer-addons/modules/".
$scriptPath = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($scriptPath !== '' && $scriptPath[0] !== '/') {
    // The variable PWD of the shell keeps the symbolic links, unlike getcwd().
    $scriptPath = (getenv('PWD') ?: getcwd()) . '/' . $scriptPath;
}
$scriptPath = preg_replace('~/(?:\./)+~', '/', $scriptPath);
$omekaPath = null;
foreach ([
    $scriptPath ? dirname($scriptPath, 4) : null,
    $scriptPath ? dirname($scriptPath, 5) : null,
    dirname(__DIR__, 4),
    dirname(__DIR__, 5),
] as $path) {
    if ($path && is_file($path . '/bootstrap.php') && is_file($path . '/application/Module.php')) {
        $omekaPath = $path;
        break;
    }
}
if (!$omekaPath) {
    fwrite(STDERR, 'The root of Omeka cannot be found from the path of this script.' . PHP_EOL);
    exit(1);
}
unset($scriptPath, $path);
require $omekaPath . '/bootstrap.php';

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
