<?php

namespace Database\Seeders;

use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    /**
     * One-time slug renames for finalists whose official slug changed
     * between content passes. updateOrCreate() below matches on the
     * *current* slug, so without this a rename would try to INSERT a
     * second row instead of updating the existing one — colliding on the
     * unique display_order and, in a real deploy, aborting the loop after
     * whichever finalists happened to sync before it. Renaming first
     * keeps the same row (id, members, any future votes) under its new
     * slug; safe to run repeatedly since it's a no-op once applied.
     *
     * @var array<string, string>
     */
    private const SLUG_RENAMES = [
        'repesca-gran-canaria-latidos' => 'repesca-gran-canaria-latido',
        'la-palma-awara' => 'la-palma-octava-modular',
    ];

    public function run(): void
    {
        foreach (self::SLUG_RENAMES as $from => $to) {
            Project::query()->where('slug', $from)->update(['slug' => $to]);
        }

        foreach ($this->finalists() as $finalist) {
            $members = $finalist['members'];
            unset($finalist['members']);

            $project = Project::query()->updateOrCreate(
                ['slug' => $finalist['slug']],
                [
                    ...$finalist,
                    'media_state' => 'image',
                    'logo_path' => null,
                    'image_path' => $finalist['image_path'] ?? 'projects/'.$finalist['slug'].'.webp',
                    'video_title' => null,
                    'external_url' => $finalist['external_url'] ?? null,
                    'external_url_label' => $finalist['external_url_label'] ?? null,
                    'is_published' => true,
                ],
            );

            foreach ($members as $index => $name) {
                $project->members()->updateOrCreate(
                    ['position' => $index + 1],
                    ['name' => $name],
                );
            }

            $project->members()->where('position', '>', count($members))->delete();
        }
    }

    /**
     * Public finalist descriptions and synthetic member aliases for the private demo.
     *
     * @return list<array{
     *     slug: string,
     *     display_order: int,
     *     team_name: string,
     *     project_name: string,
     *     island: string,
     *     summary: string,
     *     description: string,
     *     members: list<string>,
     *     media_state: string,
     *     image_path?: string,
     *     video_url: string|null,
     *     external_url?: string,
     *     external_url_label?: string,
     *     is_fictitious: bool
     * }>
     */
    private function finalists(): array
    {
        return [
            [
                'slug' => 'gran-canaria-ruta-sonora',
                'display_order' => 1,
                'team_name' => 'Equipo Ruta Sonora',
                'project_name' => 'Ruta Sonora (Salitre Records)',
                'island' => 'Gran Canaria',
                'summary' => 'Ruta Sonora es un espacio creativo que acompaña a artistas emergentes durante 6 meses creando su EP, documentando cada paso y culminando en un festival real.',
                'description' => 'Un estudio de grabación itinerante, montado en contenedores marítimos recuperados, que recorre Gran Canaria para dar voz a artistas emergentes de géneros no urbanos (rock, folk, indie, jazz, alternativo). El proceso avanza en tres fases -siembra, cultivo y cosecha- y culmina en un festival en directo. El proyecto combina patrocinios, ayudas institucionales, entradas y crowdfunding para sostener el modelo.',
                'members' => ['Equipo 01 · Integrante 01', 'Equipo 01 · Integrante 02', 'Equipo 01 · Integrante 03', 'Equipo 01 · Integrante 04'],
                'media_state' => 'image',
                'image_path' => 'projects/gran-canaria-ruta-sonora-salitre-records.webp',
                'video_url' => 'https://www.youtube.com/watch?v=ax3izlWlRGU',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'la-gomera-alisios',
                'display_order' => 2,
                'team_name' => 'Equipo Alisios',
                'project_name' => 'Alisios',
                'island' => 'La Gomera',
                'summary' => 'Programa de orientación vocacional y retorno de talento para jóvenes de La Gomera.',
                'description' => "La esencia que continúa. El viento de ayer, el talento de mañana.\n\nLa Gomera también vive en sus negocios, sus oficios y en las manos que mantienen su esencia. Sin embargo, muchas de estas actividades miran al futuro sin saber quién continuará su historia, mientras numerosos jóvenes desconocen las oportunidades que existen en su propia isla.\n\nALISIOS quiere acercar ambas realidades. A través de rutas por diferentes municipios, los jóvenes conocerán desde dentro las empresas y los oficios de La Gomera, escucharán a quienes los sostienen y descubrirán nuevas posibilidades para construir su futuro sin alejarse de sus raíces.\n\nPorque conocer nuestras raíces también puede ayudarnos a encontrar nuestro camino.\n\nDescubre ALISIOS desde dentro, conoce cada etapa del proyecto y acompáñanos en esta ruta:\n\nVota ALISIOS y ayúdanos a mantener viva la esencia de La Gomera.",
                'members' => ['Equipo 02 · Integrante 01', 'Equipo 02 · Integrante 02', 'Equipo 02 · Integrante 03'],
                'media_state' => 'image',
                'image_path' => 'projects/la-gomera-alisios-oficial-2026.webp',
                'video_url' => 'https://www.youtube.com/watch?v=OVafxuQYILM',
                'external_url' => 'https://www.proyectoalisios.es',
                'external_url_label' => 'Conoce el proyecto ALISIOS',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'tenerife-pyroscan',
                'display_order' => 3,
                'team_name' => 'Equipo PyroScan',
                'project_name' => 'PyroScan',
                'island' => 'Tenerife',
                'summary' => 'Plataforma de prevención y respuesta temprana ante incendios forestales que unifica alertas ciudadanas, administración y empresas para reducir el tiempo de reacción.',
                'description' => 'Tras el gran incendio de Tenerife de 2023, PyroScan propone unificar actores hoy dispersos -vecinos, administración pública y empresas- optimizando la infraestructura ya existente en lugar de construir una nueva. Combina una licencia para administraciones públicas, una API de riesgo para empresas (aseguradoras, eléctricas, turismo) y un canal gratuito de aviso ciudadano, con un plan de expansión que arranca en Canarias y mira a toda la Macaronesia.',
                'members' => ['Equipo 03 · Integrante 01', 'Equipo 03 · Integrante 02', 'Equipo 03 · Integrante 03', 'Equipo 03 · Integrante 04'],
                'media_state' => 'image',
                'video_url' => 'https://www.youtube.com/watch?v=DXX1Kjbb2kM',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'fuerteventura-alisiomed',
                'display_order' => 4,
                'team_name' => 'Equipo AlisioMed',
                'project_name' => 'AlisioMed',
                'island' => 'Fuerteventura',
                'summary' => 'Red insular de logística sanitaria aérea operada con drones eléctricos. El último kilómetro de salud, sin carretera.',
                'description' => 'Fuerteventura depende casi por completo de la carretera para el transporte sanitario, algo especialmente duro para quienes viven en núcleos rurales alejados. AlisioMed propone una red de drones eléctricos, operada por un tercero certificado, que conecta el hospital con los centros de salud y estos con el paciente rural -el tramo final que hoy nadie cubre-, sin necesidad de construir nueva infraestructura.',
                'members' => ['Equipo 04 · Integrante 01', 'Equipo 04 · Integrante 02', 'Equipo 04 · Integrante 03'],
                'media_state' => 'image',
                'video_url' => 'https://www.youtube.com/watch?v=ZI8iGXN2rcM',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'lanzarote-islas-infinitas',
                'display_order' => 5,
                'team_name' => 'Equipo Islas Infinitas',
                'project_name' => 'Islas Infinitas',
                'island' => 'Lanzarote',
                'summary' => 'Plataforma que impulsa un turismo sostenible que protege y da valor a lo local',
                'description' => 'Islas Infinitas plantea una certificación -a modo de distintivo de calidad- para negocios turísticos que cuidan el territorio, la cultura y la identidad insular, acompañada de una app que ayuda a redistribuir la actividad turística y dar más visibilidad al comercio local. El proceso de certificación avanza en cinco pasos: evaluación, diagnóstico, transformación, certificación y visibilidad.',
                'members' => ['Equipo 05 · Integrante 01', 'Equipo 05 · Integrante 02', 'Equipo 05 · Integrante 03', 'Equipo 05 · Integrante 04'],
                'media_state' => 'image',
                'video_url' => 'https://www.youtube.com/watch?v=vGqhX2cY1Wc',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'la-palma-octava-modular',
                'display_order' => 6,
                'team_name' => 'EQUIPO OCTAVA MODULAR',
                'project_name' => 'OCTAVA MODULAR',
                'island' => 'La Palma',
                'summary' => 'Octava Modular es un operador de vivienda de emergencia: instalamos comunidades habitacionales temporales, listas para habitar, en menos de 72 horas.',
                'description' => '',
                'members' => ['Equipo 06 · Integrante 01', 'Equipo 06 · Integrante 02', 'Equipo 06 · Integrante 03', 'Equipo 06 · Integrante 04'],
                'media_state' => 'image',
                'image_path' => 'projects/la-palma-octava-modular-logo.webp',
                'video_url' => 'https://www.youtube.com/watch?v=vC5mDq-hJho',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'el-hierro-mi-campo',
                'display_order' => 7,
                'team_name' => 'Equipo Mi Campo',
                'project_name' => 'Mi Campo',
                'island' => 'El Hierro',
                'summary' => 'Conectando el futuro con la tierra. El Hierro, Canarias.',
                'description' => 'El relevo generacional en el campo herreño está en riesgo: la mayoría de agricultores supera los 55 años y cada año emigra más gente joven. Mi Campo construye un ecosistema digital que conecta fincas locales con jóvenes desempleados, los forma en el propio terreno y los acompaña hacia la profesionalización, con un piloto centrado en un pequeño número de fincas e ingresos ligados a la venta de sus productos.',
                'members' => ['Equipo 07 · Integrante 01', 'Equipo 07 · Integrante 02', 'Equipo 07 · Integrante 03'],
                'media_state' => 'image',
                'video_url' => 'https://www.youtube.com/watch?v=cPGhZVSTJss',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'la-graciosa-viva',
                'display_order' => 8,
                'team_name' => 'Equipo La Graciosa Viva',
                'project_name' => 'La Graciosa Viva',
                'island' => 'La Graciosa',
                'summary' => 'La Graciosa Viva es una estación turística interactiva y sostenible que muestra la ocupación de las playas y senderos para ayudar a distribuir mejor la afluencia, sin limitar el acceso a nadie.',
                'description' => "En La Graciosa, los turistas se concentran en las mismas playas y senderos, lo que satura el entorno, daña el paisaje y genera roce con los vecinos. Las soluciones actuales, como los paneles informativos de las oficinas de turismo, se limitan a informar o a restringir el acceso, sin cambiar realmente el comportamiento del visitante.\n\nLa Graciosa Viva propone una estación turística interactiva y sostenible que reparte mejor a los visitantes sin reducir su número: antes de salir, un mapa inteligente muestra el nivel de ocupación de cada playa o sendero y recomienda alternativas menos saturadas, sin prohibir ni limitar el acceso a ningún punto.\n\nLa estación, modular y alimentada con energía solar, incorpora además zona de descanso, tienda, alquiler de kayak, paddle surf y snorkel, y un punto de agua y reciclaje. El modelo de negocio combina la venta, instalación y mantenimiento de estaciones a cabildos y ayuntamientos con la venta directa de paquetes de experiencia a los turistas desde la propia pantalla.",
                'members' => ['Equipo 08 · Integrante 01', 'Equipo 08 · Integrante 02', 'Equipo 08 · Integrante 03', 'Equipo 08 · Integrante 04'],
                'media_state' => 'image',
                'video_url' => 'https://www.youtube.com/watch?v=FG1PXEAfH-U',
                'is_fictitious' => false,
            ],
            [
                'slug' => 'repesca-gran-canaria-latido',
                'display_order' => 9,
                'team_name' => 'EQUIPO LATIDOS',
                'project_name' => 'LATIDOS',
                'island' => 'Repesca Gran Canaria',
                'summary' => 'LATIDOS convierte tus paseos por el barrio en descuentos en el comercio local.',
                'description' => "En Canarias cierran comercios de barrio a un ritmo acelerado mientras la actividad física de la población cae, dos problemas que LATIDOS conecta con una misma herramienta. El usuario recorre rutas gamificadas por el barrio con una pulsera LATIDOS, sin necesidad de smartphone, valida el paseo pasándola por un lector en un comercio local adherido y esos pasos se convierten en un descuento inmediato en su compra.\n\nEl proyecto combina financiación institucional con una cuota mensual de los comercios adheridos, de forma que cada euro público invertido se traduce en varios euros de consumo en las tiendas del barrio. El plan arranca con un piloto en un barrio y prevé expandirse progresivamente a más zonas.",
                'members' => ['Equipo 09 · Integrante 01', 'Equipo 09 · Integrante 02', 'Equipo 09 · Integrante 03'],
                'media_state' => 'image',
                'image_path' => 'projects/repesca-gran-canaria-latidos-oficial.webp',
                'video_url' => 'https://www.youtube.com/watch?v=iM0NJzyDI7A',
                'is_fictitious' => false,
            ],
        ];
    }
}
