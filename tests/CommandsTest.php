<?php

use Illuminate\Support\Facades\Http;
use Mohemian\Flink\Exceptions\InvalidSignature;
use Mohemian\Flink\Facades\Flink;
use Mohemian\Flink\Tests\TestCase;

it('clears the cached keys so the next verification refetches them', function (): void {
    Flink::prefill($this->jwt([]), TestCase::REF);
    Flink::prefill($this->jwt([]), TestCase::REF);
    Http::assertSentCount(1);

    $this->artisan('flink:keys:clear')->assertSuccessful();
    Flink::prefill($this->jwt([]), TestCase::REF);

    Http::assertSentCount(2);
});

it('releases the refetch lock so a key rotated after the clear is refetched at once', function (): void {
    $this->served = [['k1'], ['k1'], ['k1'], ['k1', 'k2']];
    expect(fn () => Flink::prefill($this->jwt([], ['kid' => 'k2']), TestCase::REF))->toThrow(InvalidSignature::class);
    Http::assertSentCount(2);

    $this->artisan('flink:keys:clear')->assertSuccessful();

    expect(Flink::prefill($this->jwt(['jti' => 'j2'], ['kid' => 'k2']), TestCase::REF)->data)->toBe(['givenName' => 'Erika']);
    Http::assertSentCount(4);
});

it('publishes the config and names the variables still missing', function (): void {
    $published = config_path('flink.php');
    @unlink($published);
    config(['flink.tenant_id' => null]);

    try {
        $this->artisan('flink:install')
            ->expectsOutputToContain('FLINK_TENANT_ID')
            ->expectsOutputToContain('FLINK_JOURNEY_ID')
            ->assertSuccessful();
        expect($published)->toBeFile();
    } finally {
        @unlink($published);
    }
});
