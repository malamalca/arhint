import {build} from 'esbuild';
import {copyFile, mkdir} from 'node:fs/promises';
const out = 'plugins/Cde/webroot/js/ifc';
await mkdir(out, {recursive: true});
await build({
    entryPoints: ['plugins/Cde/resources/ifc/viewer.mjs'],
    outfile: out + '/viewer.js',
    bundle: true, minify: true, platform: 'browser', format: 'esm', target: 'es2022',
});
await copyFile('node_modules/web-ifc/web-ifc.wasm', out + '/web-ifc.wasm');
for (const name of ['web-ifc','three','fflate']) {
    await copyFile('node_modules/' + name + (name === 'web-ifc' ? '/LICENSE.md' : '/LICENSE'), out + '/' + name + '.txt');
}
