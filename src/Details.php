<?php

declare(strict_types=1);

namespace I18next;

/** What t() returns with ['returnDetails' => true]. */
final class Details implements \JsonSerializable
{
    /** @param array<string, mixed> $usedParams */
    public function __construct(
        public mixed $res,
        public mixed $usedKey = null,
        public mixed $exactUsedKey = null,
        public mixed $usedLng = null,
        public mixed $usedNS = null,
        public array $usedParams = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'res' => $this->res instanceof Undefined ? null : $this->res,
            'usedKey' => $this->usedKey,
            'exactUsedKey' => $this->exactUsedKey,
            'usedLng' => $this->usedLng,
            'usedNS' => $this->usedNS,
            'usedParams' => $this->usedParams,
        ];
    }
}
