<?php

namespace App\Services\IsoCatalog;

use App\Exceptions\CircularDependencyException;

/** Directed acyclic graph for field dependencies. */
class DependencyGraph
{
    /** @var array<string,array<string,bool>> */
    private array $edges = [];
    /** @var array<string,bool> */
    private array $nodes = [];

    public function addNode(string $field): void { $this->nodes[$field] = true; $this->edges[$field] ??= []; }

    public function addEdge(string $from, string $to): void
    {
        $this->addNode($from); $this->addNode($to);
        $this->edges[$from][$to] = true;
    }

    public function hasNode(string $field): bool { return isset($this->nodes[$field]); }

    /** @return array<string> */
    public function nodes(): array { return array_keys($this->nodes); }

    /** @return array<string,array<string>> */
    public function edges(): array
    {
        $out = [];
        foreach ($this->edges as $from => $targets) $out[$from] = array_keys($targets);
        return $out;
    }

    /** @return array<string> topological order; dependencies first */
    public function topologicalSort(): array
    {
        $visited = []; $order = [];
        foreach ($this->nodes() as $node) $this->visit($node, [], $visited, $order);
        return $order;
    }

    /** @param array<string,bool> $visited */
    private function visit(string $node, array $stack, array &$visited, array &$order): void
    {
        if (($visited[$node] ?? null) === 'done') return;
        if (($visited[$node] ?? null) === 'visiting' || in_array($node, $stack, true)) {
            $cycle = array_merge(array_values($stack), [$node]);
            throw CircularDependencyException::forCycle($cycle);
        }
        $visited[$node] = 'visiting';
        $stack[] = $node;
        foreach (array_keys($this->edges[$node] ?? []) as $next) {
            // edge dependency -> dependent; visit dependency first
            $this->visit($next, $stack, $visited, $order);
        }
        $visited[$node] = 'done';
        if (!in_array($node, $order, true)) $order[] = $node;
    }

    public function assertAcyclic(): void { $this->topologicalSort(); }
}
