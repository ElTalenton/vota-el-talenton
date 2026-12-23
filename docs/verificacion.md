# Verificación local de la reconstrucción · 23/12/2026

Entorno: PHP 8.5.8, Composer 2.11.1, Node 22.14.0, npm 11.7.0 y SQLite. Instalación limpia desde locks. No se conectó la aplicación a servicios reales.

- Pest: 585 pruebas superadas y 3.360 aserciones tras el cierre de inscripciones; dos pruebas de alta pública omitidas por diseño. Pint, validación estricta de Composer y requisitos de plataforma correctos.
- Auditoría Composer y npm: cero avisos en los locks de esta revisión. Repetir antes de publicar; estas comprobaciones no cubren la imagen base ni el código de la aplicación.
- Vite compiló correctamente. Avisó de que la optimización opcional de fallback de fuentes necesita Fontaine; no afecta la disponibilidad de los assets compilados.
- Demo HTTP: 14 páginas devolvieron 200; se sirvieron las nueve imágenes y sus bytes coincidieron. Las 43 entradas del inventario coinciden en tamaño y SHA-256. El administrador anónimo redirige al login. Base desechable tras el recorrido: nueve filas agregadas, 32 alias y cero votos, verificaciones y trabajos de cola.
- PHPStan con 512 MiB: cero errores tras la corrección del tipado en el comando de restablecimiento de contraseña.
- Modo archivo: la portada muestra «Inscripción cerrada» y desaparecen los campos y enlaces de reserva en la navegación pública. Un envío desde un formulario abierto antes del cierre recibe HTTP 403; la operación de dominio devuelve `closed` sin guardar datos ni encolar correo. El modo normal mantiene sus pruebas de inscripción.
- El Compose heredado pasó validación sintáctica sin resolver el archivo de entorno. La comprobación HTTP no sustituye un build o smoke de contenedores, una revisión visual de navegador ni validación de PostgreSQL, carga, correo real o recuperación.

Huellas efectivas de esta reconstrucción:

```text
0353432941ba6e4612dc76634ec532e277f6e39b57ee97fa82cde3e186b62038  composer.lock
3d5f508f71177644d45ba72f79c371b6862b8f7f205bd63a2f9982dca24653b9  package-lock.json
```

Composer coincide con el recibo del candidato de diciembre. npm se resolvió de nuevo y su hash es distinto. No se acredita identidad con el candidato histórico ni equivalencia visual píxel a píxel.
