<?php declare(strict_types=1);

namespace JobQueue\Stdlib;

/**
 * Rules of the queue for each job class.
 *
 * A rule is an array with the optional keys:
 * - "group" (string): the group that limits the number of running jobs;
 * - "group_all" (string): the group of the job when all its lists of ids are
 *   empty, so it processes all resources, for example a full reindexation that
 *   should not delay the reindexation of the updated resources;
 * - "merge" (string[]): the paths of the args that are lists of ids, like
 *   "resource_ids" or "query.id", merged when the same job is dispatched again
 *   before it starts;
 * - "owner" (bool, default true): separate the jobs by owner, since a job runs
 *   with the rights of its owner;
 * - "overlap" (bool, default false): allow to run a job while another one with
 *   the same args is running.
 *
 * A job with a rule is never queued twice with the same args: the second
 * dispatch returns the queued job, with the merged ids.
 */
class Policy
{
    /**
     * @var array
     */
    protected $rules;

    /**
     * @var array Old groups mapped to the current ones.
     */
    protected $aliases;

    public function __construct(array $rules, array $aliases = [])
    {
        $this->rules = $rules;
        $this->aliases = $aliases;
    }

    public function rule(string $class): ?array
    {
        $rule = $this->rules[$class] ?? null;
        if (!is_array($rule)) {
            return null;
        }
        // The rules of a module and the default ones are merged in the config,
        // so the lists may be repeated.
        if (!empty($rule['merge'])) {
            $rule['merge'] = array_values(array_unique($rule['merge']));
        }
        return $rule;
    }

    public function group(string $class, ?array $args = null): string
    {
        $rule = $this->rule($class) ?? [];
        if (!empty($rule['group_all']) && !empty($rule['merge'])) {
            $hasIds = false;
            foreach ($rule['merge'] as $path) {
                if ($this->values($this->getPath($args ?: [], $path)) !== []) {
                    $hasIds = true;
                    break;
                }
            }
            if (!$hasIds) {
                return $this->alias((string) $rule['group_all']);
            }
        }
        return $this->alias((string) ($rule['group'] ?? '') ?: 'default');
    }

    /**
     * Current group of an old group, still declared by an older module.
     */
    protected function alias(string $group): string
    {
        return $this->aliases[$group] ?? $group;
    }

    /**
     * Key of the job: the class, the owner and the args, except the merged
     * lists, of which only the presence is kept.
     */
    public function key(string $class, ?array $args, ?int $ownerId): ?string
    {
        $rule = $this->rule($class);
        if ($rule === null) {
            return null;
        }
        $args = $args ?: [];
        $merged = [];
        foreach ($rule['merge'] ?? [] as $path) {
            $merged[$path] = $this->values($this->getPath($args, $path)) !== [];
            $args = $this->unsetPath($args, $path);
        }
        $data = [
            'class' => $class,
            'owner' => ($rule['owner'] ?? true) ? $ownerId : null,
            'args' => $this->sortRecursive($args),
            'merged' => $merged,
        ];
        return sha1(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Merge the lists of ids of the new args into the queued args.
     */
    public function merge(string $class, ?array $queuedArgs, ?array $newArgs): ?array
    {
        $rule = $this->rule($class);
        if ($rule === null || empty($rule['merge'])) {
            return $queuedArgs;
        }
        $result = $queuedArgs ?: [];
        foreach ($rule['merge'] as $path) {
            $queued = $this->getPath($result, $path);
            $values = array_values(array_unique(array_merge(
                $this->values($queued),
                $this->values($this->getPath($newArgs ?: [], $path))
            )));
            if (!$values) {
                continue;
            }
            if (is_string($queued)) {
                $value = implode(' ', $values);
            } elseif (is_array($queued)) {
                $value = array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $values);
            } else {
                $value = $values;
            }
            $result = $this->setPath($result, $path, $value);
        }
        return $result;
    }

    /**
     * Get the ids of a list set as array, string or scalar.
     *
     * @return string[]
     */
    protected function values($value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_string($value)) {
            $value = preg_split('~[\s,;]+~', $value, -1, PREG_SPLIT_NO_EMPTY);
        } elseif (!is_array($value)) {
            $value = [$value];
        }
        return array_values(array_unique(array_map('strval', array_filter($value, 'is_scalar'))));
    }

    protected function getPath(array $data, string $path)
    {
        foreach (explode('.', $path) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return null;
            }
            $data = $data[$part];
        }
        return $data;
    }

    protected function setPath(array $data, string $path, $value): array
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$data;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
        $node[$last] = $value;
        return $data;
    }

    protected function unsetPath(array $data, string $path): array
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$data;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                return $data;
            }
            $node = &$node[$part];
        }
        unset($node[$last]);
        return $data;
    }

    protected function sortRecursive(array $data): array
    {
        if (array_keys($data) !== range(0, count($data) - 1)) {
            ksort($data);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->sortRecursive($value);
            }
        }
        return $data;
    }
}
