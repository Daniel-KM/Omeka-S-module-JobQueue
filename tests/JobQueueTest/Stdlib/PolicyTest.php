<?php declare(strict_types=1);

namespace JobQueueTest\Stdlib;

use JobQueue\Stdlib\Policy;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    /**
     * @var \JobQueue\Stdlib\Policy
     */
    protected $policy;

    public function setUp(): void
    {
        $this->policy = new Policy([
            'Index' => ['group' => 'index', 'group_all' => 'default', 'merge' => ['resource_ids']],
            'Manifest' => ['merge' => ['query.id']],
            'Ocr' => ['merge' => ['item_ids']],
            'Shared' => ['owner' => false],
            'Plain' => [],
        ]);
    }

    public function testJobWithoutRuleHasNoKey(): void
    {
        $this->assertNull($this->policy->key('Other', ['a' => 1], 1));
        $this->assertNull($this->policy->rule('Other'));
        $this->assertSame('default', $this->policy->group('Other'));
        $this->assertSame('index', $this->policy->group('Index', ['resource_ids' => [1]]));
    }

    public function testJobWithoutIdsUsesTheGroupForAll(): void
    {
        $this->assertSame('default', $this->policy->group('Index', ['resource_types' => ['items']]));
        $this->assertSame('default', $this->policy->group('Index', ['resource_ids' => []]));
        $this->assertSame('default', $this->policy->group('Manifest', []));
    }

    public function testKeyIgnoresTheMergedIdsAndTheOrderOfArgs(): void
    {
        $this->assertSame(
            $this->policy->key('Index', ['resource_ids' => [1], 'force' => true, 'resource_types' => ['items']], 1),
            $this->policy->key('Index', ['resource_types' => ['items'], 'force' => true, 'resource_ids' => [2, 3]], 1)
        );
    }

    public function testKeySeparatesTheOtherArgsTheOwnersAndTheFullProcess(): void
    {
        $key = $this->policy->key('Index', ['resource_ids' => [1], 'resource_types' => ['items']], 1);
        $this->assertNotSame($key, $this->policy->key('Index', ['resource_ids' => [1], 'resource_types' => ['media']], 1));
        $this->assertNotSame($key, $this->policy->key('Index', ['resource_ids' => [1], 'resource_types' => ['items']], 2));
        // Without ids, the job processes all resources: it is another job.
        $this->assertNotSame($key, $this->policy->key('Index', ['resource_types' => ['items']], 1));
        // The owner may be shared.
        $this->assertSame($this->policy->key('Shared', ['a' => 1], 1), $this->policy->key('Shared', ['a' => 1], 2));
    }

    public function testJobWithoutMergeIsUniqueByArgs(): void
    {
        $this->assertSame($this->policy->key('Plain', ['item_id' => 1], 1), $this->policy->key('Plain', ['item_id' => 1], 1));
        $this->assertNotSame($this->policy->key('Plain', ['item_id' => 1], 1), $this->policy->key('Plain', ['item_id' => 2], 1));
        $this->assertSame(['item_id' => 1], $this->policy->merge('Plain', ['item_id' => 1], ['item_id' => 1]));
    }

    /**
     * @dataProvider mergeProvider
     */
    public function testMerge(string $class, ?array $queued, ?array $new, ?array $expected): void
    {
        $this->assertSame($expected, $this->policy->merge($class, $queued, $new));
    }

    public function mergeProvider(): array
    {
        return [
            'array of ids' => [
                'Index',
                ['resource_ids' => [1, 2], 'force' => true],
                ['resource_ids' => [2, 3], 'force' => true],
                ['resource_ids' => [1, 2, 3], 'force' => true],
            ],
            'nested path' => [
                'Manifest',
                ['query' => ['id' => [5]]],
                ['query' => ['id' => [6]]],
                ['query' => ['id' => [5, 6]]],
            ],
            'string of ids' => [
                'Ocr',
                ['mode' => 'all', 'item_ids' => '1 2'],
                ['mode' => 'all', 'item_ids' => '2 3'],
                ['mode' => 'all', 'item_ids' => '1 2 3'],
            ],
            'scalar id' => [
                'Index',
                ['resource_ids' => [1]],
                ['resource_ids' => 4],
                ['resource_ids' => [1, 4]],
            ],
        ];
    }

    /**
     * The imports are heavy jobs, that run one at a time, even with distinct
     * files.
     */
    public function testImportsAreHeavyJobs(): void
    {
        $config = (require dirname(__DIR__, 3) . '/config/module.config.php')['jobqueue'];
        $policy = new Policy($config['jobs'], $config['aliases']);
        $this->assertSame(1, $config['config']['jobqueue_limit_heavy']);
        foreach (['CSVImport\Job\Import', 'CSVImport\Job\Undo', 'BulkImport\Job\Import', 'BulkImport\Job\Undo'] as $class) {
            $this->assertSame('heavy', $policy->group($class, ['filepath' => '/tmp/a']), $class);
        }
        $this->assertNotSame(
            $policy->key('CSVImport\Job\Import', ['filepath' => '/tmp/a'], 1),
            $policy->key('CSVImport\Job\Import', ['filepath' => '/tmp/b'], 1)
        );
    }

    /**
     * The old groups still declared by the older versions of the modules are
     * processed as the current ones.
     */
    public function testOldGroupsAreProcessedAsTheCurrentOnes(): void
    {
        $config = (require dirname(__DIR__, 3) . '/config/module.config.php')['jobqueue'];
        $policy = new Policy([
            'Backup' => ['group' => 'backup'],
            'Import' => ['group' => 'import'],
            'Cache' => ['group' => 'reference', 'group_all' => 'third_party', 'merge' => ['keys']],
            'Thumbnail' => ['group' => 'thumbnail'],
        ], $config['aliases']);
        $this->assertSame('heavy', $policy->group('Backup'));
        $this->assertSame('heavy', $policy->group('Import'));
        $this->assertSame('heavy', $policy->group('Cache', ['keys' => ['a']]));
        $this->assertSame('remote', $policy->group('Cache', ['keys' => []]));
        $this->assertSame('remote', $policy->group('Thumbnail'));
        $this->assertSame('default', $policy->group('Other'));
    }
}
