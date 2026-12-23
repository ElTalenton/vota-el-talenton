<x-layouts.public title="Política de cookies | El Talentón 2026" description="Política de cookies de El Talentón 2026.">
    <x-legal.page title="Política de cookies">
        <section>
            <h2>Titular del sitio web</h2>
            <p>El responsable del sitio es KAIROS BUSINESS CONSULTORA S. L. Puedes consultar los datos completos en el <a href="{{ route('legal.notice') }}">Aviso legal</a>.</p>
        </section>

        <section>
            <h2>Qué son las cookies</h2>
            <p>Las cookies son pequeños archivos que el navegador guarda para permitir el funcionamiento de determinadas funciones. También pueden emplearse tecnologías similares, como almacenamiento local del navegador.</p>
        </section>

        <section>
            <h2>Uso actual en esta web</h2>
            <p>El sitio no utiliza analítica, publicidad ni marketing. Usa tecnologías técnicas necesarias para la sesión, la protección de formularios y el consentimiento. Los vídeos de YouTube son contenido externo opcional y no se cargan hasta que lo permites.</p>
        </section>

        <section>
            <h2>Tecnologías técnicas utilizadas</h2>
            <div class="legal-page__table-wrap" tabindex="0">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Cookie/tecnología</th>
                            <th scope="col">Proveedor</th>
                            <th scope="col">Tipo</th>
                            <th scope="col">Finalidad</th>
                            <th scope="col">Duración</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th scope="row"><code>el-talenton-2026-session</code></th>
                            <td>El Talentón / Laravel</td>
                            <td>Necesaria</td>
                            <td>Mantener la sesión y el estado técnico de formularios.</td>
                            <td>120 minutos de inactividad.</td>
                        </tr>
                        <tr>
                            <th scope="row"><code>XSRF-TOKEN</code></th>
                            <td>El Talentón / Laravel</td>
                            <td>Necesaria</td>
                            <td>Proteger las solicitudes frente a falsificación.</td>
                            <td>120 minutos, ligada a la sesión.</td>
                        </tr>
                        <tr>
                            <th scope="row"><code>talenton_cookie_consent_v1</code></th>
                            <td>El Talentón</td>
                            <td>Preferencia</td>
                            <td>Recordar la elección sobre contenido externo.</td>
                            <td>Hasta 12 meses o hasta que la cambies.</td>
                        </tr>
                        <tr>
                            <th scope="row">YouTube con privacidad mejorada</th>
                            <td>YouTube</td>
                            <td>Contenido externo opcional</td>
                            <td>Reproducir vídeos de candidaturas tras consentimiento.</td>
                            <td>Variable según la política de YouTube.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section>
            <h2>Analítica y marketing</h2>
            <p>No se utilizan cookies de analítica ni de marketing en esta web.</p>
        </section>

        <section>
            <h2>Servicios externos</h2>
            <p>Las fichas de proyectos pueden incorporar vídeos de YouTube mediante <code>youtube-nocookie.com</code>. No se carga el reproductor hasta que aceptas el contenido externo desde el panel de consentimiento.</p>
        </section>

        <section>
            <h2>Cómo cambiar tu decisión</h2>
            <p>Puedes modificar tu elección en cualquier momento desde <button class="legal-page__inline-button" type="button" data-cookie-open>Configurar cookies</button>. Las cookies estrictamente necesarias permanecen activas porque son necesarias para que la sesión y los formularios funcionen.</p>
        </section>

        <section>
            <h2>Ejercicio de derechos</h2>
            <p>Para cuestiones de privacidad puedes escribir a <a href="mailto:info@eltalenton.com">info@eltalenton.com</a>. Consulta información adicional en la <a href="{{ route('legal.privacy') }}">Política de privacidad</a>.</p>
        </section>
    </x-legal.page>
</x-layouts.public>
