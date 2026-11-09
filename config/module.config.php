<?php declare(strict_types=1);

namespace JobQueue;

return [
    'service_manager' => [
        'factories' => [
            'JobQueue\JobQueue' => Service\Stdlib\JobQueueFactory::class,
        ],
    ],
    'form_elements' => [
        'invokables' => [
            Form\ConfigForm::class => Form\ConfigForm::class,
        ],
    ],
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    // Task registered with the module Cron or EasyAdmin, as a safety net when a
    // job ended without processing the queue.
    'cron_tasks' => [
        'jobqueue_process' => [
            'label' => 'Process the queue of jobs', // @translate
            'module' => 'JobQueue',
            'task_type' => 'job',
            'frequencies' => ['hourly', 'daily'],
            'default_frequency' => 'hourly',
        ],
    ],
    'jobqueue' => [
        'config' => [
            // Maximum number of running jobs by group, 0 for unlimited.
            'jobqueue_limit_default' => 0,
            'jobqueue_limit_heavy' => 1,
            'jobqueue_limit_index' => 1,
        ],
        // Limits of the other groups declared by modules.
        'groups' => [
            'backup' => 1,
        ],
        // Rules of the queue by job class (see \JobQueue\Stdlib\Policy). The
        // modules declare the rules of their jobs in their own config, under the
        // same key: these ones are used for the older versions of the modules.
        'jobs' => [
            'AdvancedSearch\Job\IndexSearch' => [
                'group' => 'index',
                'group_all' => 'default',
                'merge' => ['resource_ids'],
            ],
            'BulkImport\Job\ExtractMediaMetadata' => [
            ],
            'CacheNavigation\Job\CacheNavigation' => [
            ],
            'Cron\Job\CronTasks' => [
            ],
            'DerivativeMedia\Job\CreateDerivatives' => [
                'group' => 'heavy',
                'merge' => ['query.id'],
            ],
            'DerivativeMedia\Job\DerivativeItem' => [
                'group' => 'heavy',
                'merge' => ['item_ids'],
            ],
            'DerivativeMedia\Job\DerivativeMedia' => [
                'group' => 'heavy',
                'merge' => ['media_ids'],
            ],
            'DynamicItemSets\Job\AttachItemsToItemSets' => [
                'merge' => ['item_set_ids'],
            ],
            'EasyAdmin\Job\Backup' => [
                'group' => 'backup',
            ],
            'EasyAdmin\Job\CronTasks' => [
            ],
            'EasyAdmin\Job\DatabaseBackup' => [
                'group' => 'backup',
            ],
            'EasyAdmin\Job\FileDerivativeBulkUpload' => [
                'group' => 'heavy',
            ],
            'ExtractText\Job\RefreshItemText' => [
                'group' => 'heavy',
            ],
            'ExtractText\Job\RefreshMediaText' => [
                'group' => 'heavy',
            ],
            'IiifSearch\Job\ExtractOcr' => [
                'group' => 'heavy',
                'merge' => ['item_ids'],
            ],
            'IiifServer\Job\CacheManifests' => [
                'merge' => ['query.id'],
            ],
            'ImageServer\Job\BulkSizer' => [
                'group' => 'heavy',
                'merge' => ['query.id'],
            ],
            'ImageServer\Job\BulkSizerAndTiler' => [
                'group' => 'heavy',
                'merge' => ['query.id'],
            ],
            'ImageServer\Job\BulkTiler' => [
                'group' => 'heavy',
                'merge' => ['query.id'],
            ],
            'MediaQuality\Job\Processor' => [
                'group' => 'heavy',
                'merge' => ['medias'],
            ],
            'SearchSolr\Job\CreateSolrSuggesters' => [
            ],
            'Translator\Job\TranslatePages' => [
                'merge' => ['page_ids'],
            ],
            'Translator\Job\TranslateResources' => [
                'merge' => ['refs'],
            ],
            'Vikus\Job\GenerateData' => [
            ],
        ],
    ],
];
