<?php

use App\Support\PublicProjectUrl;

it('encodes a project slug as one RFC 3986 path and query component', function () {
    $slug = 'equipo a&b?#/final';

    expect(PublicProjectUrl::detail($slug))->toBe('/proyectos/equipo%20a%26b%3F%23%2Ffinal')
        ->and(PublicProjectUrl::vote($slug))->toBe('/votar?proyecto=equipo%20a%26b%3F%23%2Ffinal');
});
