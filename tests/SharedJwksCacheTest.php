<?php

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Mohemian\Flink\Contracts\KeySet;
use Mohemian\Flink\Exceptions\InvalidSignature;
use Mohemian\Flink\Facades\Flink;
use Mohemian\Flink\Rules\ValidPrefill;
use Mohemian\Flink\Testing\KeyPair;
use Mohemian\Flink\Tests\TestCase;

const SHARED_JWKS_AUDIENCE = 'https://rp.example.test';

const SHARED_JWKS_PROD = 'https://prod.flink.test';

const SHARED_JWKS_STAGE = 'https://stage.flink.test';

/**
 * Two apps, one cache repository: the configuration this SDK already scopes client tokens for.
 * Each call resolves a new key set through FlinkServiceProvider, which is what a process boots with.
 */
function sharedJwksUse(string $apiHost, ?string $jwksUrl = null, string $cacheKey = 'flink:jwks'): void
{
    config([
        'flink.api_host' => $apiHost,
        'flink.jwks_url' => $jwksUrl,
        'flink.cache.store' => null,
        'flink.cache.key' => $cacheKey,
        'flink.cache.ttl' => 86400,
        'flink.tenant_id' => TestCase::TENANT,
        'flink.prefill.audience' => SHARED_JWKS_AUDIENCE,
        'flink.prefill.journeys' => [TestCase::JOURNEY],
        'flink.results.audience' => TestCase::RP,
    ]);
    app()->forgetInstance(KeySet::class);
}

/**
 * @param  array<string, mixed>  $bodies  URL => list of JWKs, or a raw JSON response
 */
function sharedJwksFake(array &$bodies): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use (&$bodies) {
        if (! array_key_exists($request->url(), $bodies)) {
            return null;
        }
        $body = $bodies[$request->url()];

        return is_array($body) && array_is_list($body)
            ? Http::response(['keys' => $body])
            : Http::response($body);
    });
}

function sharedJwksUrl(string $host): string
{
    return $host.'/client/v1/.well-known/flow-results-jwks.json';
}

/**
 * @param  array<string, mixed>  $claims
 */
function sharedJwksPrefill(string $issuer, string $kid, string $private, array $claims = []): string
{
    return JWT::encode(array_merge([
        'iss' => $issuer,
        'aud' => SHARED_JWKS_AUDIENCE,
        'iat' => time(),
        'exp' => time() + 300,
        'jti' => 'prefill-'.bin2hex(random_bytes(4)),
        'ver' => 1,
        'tenant_id' => TestCase::TENANT,
        'session_id' => TestCase::SESSION,
        'journey' => TestCase::JOURNEY,
        'method' => 'eid',
        'reference' => TestCase::REF,
        'data' => ['givenName' => 'Erika', 'birthdate' => '1990-01-02'],
    ], $claims), $private, 'RS256', $kid, ['typ' => 'flow-prefill+jwt']);
}

/**
 * @param  array<string, mixed>  $claims
 */
function sharedJwksResults(string $issuer, string $kid, string $private, array $claims = []): string
{
    return JWT::encode(array_merge([
        'iss' => $issuer,
        'aud' => TestCase::RP,
        'iat' => time(),
        'jti' => 'result-'.bin2hex(random_bytes(4)),
        'ver' => 1,
        'tenantId' => TestCase::TENANT,
        'sessionId' => TestCase::SESSION,
        'journeyId' => TestCase::JOURNEY,
        'attributes' => [
            'givenName' => ['value' => 'Erika', 'source' => TestCase::EID],
            'birthdate' => ['value' => '1990-01-02', 'source' => TestCase::EID],
        ],
        'sources' => [TestCase::EID => ['obtainedAt' => '2026-10-20T08:30:00.000Z']],
    ], $claims), $private, 'ES256', $kid, ['typ' => 'flink-result+jwt']);
}

/**
 * A structurally valid token whose key id is on neither JWKS. Its signature is not a key the
 * cache will hold; the lookup still has to run before the signature is checked.
 *
 * @return array{0: string, 1: string} [jwt, private]
 */
function sharedJwksUnknown(string $issuer, string $type): array
{
    $throwaway = KeyPair::generate($type === 'results' ? 'e-throwaway' : 'throwaway', $type === 'results' ? 'ES256' : 'RS256');
    $jwt = $type === 'results'
        ? sharedJwksResults($issuer, 'missing-kid', $throwaway['private'])
        : sharedJwksPrefill($issuer, 'missing-kid', $throwaway['private']);

    return [$jwt, $throwaway['private']];
}

/** @return array{class: ?class-string, name: ?string, birthdate: ?string} */
function sharedJwksCatch(callable $verify): array
{
    try {
        $assertion = $verify();

        return ['class' => null, 'name' => $assertion->get('givenName'), 'birthdate' => $assertion->get('birthdate')];
    } catch (Throwable $e) {
        return ['class' => $e::class, 'name' => null, 'birthdate' => null];
    }
}

it('does not let a rejected prefill on one app replace the signing keys another app verifies with', function (): void {
    $prodKey = TestCase::key('prod-prefill');
    $stageKey = KeyPair::generate('stage-prefill');
    $prodJwks = sharedJwksUrl(SHARED_JWKS_PROD);
    $stageJwks = sharedJwksUrl(SHARED_JWKS_STAGE);
    $bodies = [
        $prodJwks => [$prodKey['jwk']],
        $stageJwks => [$stageKey['jwk']],
    ];
    sharedJwksFake($bodies);

    sharedJwksUse(SHARED_JWKS_PROD);
    expect(Flink::prefill(sharedJwksPrefill(SHARED_JWKS_PROD, 'prod-prefill', $prodKey['private']), TestCase::REF)->get('givenName'))->toBe('Erika');

    sharedJwksUse(SHARED_JWKS_STAGE);
    [$probe] = sharedJwksUnknown(SHARED_JWKS_STAGE, 'prefill');
    expect(fn () => Flink::prefill($probe, TestCase::REF))->toThrow(InvalidSignature::class);

    sharedJwksUse(SHARED_JWKS_PROD);
    $forged = sharedJwksPrefill(SHARED_JWKS_PROD, 'stage-prefill', $stageKey['private'], [
        'jti' => 'forged-prefill',
        'data' => ['givenName' => 'Forged', 'birthdate' => '1900-01-01'],
    ]);
    $rule = new ValidPrefill(TestCase::REF);
    $validator = Validator::make(['prefill_jwt' => $forged], ['prefill_jwt' => [$rule]]);
    $legitimate = sharedJwksCatch(fn () => Flink::prefill(
        sharedJwksPrefill(SHARED_JWKS_PROD, 'prod-prefill', $prodKey['private'], ['jti' => 'legit-again']),
        TestCase::REF,
    ));

    expect([
        'rule_passed' => $validator->passes(),
        'rule_name' => $rule->assertion?->get('givenName'),
        'rule_birthdate' => $rule->assertion?->get('birthdate'),
        'legitimate' => $legitimate,
        'stage_jwks_fetched' => Http::recorded(fn (Request $request): bool => $request->url() === $stageJwks)->isNotEmpty(),
    ])->toBe([
        'rule_passed' => false,
        'rule_name' => null,
        'rule_birthdate' => null,
        'legitimate' => ['class' => null, 'name' => 'Erika', 'birthdate' => '1990-01-02'],
        'stage_jwks_fetched' => true,
    ]);
});

it('does not let a rejected result token on one app replace the signing keys another app verifies with', function (): void {
    $prodKey = TestCase::key('e-prod');
    $stageKey = KeyPair::generate('e-stage', 'ES256');
    $prodJwks = sharedJwksUrl(SHARED_JWKS_PROD);
    $stageJwks = sharedJwksUrl(SHARED_JWKS_STAGE);
    $bodies = [
        $prodJwks => [$prodKey['jwk']],
        $stageJwks => [$stageKey['jwk']],
    ];
    sharedJwksFake($bodies);

    sharedJwksUse(SHARED_JWKS_PROD);
    expect(Flink::results(sharedJwksResults(SHARED_JWKS_PROD, 'e-prod', $prodKey['private']), TestCase::SESSION)->get('givenName'))->toBe('Erika');

    sharedJwksUse(SHARED_JWKS_STAGE);
    [$probe] = sharedJwksUnknown(SHARED_JWKS_STAGE, 'results');
    expect(fn () => Flink::results($probe, TestCase::SESSION))->toThrow(InvalidSignature::class);

    sharedJwksUse(SHARED_JWKS_PROD);
    $forged = sharedJwksCatch(fn () => Flink::results(sharedJwksResults(SHARED_JWKS_PROD, 'e-stage', $stageKey['private'], [
        'jti' => 'forged-result',
        'attributes' => [
            'givenName' => ['value' => 'Forged', 'source' => TestCase::EID],
            'birthdate' => ['value' => '1900-01-01', 'source' => TestCase::EID],
        ],
    ]), TestCase::SESSION));
    $legitimate = sharedJwksCatch(fn () => Flink::results(
        sharedJwksResults(SHARED_JWKS_PROD, 'e-prod', $prodKey['private'], ['jti' => 'legit-result']),
        TestCase::SESSION,
    ));

    expect([
        'forged' => $forged,
        'legitimate' => $legitimate,
    ])->toBe([
        'forged' => ['class' => InvalidSignature::class, 'name' => null, 'birthdate' => null],
        'legitimate' => ['class' => null, 'name' => 'Erika', 'birthdate' => '1990-01-02'],
    ]);
});

it('does not share signing keys when two apps set the same cache key but a different JWKS URL', function (): void {
    $apiHost = 'https://flink.example.test';
    $prodJwks = sharedJwksUrl($apiHost);
    $stageJwks = 'https://keys.stage.test/jwks.json';
    $prodKey = TestCase::key('prod-url');
    $stageKey = KeyPair::generate('stage-url');
    $bodies = [
        $prodJwks => [$prodKey['jwk']],
        $stageJwks => [$stageKey['jwk']],
    ];
    sharedJwksFake($bodies);

    sharedJwksUse($apiHost, null, 'rp:jwks');
    expect(Flink::prefill(sharedJwksPrefill($apiHost, 'prod-url', $prodKey['private']), TestCase::REF)->get('givenName'))->toBe('Erika');

    sharedJwksUse($apiHost, $stageJwks, 'rp:jwks');
    [$probe] = sharedJwksUnknown($apiHost, 'prefill');
    expect(fn () => Flink::prefill($probe, TestCase::REF))->toThrow(InvalidSignature::class);

    sharedJwksUse($apiHost, null, 'rp:jwks');
    $forged = sharedJwksCatch(fn () => Flink::prefill(sharedJwksPrefill($apiHost, 'stage-url', $stageKey['private'], [
        'data' => ['givenName' => 'Forged', 'birthdate' => '1900-01-01'],
    ]), TestCase::REF));
    $legitimate = sharedJwksCatch(fn () => Flink::prefill(
        sharedJwksPrefill($apiHost, 'prod-url', $prodKey['private'], ['jti' => 'legit-url']),
        TestCase::REF,
    ));

    expect([
        'forged' => $forged,
        'legitimate' => $legitimate,
    ])->toBe([
        'forged' => ['class' => InvalidSignature::class, 'name' => null, 'birthdate' => null],
        'legitimate' => ['class' => null, 'name' => 'Erika', 'birthdate' => '1990-01-02'],
    ]);
});

it('refetches a rotated key while the other app holds the shared refetch lock', function (): void {
    $prodKey = TestCase::key('prod-rotate');
    $rotated = TestCase::key('prod-rotated');
    $stageKey = KeyPair::generate('stage-rotate');
    $prodJwks = sharedJwksUrl(SHARED_JWKS_PROD);
    $stageJwks = sharedJwksUrl(SHARED_JWKS_STAGE);
    $bodies = [
        $prodJwks => [$prodKey['jwk']],
        $stageJwks => [$stageKey['jwk']],
    ];
    sharedJwksFake($bodies);

    sharedJwksUse(SHARED_JWKS_PROD);
    Flink::prefill(sharedJwksPrefill(SHARED_JWKS_PROD, 'prod-rotate', $prodKey['private']), TestCase::REF);

    sharedJwksUse(SHARED_JWKS_STAGE);
    [$probe] = sharedJwksUnknown(SHARED_JWKS_STAGE, 'prefill');
    expect(fn () => Flink::prefill($probe, TestCase::REF))->toThrow(InvalidSignature::class);

    // The lock lasts a minute. After it lapses the other app can take it again.
    $this->travel(61)->seconds();
    try {
        expect(fn () => Flink::prefill($probe, TestCase::REF))->toThrow(InvalidSignature::class);

        $bodies[$prodJwks] = [$prodKey['jwk'], $rotated['jwk']];
        sharedJwksUse(SHARED_JWKS_PROD);
        $rotatedToken = sharedJwksPrefill(SHARED_JWKS_PROD, 'prod-rotated', $rotated['private'], ['jti' => 'rotated']);
        $verified = sharedJwksCatch(fn () => Flink::prefill($rotatedToken, TestCase::REF));

        expect($verified)->toBe(['class' => null, 'name' => 'Erika', 'birthdate' => '1990-01-02']);
    } finally {
        $this->travelBack();
    }
});

it('does not verify a fetched result with signing keys another app wrote', function (): void {
    $prodKey = TestCase::key('e-fetch');
    $stageKey = KeyPair::generate('e-fetch-stage', 'ES256');
    $prodJwks = sharedJwksUrl(SHARED_JWKS_PROD);
    $stageJwks = sharedJwksUrl(SHARED_JWKS_STAGE);
    $tokenUrl = SHARED_JWKS_PROD.'/client/v1/auth/token';
    $resultUrl = SHARED_JWKS_PROD.'/client/v1/tenants/'.TestCase::TENANT.'/sessions/'.TestCase::SESSION.'/results';
    $legitimateJwt = sharedJwksResults(SHARED_JWKS_PROD, 'e-fetch', $prodKey['private'], ['jti' => 'fetched-legit']);
    $forgedJwt = sharedJwksResults(SHARED_JWKS_PROD, 'e-fetch-stage', $stageKey['private'], [
        'jti' => 'fetched-forged',
        'attributes' => [
            'givenName' => ['value' => 'Forged', 'source' => TestCase::EID],
            'birthdate' => ['value' => '1900-01-01', 'source' => TestCase::EID],
        ],
    ]);
    $bodies = [
        $prodJwks => [$prodKey['jwk']],
        $stageJwks => [$stageKey['jwk']],
        $tokenUrl => ['access_token' => 'client-token', 'token_type' => 'Bearer', 'expires_in' => 600],
        $resultUrl => ['signedResult' => $legitimateJwt],
    ];
    sharedJwksFake($bodies);
    config([
        'flink.results.client_key' => TestCase::key('ec1')['private'],
        'flink.results.client_key_id' => 'ec1',
    ]);

    sharedJwksUse(SHARED_JWKS_PROD);
    expect(Flink::fetchResult(TestCase::SESSION)->get('givenName'))->toBe('Erika');

    sharedJwksUse(SHARED_JWKS_STAGE);
    [$probe] = sharedJwksUnknown(SHARED_JWKS_STAGE, 'prefill');
    expect(fn () => Flink::prefill($probe, TestCase::REF))->toThrow(InvalidSignature::class);

    sharedJwksUse(SHARED_JWKS_PROD);
    $bodies[$resultUrl] = ['signedResult' => $forgedJwt];
    $forged = sharedJwksCatch(fn () => Flink::fetchResult(TestCase::SESSION));
    $bodies[$resultUrl] = ['signedResult' => sharedJwksResults(SHARED_JWKS_PROD, 'e-fetch', $prodKey['private'], ['jti' => 'fetched-again'])];
    $legitimate = sharedJwksCatch(fn () => Flink::fetchResult(TestCase::SESSION));

    expect([
        'forged' => $forged,
        'legitimate' => $legitimate,
    ])->toBe([
        'forged' => ['class' => InvalidSignature::class, 'name' => null, 'birthdate' => null],
        'legitimate' => ['class' => null, 'name' => 'Erika', 'birthdate' => '1990-01-02'],
    ]);
});
