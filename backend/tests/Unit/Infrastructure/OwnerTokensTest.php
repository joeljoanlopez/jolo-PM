<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use App\Infrastructure\GitHub\OwnerTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OwnerTokensTest extends TestCase
{
    public function test_parses_owner_token_pairs(): void
    {
        $this->assertSame([], OwnerTokens::parse(''));
        $this->assertSame(
            ['joeljoanlopez' => 'ghp_a', 'mi-org' => 'github_pat_b'],
            OwnerTokens::parse(' joeljoanlopez:ghp_a, Mi-Org:github_pat_b ,'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'sin propietario' => ['a:ghp_a,ghp_secreto'];
        yield 'sin token' => ['a:ghp_a,ghp_secreto:'];
        yield 'separado por espacios' => ['a:ghp_a,b:ghp_secreto c:ghp_c'];
        yield 'propietario repetido' => ['a:ghp_a,A:ghp_secreto'];
    }

    #[DataProvider('invalid')]
    public function test_invalid_entry_is_reported_by_position_without_leaking_it(string $value): void
    {
        try {
            OwnerTokens::parse($value);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('GITHUB_TOKENS', $e->getMessage());
            $this->assertStringContainsString('2', $e->getMessage());
            $this->assertStringNotContainsString('ghp_', $e->getMessage());
        }
    }
}
