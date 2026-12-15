<?php

use Illuminate\Support\Facades\Route;

it('ignores a forged X-Forwarded-Host when it generates URLs', function () {
    Route::get('/_forwarded-host-probe', fn () => url('/probe'));

    $this->withHeaders(['X-Forwarded-Host' => 'evil.example'])
        ->get('/_forwarded-host-probe')
        ->assertOk()
        ->assertDontSee('evil.example');
});

it('still applies X-Forwarded-Proto from the proxy', function () {
    Route::get('/_forwarded-host-probe', fn () => url('/probe'));

    $this->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/_forwarded-host-probe')
        ->assertOk()
        ->assertSee('https://', false);
});

it('does not crash the login and password-reset limiters on an array email', function () {
    expect($this->post('/login', ['email' => ['x'], 'password' => 'x'])->status())->toBeLessThan(500);
    expect($this->post('/forgot-password', ['email' => ['x']])->status())->toBeLessThan(500);
});
