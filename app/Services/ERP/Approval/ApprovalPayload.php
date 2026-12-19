<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use InvalidArgumentException;

final class ApprovalPayload
{
    /** @param array<string|int, mixed> $payload */
    public function hash(array $payload): string
    {
        return hash('sha256', json_encode($this->normalize($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $child) {
                $value[$key] = $this->normalize($child);
            }

            return $value;
        }
        if ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
            return $value;
        }
        throw new InvalidArgumentException('Approval evidence accepts JSON scalars and arrays; represent exact decimals as strings.');
    }
}
