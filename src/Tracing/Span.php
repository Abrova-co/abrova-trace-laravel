<?php

namespace AbrovaTrace\Laravel\Tracing;

/** One timed piece of work inside a transaction, with Sentry's field names. */
class Span
{
    public function __construct(
        public string $spanId,
        public ?string $parentSpanId,
        public string $op,
        public ?string $description,
        public float $startTimestamp,
        public ?float $timestamp = null,
        public string $status = 'ok',
        public array $data = [],
    ) {
    }

    public function finish(?float $at = null): void
    {
        $this->timestamp = $at ?? microtime(true);
    }

    public function toArray(): array
    {
        $out = [
            'span_id' => $this->spanId,
            'parent_span_id' => $this->parentSpanId,
            'op' => $this->op,
            'start_timestamp' => $this->startTimestamp,
            'timestamp' => $this->timestamp ?? microtime(true),
        ];
        if ($this->description !== null && $this->description !== '') {
            $out['description'] = $this->description;
        }
        if ($this->status !== 'ok') {
            $out['status'] = $this->status;
        }
        if ($this->data !== []) {
            $out['data'] = $this->data;
        }
        return $out;
    }
}
