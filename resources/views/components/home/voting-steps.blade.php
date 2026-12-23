@props(['votingActive' => false])

<section id="pasos" class="home-steps-a2" aria-labelledby="pasos-titulo">
    <div class="home-section-inner home-steps-a2__inner">
        <div class="home-steps-a2__intro" data-home-reveal>
            <p class="home-eyebrow home-eyebrow--warm">El recorrido</p>
            <h2 id="pasos-titulo">Votar son tres pasos</h2>
            <p>Un recorrido corto: mirar, elegir y confirmar. Puedes empezar por cualquier candidatura y volver al listado cuando quieras.</p>

            @if ($votingActive)
                <div class="home-steps-a2__note">
                    <span aria-hidden="true">↺</span>
                    El voto se puede retomar; el código caduca y se puede volver a pedir.
                </div>
            @endif
        </div>

        <ol class="home-steps-a2__list" data-home-reveal data-home-delay="80">
            <li class="home-steps-a2__item">
                <span class="home-steps-a2__number home-steps-a2__number--one" aria-hidden="true">1</span>
                <div>
                    <h3>Conoce los proyectos</h3>
                    <p>Entra en cada candidatura para ver el equipo, la isla y el vídeo de presentación.</p>
                </div>
            </li>
            <li class="home-steps-a2__item">
                <span class="home-steps-a2__number home-steps-a2__number--two" aria-hidden="true">2</span>
                <div>
                    <h3>Elige una candidatura</h3>
                    <p>Selecciónala desde el listado o desde su propia página. Queda preseleccionada al votar.</p>
                </div>
            </li>
            <li class="home-steps-a2__item">
                <span class="home-steps-a2__number home-steps-a2__number--three" aria-hidden="true">3</span>
                <div>
                    <h3>Verifica tu correo</h3>
                    <p>Recibes un código, lo introduces y tu voto queda registrado con confirmación en pantalla.</p>
                </div>
            </li>
        </ol>
    </div>
</section>
