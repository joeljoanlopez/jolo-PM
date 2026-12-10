<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Una PR abierta. `headRef` es su rama de origen cuando está en el mismo repo
 * (null si viene de un fork): sirve para no contar esa rama como "sin PR".
 */
final class PullRequest implements \JsonSerializable
{
    public function __construct(
        public readonly int $number,
        public readonly string $title,
        public readonly string $url,
        public readonly bool $draft,
        public readonly string $headSha,
        public readonly ?string $headRef = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'number' => $this->number,
            'title' => $this->title,
            'url' => $this->url,
            'draft' => $this->draft,
        ];
    }
}
