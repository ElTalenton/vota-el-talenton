# Vota El Talentón · relevo técnico privado

Reconstrucción independiente del árbol `a9c5b1d1cf4fcecc305ed0d8a6c5a492f999819b`. La revisión es distinta del candidato histórico `d20f276375845bc9a3c7601ee101f88b44d56d2a`, que no se recuperó en este equipo. Tampoco es un snapshot de producción: no contiene historial previo, cuentas, votos, verificaciones, claves, bases ni configuración privada. Los integrantes se sustituyeron por 32 alias; las marcas, piezas gráficas y textos públicos se mantienen.

## Demostración local

En un checkout limpio usa PHP 8.5 con PDO SQLite, Composer 2, Node 22 y npm. No copies archivos `.env` ni credenciales de otro entorno.

```sh
composer install --prefer-dist --no-interaction --no-scripts
npm ci --ignore-scripts
npm run build
sh scripts/demo.sh
```

Abre <http://127.0.0.1:4191/>. La portada muestra nueve candidaturas y una distribución ficticia; `/votar` queda cerrado y la portada no ofrece inscripciones en el modo demo. La señal de demostración no es un resultado oficial. El servidor escucha solo en loopback. Para preparar únicamente la base y los assets, usa `sh scripts/demo.sh --prepare-only`.

Cada arranque usa una base SQLite desechable y claves efímeras, aisladas en un subdirectorio ignorado de `.demo/`. Los dos transportes de correo quedan en memoria y la cola no usa servicios externos. La demo no configura ni valida ningún proveedor; los enlaces y contenidos externos de las fichas pueden salir de localhost al abrirlos. No ejecutes `composer setup`, semillas ni migraciones de esta copia contra una instalación en servicio.

## Comprobaciones

```sh
composer validate --strict
composer check-platform-reqs
composer audit --locked
npm audit
php vendor/bin/pint --test
sh scripts/test-local.sh --fail-on-warning --fail-on-deprecation
# Con la demo activa en otra terminal:
node scripts/smoke-local.js
```

El lanzador de pruebas aísla SQLite en memoria e ignora las variables heredadas. No valida PostgreSQL, concurrencia real, carga, entregas OTP o correo, restauración ni paridad con producción.

## Material y permisos

La [lista de 43 recursos gráficos](docs/inventario-activos.csv) identifica objetos del original y su huella. No hay constancia aquí de que el titular pueda redistribuir al receptor todas las marcas, fotografías, carteles o datos visibles en las imágenes. Restringe el acceso al propietario; antes de compartir con terceros, documenta permisos y retira o sustituye lo que no quede cubierto.

Conservar los avisos de [Poppins](LICENSES/Poppins-OFL-1.1.txt), [Rubik](LICENSES/Rubik-OFL-1.1.txt) e [Instrument Sans](LICENSES/Instrument-Sans-OFL-1.1.txt), SIL OFL 1.1. La metadata MIT heredada del starter kit Laravel no concede por sí misma permiso sobre el producto completo, su contenido o activos de El Talentón.

## Operación

El archivo de producción usa `VOTA_ARCHIVE_CLOSED=true` (valor predeterminado con `APP_ENV=production`). Muestra «Inscripción cerrada», retira los campos y enlaces de reserva, y rechaza el alta también en el servidor, incluso si se intenta enviar un formulario abierto antes del cierre. Mantener el cierre en el archivo público; las pruebas locales dejan esta opción desactivada salvo en los recorridos específicos de archivo.

Consulta la [guía del archivo de producción en Coolify](docs/archivo-produccion.md) y su [Compose de referencia](deploy/compose.archivo.yml). Las [notas de operación del origen](docs/operacion.md) conservan los antecedentes de OVH. Esta copia local no sustituye un backup recuperable ni autoriza publicar, mover producción o reabrir la votación.
