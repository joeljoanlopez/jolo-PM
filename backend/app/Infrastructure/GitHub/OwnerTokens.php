<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

/** Lee GITHUB_TOKENS: `propietario:token,otro:token`. */
final class OwnerTokens
{
    /**
     * El error dice la posición y nunca el contenido, que puede ser un token.
     *
     * @return array<string, string> propietario en minúsculas => token
     * @throws \InvalidArgumentException
     */
    public static function parse(#[\SensitiveParameter] string $value): array
    {
        $tokens = [];
        foreach (explode(',', $value) as $i => $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (!preg_match('/^([\w-]+):([^\s:]+)$/', $entry, $m)) {
                throw new \InvalidArgumentException(sprintf(
                    'GITHUB_TOKENS: la entrada %d no tiene la forma propietario:token.',
                    $i + 1,
                ));
            }
            // GitHub no distingue mayúsculas en los propietarios.
            $owner = strtolower($m[1]);
            if (isset($tokens[$owner])) {
                throw new \InvalidArgumentException(sprintf(
                    'GITHUB_TOKENS: la entrada %d repite un propietario.',
                    $i + 1,
                ));
            }
            $tokens[$owner] = $m[2];
        }

        return $tokens;
    }
}
