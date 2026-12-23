<?php

namespace App\Support;

final class PublicProjectUrl
{
    public static function detail(string $slug): string
    {
        return '/proyectos/'.rawurlencode($slug);
    }

    public static function vote(string $slug): string
    {
        return '/votar?'.http_build_query(
            ['proyecto' => $slug],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }
}
