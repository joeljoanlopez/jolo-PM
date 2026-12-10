<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Una rama del repo y el commit en su punta. `lastCommitAt` es la fecha de ese
 * commit, cuando ya se ha consultado.
 */
final class Branch implements \JsonSerializable
{
    public function __construct(
        public readonly string $name,
        public readonly string $headSha,
        public readonly ?\DateTimeImmutable $lastCommitAt = null,
    ) {
    }

    public function withLastCommitAt(\DateTimeImmutable $at): self
    {
        return new self($this->name, $this->headSha, $at);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'lastCommitAt' => $this->lastCommitAt?->format(DATE_ATOM),
        ];
    }
}
