import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const root = new URL('../', import.meta.url);
const origin = new URL('http://127.0.0.1:4191/');
const sha256 = (bytes) => createHash('sha256').update(bytes).digest('hex');
const found = new Set();
const get = async (path) => {
    const url = new URL(path, origin);
    assert.equal(url.origin, origin.origin);
    const response = await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(10_000) });
    assert.equal(response.status, 200, path);
    found.add(path);
    return response;
};

const home = await (await get('/')).text();
assert.match(home, /DEMOSTRACIÓN PRIVADA . RESULTADOS FICTICIOS/u);
assert.match(home, /noindex, noarchive, nofollow/u);
assert.doesNotMatch(home, /event-registration-form/u);
for (const percent of [60, 17, 6, 4, 3, 2, 1]) {
    assert.match(home, new RegExp(`\\b${percent},0\\s*%`, 'u'));
}

const projects = [...new Set([...home.matchAll(/href="(\/proyectos\/[a-z\d-]+)"/g)].map((match) => match[1]))];
assert.equal(projects.length, 9);
assert.match(await (await get('/votar')).text(), /Votación cerrada/u);
for (const path of ['/aviso-legal', '/politica-privacidad', '/politica-cookies', ...projects]) {
    await get(path);
}
assert.equal(found.size, 14);

const rows = (await readFile(new URL('docs/inventario-activos.csv', root), 'utf8')).trim().split(/\r?\n/).slice(1);
assert.equal(rows.length, 43);
let photos = 0;
for (const row of rows) {
    const [path, size, hash] = row.split(';');
    assert.match(path, /^(?:public\/|storage\/app\/public\/)[a-zA-Z0-9._/-]+$/u);
    const asset = new URL(path, root);
    assert.ok(fileURLToPath(asset).startsWith(fileURLToPath(root)));
    const bytes = await readFile(asset);
    assert.equal(bytes.length, Number(size), path);
    assert.equal(sha256(bytes), hash, path);
    if (path.startsWith('storage/app/public/')) {
        const urlPath = path.replace('storage/app/public/', '/storage/');
        const served = Buffer.from(await (await get(urlPath)).arrayBuffer());
        assert.equal(sha256(served), hash, path);
        assert.equal(served.toString('ascii', 8, 12), 'WEBP');
        photos += 1;
    }
}
assert.equal(photos, 9);

const admin = await fetch(new URL('/admin', origin), { redirect: 'manual', signal: AbortSignal.timeout(10_000) });
assert.equal(admin.status, 302);
assert.match(admin.headers.get('location'), /\/login$/);
console.log('14 páginas, 43 huellas de activos, 9 imágenes servidas y acceso administrador anónimo redirigido.');
