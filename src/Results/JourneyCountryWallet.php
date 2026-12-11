<?php

declare(strict_types=1);

namespace Mohemian\Flink\Results;

/**
 * A country's EUDI wallet, where the journey offers it and FLINK verifies it (`Flink::fetchCountries()`,
 * FLNK-1687): start with `method: 'wallet'` and that country.
 */
final readonly class JourneyCountryWallet
{
    public function __construct(
        /**
         * Its name per BCP 47 locale tag. `en` is always there; ignore a tag you do not know.
         *
         * @var array<string, string>
         */
        public array $label,
        /** Its logo, to show beside the label; null when it has none. */
        public ?string $logoUri,
    ) {}
}
