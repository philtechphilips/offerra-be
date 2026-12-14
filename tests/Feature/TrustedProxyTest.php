<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_proxy-check', fn (Request $request) => [
        'secure' => $request->secure(),
        'ip' => $request->ip(),
    ]);
});

test('the proxy in front is trusted from a private address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->getJson('http://localhost/_proxy-check', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '41.58.2.7'])
        ->assertExactJson(['secure' => true, 'ip' => '41.58.2.7']);
});

test('forwarded headers from a public address are ignored', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '41.58.2.7'])
        ->getJson('http://localhost/_proxy-check', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '1.2.3.4'])
        ->assertExactJson(['secure' => false, 'ip' => '41.58.2.7']);
});
