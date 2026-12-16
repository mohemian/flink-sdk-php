<?php

declare(strict_types=1);

namespace Mohemian\Flink\Results;

/**
 * A country a journey covers, with the eIDs it offers there (FLNK-1181). Pass its `country` and `test`
 * back to `Flink::startSession()` as they are.
 */
final readonly class JourneyCountry
{
    /**
     * @param  list<Eid>  $eids  in FLINK's order; empty when the journey offers none there
     * @param  array<string, string>|null  $label  its name per locale, always with `en`, `Austria (test)` for a test country; null where FLINK sends none
     */
    public function __construct(
        /**
         * As this FLINK spells it: its market code (`at`, or `at-test` for the test country), or the
         * ISO 3166-1 alpha-2 code, `AT` for both (FLNK-1721). Two entries can share it: tell them
         * apart by `test`.
         */
        public string $country,
        public array $eids,
        /** The EUDI wallet there (FLNK-1687); null where the journey offers none or FLINK verifies none. */
        public ?JourneyCountryWallet $wallet = null,
        /** Whether this is the country's test environment, with test eIDs only (FLNK-1721). */
        public bool $test = false,
        public ?array $label = null,
    ) {}
}
