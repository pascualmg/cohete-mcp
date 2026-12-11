<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/**
 * What the OnInvoke hook learns about one invocation.
 *
 * - input: the raw input SANITIZED (see `InputSpec::sanitize()`): only declared fields that are neither `#[Secret]`
 *   nor `#[Field(sensitive: true)]`. Never the confirmation.
 * - error: why it was rejected or failed, exactly as the client saw it (`UseCaseError::toArray()`: kind, message, code,
 *   fields, data), null when ok. Not the exception: its trace could carry the raw input, secrets included.
 * - requestId: the same id the handler got in its Invocation.
 */
final readonly class InvocationResult
{
    /**
     * @param array<string, mixed> $input
     * @param array{kind: string, message: string, code?: string, fields?: array<string, string>, data?: array<string, scalar|null>}|null $error
     */
    public function __construct(
        public InvocationStatus $status,
        public array $input,
        public string $requestId,
        public float $durationMs,
        public ?array $error = null,
    ) {
    }
}
