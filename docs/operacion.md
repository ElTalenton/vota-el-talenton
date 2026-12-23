# Operación y corte · no ejecutar sobre producción sin aceptación

Esta página conserva los antecedentes de la infraestructura OVH y las condiciones de una migración completa. Para el archivo desplegado en Hostinger, sigue la [guía de producción en Coolify](archivo-produccion.md): no se instalaron worker, scheduler ni SMTP, y no deben añadirse siguiendo el procedimiento histórico.

El `Dockerfile` ofrece objetivos `php-fpm` y `nginx` (PHP 8.5 y Node 22 de compilación). Nginx sirve las nueve imágenes versionadas desde `public/storage` dentro de su imagen; no montar encima un volumen vacío o de otra versión. Los dos contenedores deben construirse desde la misma revisión. Fija las imágenes base y finales por digest antes de la aceptación operativa y vuelve a escanearlas.

`docker-compose.prod.yml` es la referencia recuperada del origen para preparar el manifiesto del destino. Conserva rutas, alias de servicios, redes externas, etiquetas y redirección propias de OVH. **No se debe lanzar directamente en otro VPS ni en uno existente.** El antiguo script de despliegue gradual no forma parte del relevo. Elige un nombre de proyecto exclusivo por entorno y monta únicamente las rutas aprobadas. Mantén PHP-FPM, PostgreSQL y el backend fuera del acceso público; limita el tráfico directo a Nginx al proxy autorizado. No uses una etiqueta `latest` para promover el release.

En el archivo público fija `VOTA_ARCHIVE_CLOSED=true`; es el valor por defecto con `APP_ENV=production`. La interfaz muestra «Inscripción cerrada» y no incluye campos ni enlaces de reserva. El cierre se aplica también al servidor: un formulario antiguo no puede guardar datos ni encolar una confirmación. Verifica estas condiciones en portada y en la navegación de las demás páginas, además del estado de voto cerrado.

Gates a acreditar por la persona operadora:

1. Verificar configuración vigente y revisión activa. Segregar red, roles PostgreSQL y credenciales. Mantener `APP_DEBUG=false`, URL HTTPS, política de proxy y variables operativas fuera de Git. Para una migración real, conservar las claves de cifrado e identidad que correspondan por un canal de custodia seguro; regenerarlas sin plan puede invalidar datos, verificaciones y sesiones. Resolver el titular y el alcance de datos antes de moverlos.
2. Ensayar en un entorno privado con PostgreSQL, prueba de concurrencia, recursos y recuperación. Si corresponde una copia real, usar una copia aprobada, verificar consistencia, preservar el estado y comprobar un restore aislado. No sembrar alias ni resultados ficticios en datos reales. Migraciones solo como operación manual, sobre destino explícito, tras revisar compatibilidad y mecanismo de vuelta atrás.
3. Confirmar proveedor de correo, remitente, configuración de verificación y colas. Brevo SMTP es antecedente, no prueba de configuración actual. Aislar el correo del entorno de ensayo. Verificar worker de `verification-mail,default` y scheduler, además de retención y alertas. Acreditar permisos y exportaciones administrativas con usuarios ficticios.
4. Verificar por HTTPS la portada, `/votar` cerrado, fichas, nueve imágenes y tres páginas legales, así como login, backups y los límites de acceso externos. Confirmar con el titular que el estado de voto y los resultados publicados se preservan exactamente. Acordar autoridad de apertura, ventana de corte y reversión del release anterior.

No usar `scripts/demo.sh` ni `scripts/prepare-demo.php` para producción.
