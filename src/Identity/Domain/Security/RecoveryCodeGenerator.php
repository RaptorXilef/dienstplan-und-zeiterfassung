<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

final readonly class RecoveryCodeGenerator
{
    public const int DEFAULT_COUNT = 8;
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const int GROUP_LENGTH = 4;
    private const int GROUP_COUNT = 3;

    /**
     * @return list<string>
     */
    public function generateSet(int $count = self::DEFAULT_COUNT): array
    {
        if ($count < 1 || $count > 32) {
            throw new \InvalidArgumentException('Recovery code count must be between 1 and 32.');
        }

        $codes = [];
        while (count($codes) < $count) {
            $code = $this->generateSingleCode();
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    public function normalize(string $input): string
    {
        $cleaned = preg_replace('/[\s-]+/', '', strtoupper(trim($input)));

        return is_string($cleaned) ? $cleaned : '';
    }

    /**
     * @param list<string> $plainCodes
     *
     * @return list<string>
     */
    public function hashCodes(array $plainCodes): array
    {
        $hashes = [];
        foreach ($plainCodes as $code) {
            $normalized = $this->normalize($code);
            if ($normalized === '') {
                throw new \InvalidArgumentException('Recovery code must not be empty.');
            }

            $hashes[] = password_hash($normalized, PASSWORD_DEFAULT);
        }

        return $hashes;
    }

    /**
     * Verifies a user-provided recovery code against stored hashes.
     *
     * Returns the remaining hashes (with the matched hash removed) when valid, or null on mismatch.
     *
     * @param list<string> $storedHashes
     *
     * @return list<string>|null
     */
    public function verifyAndConsume(string $inputCode, array $storedHashes): ?array
    {
        $normalized = $this->normalize($inputCode);
        if ($normalized === '' || $storedHashes === []) {
            return null;
        }

        $matchedIndex = null;
        foreach ($storedHashes as $index => $hash) {
            if (password_verify($normalized, $hash) && $matchedIndex === null) {
                $matchedIndex = $index;
            }
        }

        if ($matchedIndex === null) {
            return null;
        }

        $remaining = [];
        foreach ($storedHashes as $index => $hash) {
            if ($index !== $matchedIndex) {
                $remaining[] = $hash;
            }
        }

        return $remaining;
    }

    private function generateSingleCode(): string
    {
        $maxIndex = strlen(self::ALPHABET) - 1;
        $groups = [];

        for ($group = 0; $group < self::GROUP_COUNT; ++$group) {
            $chunk = '';
            for ($i = 0; $i < self::GROUP_LENGTH; ++$i) {
                $chunk .= self::ALPHABET[random_int(0, $maxIndex)];
            }
            $groups[] = $chunk;
        }

        return implode('-', $groups);
    }
}
