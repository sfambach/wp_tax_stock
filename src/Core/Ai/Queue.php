<?php declare(strict_types=1);

namespace TaxmodStock\Core\Ai;

/**
 * Plan 2.0 item 72/B4 «Warteschlange mit Dienst auf Earth» (provisional; KI-Konzept: Strato cannot reach Earth, so Earth asks):
 * the AI questions waiting for the Earth service — pure, the list as it is stored. One question once (by its cache key); a
 * claimed question that got no answer in {@see self::CLAIM_SECONDS} is open again; after {@see self::KEEP_SECONDS} a question
 * leaves the list; never more than {@see self::MAX} wait.
 *
 * ```mermaid
 * flowchart LR
 *   A["ask()"] -->|queue| O["open"] -->|claim| C["claimed"] -->|answer| D["answer in the cache, job gone"]
 *   C -->|"10 min no answer"| O
 *   C -->|fail| O
 * ```
 */
final class Queue
{
    public const MAX = 50;
    public const CLAIM_SECONDS = 600;
    public const KEEP_SECONDS = 7 * 86400;

    /** @var array<string, array{id: string, task: string, model: string, system: string, data: string, schema: array<string, mixed>, created: int, claimed: int, tries: int, error: string}> */
    private array $jobs;

    /** @param array<mixed> $stored */
    public function __construct(array $stored)
    {
        $this->jobs = [];

        foreach ($stored as $job) {
            if (is_array($job) && is_string($job['id'] ?? null) && $job['id'] !== '') {
                $this->jobs[$job['id']] = [
                    'id' => $job['id'], 'task' => (string) ($job['task'] ?? ''), 'model' => (string) ($job['model'] ?? ''), 'system' => (string) ($job['system'] ?? ''),
                    'data' => (string) ($job['data'] ?? ''), 'schema' => is_array($job['schema'] ?? null) ? $job['schema'] : [], 'created' => (int) ($job['created'] ?? 0),
                    'claimed' => (int) ($job['claimed'] ?? 0), 'tries' => (int) ($job['tries'] ?? 0), 'error' => (string) ($job['error'] ?? ''),
                ];
            }
        }
    }

    /**
     * The question waits — once: asked again while it waits, nothing changes. False when the list is full.
     *
     * @param array<string, mixed> $schema
     */
    public function add(string $id, string $task, string $model, string $system, string $data, array $schema, int $now): bool
    {
        $this->prune($now);

        if (isset($this->jobs[$id])) {
            return true;
        }

        if (count($this->jobs) >= self::MAX) {
            return false;
        }

        $this->jobs[$id] = ['id' => $id, 'task' => $task, 'model' => $model, 'system' => $system, 'data' => $data, 'schema' => $schema, 'created' => $now, 'claimed' => 0, 'tries' => 0, 'error' => ''];

        return true;
    }

    public function has(string $id): bool
    {
        return isset($this->jobs[$id]);
    }

    /**
     * Up to `$max` open questions, oldest first, now claimed by the service.
     *
     * @return list<array{id: string, task: string, model: string, system: string, data: string, schema: array<string, mixed>}>
     */
    public function claim(int $max, int $now): array
    {
        $this->prune($now);
        $out = [];

        foreach ($this->jobs as $id => $job) {
            if (count($out) >= max(1, $max)) {
                break;
            }

            if ($job['claimed'] === 0 || $now - $job['claimed'] >= self::CLAIM_SECONDS) {
                $this->jobs[$id]['claimed'] = $now;
                $this->jobs[$id]['tries']++;
                $out[] = ['id' => $id, 'task' => $job['task'], 'model' => $job['model'], 'system' => $job['system'], 'data' => $job['data'], 'schema' => $job['schema']];
            }
        }

        return $out;
    }

    /** Answered: the question leaves the list. False when it was not waiting (answered already, or gone). */
    public function done(string $id): bool
    {
        if (! isset($this->jobs[$id])) {
            return false;
        }

        unset($this->jobs[$id]);

        return true;
    }

    /** The service could not answer: open again, with why. */
    public function fail(string $id, string $error): bool
    {
        if (! isset($this->jobs[$id])) {
            return false;
        }

        $this->jobs[$id]['claimed'] = 0;
        $this->jobs[$id]['error']   = mb_substr($error, 0, 300);

        return true;
    }

    /** @return array{open: int, claimed: int, oldest: int} */
    public function counts(int $now): array
    {
        $claimed = count(array_filter($this->jobs, static fn (array $job): bool => $job['claimed'] > 0 && $now - $job['claimed'] < self::CLAIM_SECONDS));

        return ['open' => count($this->jobs) - $claimed, 'claimed' => $claimed, 'oldest' => $this->jobs === [] ? 0 : min(array_column($this->jobs, 'created'))];
    }

    /** @return list<array<string, mixed>> the list to store */
    public function stored(): array
    {
        return array_values($this->jobs);
    }

    private function prune(int $now): void
    {
        $this->jobs = array_filter($this->jobs, static fn (array $job): bool => $now - $job['created'] < self::KEEP_SECONDS);
    }
}
