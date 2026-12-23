<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Tu código para votar</title>
</head>
<body>
    @if ($isBeta)
        <p><strong>ENTORNO BETA · LOS VOTOS NO TIENEN VALIDEZ</strong></p>
    @endif
    <p>Tu código de verificación para votar en El Talentón 2026 es:</p>
    <p><strong>{{ $code }}</strong></p>
    <p>Caduca en {{ $expiresInMinutes }} minutos.</p>
    <p>Si no has solicitado este código, ignora este mensaje.</p>
</body>
</html>
