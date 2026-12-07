Job Queue (module for Omeka S)
==============================

> __New versions of this module and support for Omeka S version 3.0 and above
> are available on [GitLab], which seems to respect users and privacy better
> than the previous repository.__


[Job Queue] is a module for [Omeka S] that queues the background jobs to avoid
server overload, without the need of any daemon nor external service.

For example, when a client saves 1500 media one by one for an item via the api,
the search index of the item is updated a few times, not 1500 times in parallel.
The number of jobs running at the same time is limited by group, for example one
job at a time for the tiles, the derivatives and the ocr, that may hang a shared
server.

The jobs without rule are not queued and start immediately, like in Omeka and
the quick jobs are not delayed. It resolves the [issue #1669] of Omeka S.


Installation
------------

This module requires the module [Common], that should be installed first.

See general end user documentation for [installing a module].

* From the zip

Download the last release [JobQueue.zip] from the list of releases, and
uncompress it in the `modules` directory.

* From the source

If the module was installed from the source, rename the name of the folder of
the module to `JobQueue`.

* For test

The module includes a test suite. Run it from the root of Omeka:

```sh
vendor/bin/phpunit -c modules/JobQueue/phpunit.xml --testdox
```


Usage
-----

### Groups and limits

The maximum number of running jobs is set by group in the config form of the
module, 0 for unlimited:

| Group     | Default | Jobs                                                                 |
|-----------|---------|----------------------------------------------------------------------|
| `default` | 0       | jobs without group                                                   |
| `heavy`   | 1       | tiles, derivatives, ocr, text extraction, imports and undo, backups  |
| `index`   | 1       | indexation of the updated resources                                  |
| `remote`  | 2       | calls to a remote service, like an ai, and external thumbnails       |

The groups follow the resource used by the jobs: the disks and the processors
for `heavy`, the database and the search engine for `index`, the network for
`remote`. The older groups `backup`, `import` and `reference` are processed as
`heavy`, and `third_party` and `thumbnail` as `remote`.

A limit on the group `default` applies to all the jobs of all modules, including
the long imports, so a quick job may wait a long time. It is not recommended.

### Rules of the jobs

The rules are declared by job class in the config of the module that owns the
job, under the key `jobqueue`, so they are used only when this module is
installed, without dependency:

```php
'jobqueue' => [
    'jobs' => [
        \AdvancedSearch\Job\IndexSearch::class => [
            'group' => 'index',
            'group_all' => 'default',
            'merge' => ['resource_ids'],
        ],
    ],
    // Optional limits of new groups.
    'groups' => [
        'my_group' => 2,
    ],
],
```

- `group`: the group of the job.
- `group_all`: the group of the job when all its lists of ids are empty, so it
  processes all resources, for example a full reindexation, that should not
  delay the reindexation of the updated resources.
- `merge`: the paths of the args that are lists of ids, like `resource_ids` or
  `query.id`, as array or as string separated by spaces.
- `owner` (default `true`): separate the jobs by owner, since a job runs with
  the rights of its owner.
- `overlap` (default `false`): allow to run a job while the same job is running.
- `resume` (default `0`): maximum number of times a job killed by the server is
  dispatched again from its last state (see below).

A job with a rule is never queued twice with the same args and never runs twice
at the same time. When the same job is dispatched again while it is waiting, the
user is warned that it is not added twice, except when its ids are merged.

This module includes default rules for the jobs of the modules [Access],
[Advanced Search], [Ai Generator], [Bulk Import], [Cache Navigation], [Chaoticum
Seminario], [Cmap Import], [Cron], [CSV Import], [Derivative Media], [DSpace
Connector], [Dynamic Item Sets], [EAD], [EAD Import], [Easy Admin], [External],
[Extract Text], [Fedora Connector], [IIIF Search], [IIIF Server], [Image
Server], [Log], [Media Quality], [OAI-PMH Harvester], [Omeka Classic Importer],
[Omeka S Item Importer], [Reference], [Scripto], [Search Solr], [Sparql],
[Translator], [Vikus], [Zip], [Zotero Import] and [Zotero Import Plus], used
with the versions of the modules that do not declare them. The imports and their
undo are in the group `heavy`.

A job dispatched with an explicit strategy, for example the synchronous one,
bypasses the queue. When the default strategy of Omeka is the synchronous one,
the queue is disabled.

### Process of the queue

A queued job keeps the status "starting" in the list of jobs, with a message in
its log. The queue is processed without daemon:

- at the end of each job, by its own process;
- when a job is dispatched;
- when the list of jobs is displayed;
- by the task "Process the queue of jobs" of the modules [Cron] or [Easy Admin];
- by the script for the server cron, run with the user of the web server:

```sh
php modules/JobQueue/data/scripts/process.php --server-url https://example.org --base-path /
```

The place of a job that ended without closing, for example after a crash, is
released and the job is set as error, with its duration in its log, and the
place of a job that did not start after 15 minutes is released too, with a
warning in the logs. A queued job stopped by the user never starts. On
uninstall, the queued jobs are started.

### Shared hosts with a limit of duration

Some shared hosts kill the long processes without warning, so the job remains
"in progress" without process and its work is partially done. For example, the
shared hosts of OVH kill the php processes after about three minutes, even when
they wait, so the jobs started from the admin interface are killed too.

The durations of the last jobs killed this way are displayed in the config form
of the module: if they are similar, it is the limit of the server, so the long
tasks should be split into small batches.

A job with the rule `resume` is dispatched again automatically from its last
state, with the same owner, as long as it progresses. To be resumable, the job
saves its state after each committed step and reads it when it starts:

```php
// After each batch.
$jobQueue->checkpoint($this->job->getId(), ['last_id' => $lastId]);
// At start.
$lastId = (int) ($this->getArg('jobqueue_resume')['last_id'] ?? 0);
```

The recreation of the thumbnails of the module [Easy Admin] is resumable.

### Jobs outside the queue

A job may be dispatched without the queue, by the script "task.php" of the
module [Easy Admin], by the script "perform-job.php" of the core or with an
explicit strategy. Such a job fills its group too, so the limits are kept.

Only the jobs with a living process are taken into account: an install may keep
hundreds of old jobs left "in progress" in the database after a crash, and they
never block the queue. When the processes cannot be checked on the server, no
job outside the queue is counted, for the same reason. The task "Check and stop
dead jobs" of the module [Easy Admin] cleans these old jobs.

### Notes

- The queue uses the named locks of MySQL/MariaDB, released by the database when
  a process dies.
- The check of the processes is done on the current server, so the queue cannot
  be shared by several servers running the jobs.


TODO
----

- [ ] Delay the start of a job to merge a burst of dispatches (debounce).
- [ ] Priorities.
- [ ] Display the queue in the list of jobs.
- [ ] Automatic adaptation of the config to the number of cpu.


Warning
-------

Use it at your own risk.

It's always recommended to backup your files and your databases and to check
your archives regularly so you can roll back if needed.


Troubleshooting
---------------

See online issues on the [module issues] page on GitLab.


License
-------

This module is published under the [CeCILL v2.1] license, compatible with
[GNU/GPL] and approved by [FSF] and [OSI].

This software is governed by the CeCILL license under French law and abiding by
the rules of distribution of free software. You can use, modify and/ or
redistribute the software under the terms of the CeCILL license as circulated by
CEA, CNRS and INRIA at the following URL "http://www.cecill.info".

As a counterpart to the access to the source code and rights to copy, modify and
redistribute granted by the license, users are provided only with a limited
warranty and the software's author, the holder of the economic rights, and the
successive licensors have only limited liability.

In this respect, the user's attention is drawn to the risks associated with
loading, using, modifying and/or developing or reproducing the software by the
user in light of its specific status of free software, that may mean that it is
complicated to manipulate, and that also therefore means that it is reserved for
developers and experienced professionals having in-depth computer knowledge.
Users are therefore encouraged to load and test the software's suitability as
regards their requirements in conditions enabling the security of their systems
and/or data to be ensured and, more generally, to use and operate it in the same
conditions as regards security.

The fact that you are presently reading this means that you have had knowledge
of the CeCILL license and that you accept its terms.


Copyright
---------

* Copyright Daniel Berthereau, 2026 (see [Daniel-KM] on GitLab)

This module was built for the maintenance of the digital library [Numistral].


[Job Queue]: https://gitlab.com/Daniel-KM/Omeka-S-module-JobQueue
[Omeka S]: https://omeka.org/s
[issue #1669]: https://github.com/omeka/omeka-s/issues/1669
[Common]: https://gitlab.com/Daniel-KM/Omeka-S-module-Common
[installing a module]: https://omeka.org/s/docs/user-manual/modules/#installing-modules
[JobQueue.zip]: https://gitlab.com/Daniel-KM/Omeka-S-module-JobQueue/-/releases
[Access]: https://gitlab.com/Daniel-KM/Omeka-S-module-Access
[Advanced Search]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedSearch
[Ai Generator]: https://gitlab.com/Daniel-KM/Omeka-S-module-AiGenerator
[Bulk Import]: https://gitlab.com/Daniel-KM/Omeka-S-module-BulkImport
[Cache Navigation]: https://gitlab.com/Daniel-KM/Omeka-S-module-CacheNavigation
[Chaoticum Seminario]: https://github.com/samszo/Omeka-S-module-ChaoticumSeminario
[Cron]: https://gitlab.com/Daniel-KM/Omeka-S-module-Cron
[Derivative Media]: https://gitlab.com/Daniel-KM/Omeka-S-module-DerivativeMedia
[Dynamic Item Sets]: https://gitlab.com/Daniel-KM/Omeka-S-module-DynamicItemSets
[Easy Admin]: https://gitlab.com/Daniel-KM/Omeka-S-module-EasyAdmin
[External]: https://gitlab.com/Daniel-KM/Omeka-S-module-External
[Extract Text]: https://github.com/omeka-s-modules/ExtractText
[IIIF Search]: https://gitlab.com/Daniel-KM/Omeka-S-module-IiifSearch
[IIIF Server]: https://gitlab.com/Daniel-KM/Omeka-S-module-IiifServer
[Image Server]: https://gitlab.com/Daniel-KM/Omeka-S-module-ImageServer
[Log]: https://gitlab.com/Daniel-KM/Omeka-S-module-Log
[Media Quality]: https://gitlab.com/Daniel-KM/Omeka-S-module-MediaQuality
[Search Solr]: https://gitlab.com/Daniel-KM/Omeka-S-module-SearchSolr
[Sparql]: https://gitlab.com/Daniel-KM/Omeka-S-module-Sparql
[Translator]: https://gitlab.com/Daniel-KM/Omeka-S-module-Translator
[Vikus]: https://gitlab.com/Daniel-KM/Omeka-S-module-Vikus
[Zip]: https://gitlab.com/Daniel-KM/Omeka-S-module-Zip
[Cmap Import]: https://github.com/samszo/Omeka-S-module-CmapImport
[CSV Import]: https://omeka.org/s/docs/user-manual/modules/csvimport
[DSpace Connector]: https://omeka.org/s/docs/user-manual/modules/dspaceconnector
[EAD]: https://gitlab.com/Daniel-KM/Omeka-S-module-Ead
[EAD Import]: https://github.com/biblibre/omeka-s-module-EADImport
[Fedora Connector]: https://omeka.org/s/docs/user-manual/modules/fedoraconnector
[OAI-PMH Harvester]: https://gitlab.com/Daniel-KM/Omeka-S-module-OaiPmhHarvester
[Omeka Classic Importer]: https://omeka.org/s/docs/user-manual/modules/omekaCimporter
[Omeka S Item Importer]: https://omeka.org/s/docs/user-manual/modules/ositemimporter
[Reference]: https://gitlab.com/Daniel-KM/Omeka-S-module-Reference
[Scripto]: https://omeka.org/s/docs/user-manual/modules/scripto
[Zotero Import]: https://omeka.org/s/docs/user-manual/modules/zoteroimport
[Zotero Import Plus]: https://github.com/samszo/ZoteroImportPlus
[module issues]: https://gitlab.com/Daniel-KM/Omeka-S-module-JobQueue/-/work_items
[CeCILL v2.1]: https://www.cecill.info/licences/Licence_CeCILL_V2.1-en.html
[GNU/GPL]: https://www.gnu.org/licenses/gpl-3.0.html
[FSF]: https://www.fsf.org
[OSI]: http://opensource.org
[GitLab]: https://gitlab.com/Daniel-KM
[Numistral]: https://omeka.numistral.fr
[Daniel-KM]: https://gitlab.com/Daniel-KM "Daniel Berthereau"
