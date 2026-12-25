<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

test('a test cannot send a real http request', function () {
    expect(fn () => Http::get('https://example.com'))->toThrow(StrayRequestException::class);
});
