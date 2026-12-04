<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

use RuntimeException;

/**
 * Base of the domain errors the adapters understand. A use case (or an ErrorMapper translating the
 * app's own exceptions) throws or rejects with one of the subclasses.
 *
 * - fields: error per input field (`['email' => 'Not a valid email']`), for the form, the console and the LLM.
 * - code: stable machine-readable code (`slug_taken`).
 * - data: extra figures (`['max' => 20]`). Must not contain secrets: it is printed.
 */
abstract class UseCaseError extends RuntimeException
{
    /**
     * @param array<string, string> $fields
     * @param array<string, scalar|null> $data
     */
    public function __construct(
        string $message,
        public readonly array $fields = [],
        public readonly ?string $errorCode = null,
        public readonly array $data = [],
    ) {
        parent::__construct($message);
    }

    abstract public function kind(): ErrorKind;

    /** @return array{kind: string, message: string, code?: string, fields?: array<string, string>, data?: array<string, scalar|null>} */
    public function toArray(): array
    {
        $out = ['kind' => $this->kind()->value, 'message' => $this->getMessage()];
        if ($this->errorCode !== null) {
            $out['code'] = $this->errorCode;
        }
        if ($this->fields !== []) {
            $out['fields'] = $this->fields;
        }
        if ($this->data !== []) {
            $out['data'] = $this->data;
        }

        return $out;
    }
}
