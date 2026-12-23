@php
    // Order is the single source of truth from the official 2026 poster
    // ("cartel fiesta 2026-final.jpg"): read top row left-to-right, then
    // bottom row left-to-right. Institutions require this exact order and
    // hierarchy to be reproduced on the web. "La Grada" appears in the
    // poster but is deliberately excluded here (see the dedicated test);
    // the old generic "Gobierno de Canarias" mark is superseded by the new
    // "islas iguales" artwork and is no longer referenced.
    $filaSuperior = [
        ['src' => '/images/institutional/organiza-gobierno-canarias-islas-iguales.png', 'alt' => 'Gobierno de Canarias · islas iguales'],
        ['src' => '/images/institutional/organiza-gobierno-canarias-sce.png', 'alt' => 'Gobierno de Canarias · Servicio Canario de Empleo'],
        ['src' => '/images/institutional/organiza-red-cide.png', 'alt' => 'Red CIDE'],
        ['src' => '/images/brand/logo-azul.png', 'alt' => 'El Talentón'],
        ['src' => '/images/institutional/colabora-escudo-negro.png', 'alt' => 'Entidad colaboradora'],
        ['src' => '/images/institutional/colabora-cabildo-la-gomera.png', 'alt' => 'Cabildo Insular de La Gomera'],
        ['src' => '/images/institutional/colabora-cabildo-el-hierro.png', 'alt' => 'Cabildo de El Hierro'],
        ['src' => '/images/institutional/colabora-juventud-canaria-com.png', 'alt' => 'juventudcanaria.com'],
        ['src' => '/images/institutional/colabora-cabildo-fuerteventura.png', 'alt' => 'Cabildo de Fuerteventura'],
        ['src' => '/images/institutional/colabora-centro-insular-juventud.png', 'alt' => 'Centro Insular de Juventud'],
        ['src' => '/images/institutional/colabora-universidad-la-laguna.png', 'alt' => 'Universidad de La Laguna'],
        ['src' => '/images/institutional/colabora-fundacion-ull.png', 'alt' => 'Fundación General Universidad de La Laguna'],
        ['src' => '/images/institutional/colabora-ayto-la-laguna.png', 'alt' => 'Ayuntamiento de San Cristóbal de La Laguna'],
    ];

    $filaInferior = [
        ['src' => '/images/institutional/colabora-ayto-las-palmas-gc.png', 'alt' => 'Ayuntamiento de Las Palmas de Gran Canaria'],
        ['src' => '/images/institutional/colabora-lpgc-tu-ciudad.png', 'alt' => 'LPGC · Tu ciudad para vivir'],
        ['src' => '/images/institutional/colabora-lpa-juventud.png', 'alt' => 'LPA Juventud'],
        ['src' => '/images/institutional/colabora-archipielago-next.png', 'alt' => 'Archipiélago Next'],
        ['src' => '/images/institutional/colabora-camara-comercio-sc-tenerife.png', 'alt' => 'Cámara de Comercio de Santa Cruz de Tenerife'],
        ['src' => '/images/institutional/colabora-camara-comercio-lanzarote.png', 'alt' => 'Cámara de Comercio de Lanzarote y La Graciosa'],
        ['src' => '/images/institutional/colabora-camara-comercio-la-palma.png', 'alt' => 'Cámara de Comercio de Santa Cruz de Tenerife · Delegación de La Palma'],
        ['src' => '/images/institutional/colabora-faep.png', 'alt' => 'FAEP'],
        ['src' => '/images/institutional/colabora-arrecife-juventud.png', 'alt' => 'Arrecife · Concejalía de Juventud'],
        ['src' => '/images/institutional/colabora-ayto-teguise.png', 'alt' => 'Ayuntamiento de Teguise'],
        ['src' => '/images/institutional/colabora-itc.png', 'alt' => 'ITC · Instituto Tecnológico de Canarias'],
        ['src' => '/images/institutional/colabora-erasmus-young-entrepreneurs.png', 'alt' => 'Erasmus for Young Entrepreneurs'],
        ['src' => '/images/institutional/colabora-union-europea.png', 'alt' => 'Una iniciativa de la Unión Europea'],
        ['src' => '/images/institutional/colabora-juntos-al-exito.png', 'alt' => 'Juntos al éxito'],
    ];
@endphp

<section class="institutional-footer" aria-labelledby="institutional-footer-titulo">
    <h2 id="institutional-footer-titulo" class="sr-only">Entidades organizadoras y colaboradoras</h2>

    <div class="home-section-inner institutional-footer__inner">
        <div class="institutional-footer__group">
            <div class="institutional-footer__logos">
                @foreach ($filaSuperior as $logo)
                    <span class="institutional-footer__logo"><img src="{{ $logo['src'] }}" alt="{{ $logo['alt'] }}" loading="lazy" decoding="async"></span>
                @endforeach
            </div>
            <div class="institutional-footer__logos">
                @foreach ($filaInferior as $logo)
                    <span class="institutional-footer__logo"><img src="{{ $logo['src'] }}" alt="{{ $logo['alt'] }}" loading="lazy" decoding="async"></span>
                @endforeach
            </div>
        </div>
    </div>
</section>
