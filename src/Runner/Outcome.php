<?php

declare(strict_types=1);

namespace Cohete\Mcp\Runner;

/** What a successful run gives the adapters: plain data without secrets, and where the secrets went. */
final readonly class Outcome
{
    /** @param bool $streamed the use case returned an Observable: the data is its LAST value, already delivered as the last item */
    public function __construct(public mixed $data, public ?string $secretsFile = null, public bool $streamed = false)
    {
    }

    /** The data as an array, adding where the secrets are. Ready to be encoded. */
    public function toPayload(): mixed
    {
        if ($this->secretsFile === null) {
            return $this->data;
        }

        return is_array($this->data)
            ? [...$this->data, 'secrets_file' => $this->secretsFile]
            : ['result' => $this->data, 'secrets_file' => $this->secretsFile];
    }
}
