<?php

it('honors X-Forwarded-Proto from the proxy so generated URLs use https', function () {
    $response = $this->withServerVariables([
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ])->get('/admin');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://');
});

it('defaults to the request scheme when no proxy header is present', function () {
    $response = $this->get('/admin');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('http://');
});
