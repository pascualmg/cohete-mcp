<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/** In-memory and asynchronous (a short timer stands in for the database), seeded with the bar `demo`. */
final class BarRepository
{
    /** @var array<string, array{slug: string, name: string, plan: string, published?: bool}> */
    private array $bars = ['demo' => ['slug' => 'demo', 'name' => 'Demo Bar', 'plan' => 'free']];

    /** @return PromiseInterface<array{slug: string, name: string, plan: string}|null> */
    public function find(string $slug): PromiseInterface
    {
        return $this->later(fn () => $this->bars[$slug] ?? null);
    }

    /** @return PromiseInterface<bool> whether it was published (false: unknown bar) */
    public function unpublish(string $slug): PromiseInterface
    {
        return $this->later(function () use ($slug): bool {
            if (!isset($this->bars[$slug])) {
                return false;
            }
            $this->bars[$slug]['published'] = false;

            return true;
        });
    }

    /** @return PromiseInterface<null> */
    public function save(string $slug, string $name, Plan $plan): PromiseInterface
    {
        return $this->later(function () use ($slug, $name, $plan) {
            if (isset($this->bars[$slug])) {
                throw new BarAlreadyExists($slug);
            }
            $this->bars[$slug] = ['slug' => $slug, 'name' => $name, 'plan' => $plan->value];

            return null;
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return PromiseInterface<T>
     */
    private function later(callable $work): PromiseInterface
    {
        $deferred = new Deferred();
        Loop::addTimer(0.01, static function () use ($deferred, $work): void {
            try {
                $deferred->resolve($work());
            } catch (\Throwable $e) {
                $deferred->reject($e);
            }
        });

        return $deferred->promise();
    }
}
