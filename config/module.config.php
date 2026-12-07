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
            'jobqueue_limit_remote' => 2,
        ],
        // Limits of the other groups declared by modules.
        'groups' => [
        ],
        // Old groups, still declared by the older versions of the modules.
        'aliases' => [
            'backup' => 'heavy',
            'import' => 'heavy',
            'reference' => 'heavy',
            'third_party' => 'remote',
            'thumbnail' => 'remote',
        ],
        // Rules of the queue by job class (see \JobQueue\Stdlib\Policy). The
        // modules declare the rules of their jobs in their own config, under the
        // same key: these ones are used for the older versions of the modules.
        'jobs' => [
            'Access\Job\AccessEmbargoUpdate' => [
            ],
            'Access\Job\AccessStatusAudit' => [
            ],
            'AdvancedSearch\Job\IndexSearch' => [
                'group' => 'index',
                'group_all' => 'default',
                'merge' => ['resource_ids'],
            ],
            'AiGenerator\Job\AiRecordsGenerate' => [
                'group' => 'remote',
                'merge' => ['query.id'],
            ],
            'BulkImport\Job\ExtractMediaMetadata' => [
            ],
            'BulkImport\Job\Import' => [
                'group' => 'heavy',
            ],
            'BulkImport\Job\Undo' => [
                'group' => 'heavy',
            ],
            'CacheNavigation\Job\CacheNavigation' => [
            ],
            'ChaoticumSeminario\Job\GoogleSpeechToText' => [
                'group' => 'remote',
                'merge' => ['ids'],
            ],
            'CmapImport\Job\Import' => [
                'group' => 'heavy',
            ],
            'CmapImport\Job\UndoImport' => [
                'group' => 'heavy',
            ],
            'Cron\Job\CronTasks' => [
            ],
            'CSVImport\Job\Import' => [
                'group' => 'heavy',
            ],
            'CSVImport\Job\Undo' => [
                'group' => 'heavy',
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
            'DerivativeMedia\Job\DerivativeMediaFile' => [
                'group' => 'heavy',
            ],
            'DspaceConnector\Job\Import' => [
                'group' => 'heavy',
            ],
            'DspaceConnector\Job\Undo' => [
                'group' => 'heavy',
            ],
            'DynamicItemSets\Job\AttachItemsToItemSets' => [
                'merge' => ['item_set_ids'],
            ],
            'Ead\Job\ImportEad' => [
                'group' => 'heavy',
            ],
            'EADImport\Job\ImportJob' => [
                'group' => 'heavy',
            ],
            'EasyAdmin\Job\Backup' => [
                'group' => 'heavy',
            ],
            'EasyAdmin\Job\CronTasks' => [
            ],
            'EasyAdmin\Job\DatabaseBackup' => [
                'group' => 'heavy',
            ],
            'EasyAdmin\Job\DbSession' => [
            ],
            'EasyAdmin\Job\FakeImages' => [
            ],
            'EasyAdmin\Job\FileDerivative' => [
                'group' => 'heavy',
                'resume' => 20,
            ],
            'EasyAdmin\Job\FileDerivativeBulkUpload' => [
                'group' => 'heavy',
            ],
            'External\Job\ImportThumbnail' => [
                'group' => 'remote',
            ],
            'External\Job\PrepareExternalMedia' => [
                'merge' => ['ids'],
            ],
            'ExtractText\Job\RefreshItemText' => [
                'group' => 'heavy',
            ],
            'ExtractText\Job\RefreshMediaText' => [
                'group' => 'heavy',
            ],
            'FedoraConnector\Job\Import' => [
                'group' => 'heavy',
            ],
            'FedoraConnector\Job\Undo' => [
                'group' => 'heavy',
            ],
            'IiifSearch\Job\ExtractOcr' => [
                'group' => 'heavy',
                'merge' => ['item_ids'],
            ],
            'IiifSearch\Job\ExtractSubtitles' => [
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
            'Log\Job\ArchiveLogsJob' => [
            ],
            'MediaQuality\Job\Processor' => [
                'group' => 'heavy',
                'merge' => ['medias'],
            ],
            'OaiPmhHarvester\Job\DeleteHarvestedEntities' => [
                'group' => 'heavy',
            ],
            'OaiPmhHarvester\Job\Harvest' => [
                'group' => 'heavy',
            ],
            'Omeka2Importer\Job\Import' => [
                'group' => 'heavy',
            ],
            'Omeka2Importer\Job\Undo' => [
                'group' => 'heavy',
            ],
            'Osii\Job\DoImport' => [
                'group' => 'heavy',
            ],
            'Scripto\Job\ImportProject' => [
                'group' => 'heavy',
            ],
            'Scripto\Job\UnimportProject' => [
                'group' => 'heavy',
            ],
            'Reference\Job\RebuildCache' => [
                'group' => 'heavy',
                'merge' => ['keys'],
            ],
            'Reference\Job\WarmCache' => [
                'group' => 'heavy',
                'merge' => ['page_ids'],
            ],
            'SearchSolr\Job\CreateSolrSuggesters' => [
            ],
            'Sparql\Job\IndexTriplestore' => [
                'group' => 'heavy',
            ],
            'Translator\Job\TranslatePages' => [
                'merge' => ['page_ids'],
            ],
            'Translator\Job\TranslateResources' => [
                'merge' => ['refs'],
            ],
            'Vikus\Job\GenerateData' => [
            ],
            'Zip\Job\ZipFiles' => [
                'group' => 'heavy',
            ],
            'ZoteroImport\Job\Import' => [
                'group' => 'heavy',
            ],
            'ZoteroImport\Job\UndoImport' => [
                'group' => 'heavy',
            ],
            'ZoteroImportplus\Job\Import' => [
                'group' => 'heavy',
            ],
            'ZoteroImportplus\Job\UndoImport' => [
                'group' => 'heavy',
            ],
        ],
    ],
];
