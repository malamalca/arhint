import * as THREE from 'three';
import {OrbitControls} from 'three/addons/controls/OrbitControls.js';
import {IfcAPI} from 'web-ifc';
import {geometry, unpack} from './geometry.mjs';

const root = document.querySelector('.ifc-reader');
const get = selector => root.querySelector(selector);
const notice = get('[role=status]');
const status = text => {
    notice.hidden = !text;
    notice.textContent = text;
};

async function start() {
    status(root.dataset.loading);
    const api = new IfcAPI();
    const canvas = get('canvas');
    const renderer = new THREE.WebGLRenderer({canvas, antialias: true});
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    const scene = new THREE.Scene();
    scene.background = new THREE.Color(0xe9eff5);
    scene.add(new THREE.HemisphereLight(0xffffff, 0xbfcbd9, 1.9));
    const sun = new THREE.DirectionalLight(0xfffcf4, 2.1);
    sun.position.set(6, 12, 4);
    scene.add(sun);
    const camera = new THREE.PerspectiveCamera(42, 1, 0.01, 100000);
    const controls = new OrbitControls(camera, canvas);
    const draw = () => renderer.render(scene, camera);
    controls.addEventListener('change', draw);
    const resize = () => {
        const w = canvas.clientWidth, h = canvas.clientHeight;
        if (!w || !h) return;
        renderer.setSize(w, h, false);
        camera.aspect = w / h;
        camera.updateProjectionMatrix();
        draw();
    };
    new ResizeObserver(resize).observe(canvas);
    resize();
    const layers = new Map();
    const origin = new THREE.Vector3();
    const axis = get('[data-axis]'), cut = get('[data-cut]');
    const box = new THREE.Box3();
    function section() {
        cut.disabled = !axis.value;
        renderer.clippingPlanes = [];
        if (axis.value && !box.isEmpty()) {
            const dir = {X:[1,0,0], Y:[0,0,-1], Z:[0,1,0]}[axis.value];
            const normal = new THREE.Vector3(...dir);
            const center = box.getCenter(new THREE.Vector3());
            const extent = Math.abs(box.getSize(new THREE.Vector3()).dot(normal));
            const offset = center.dot(normal) + extent * (cut.valueAsNumber / 100 - 0.5);
            renderer.clippingPlanes = [new THREE.Plane(normal.negate(), offset)];
        }
        draw();
    }
    function fit() {
        box.makeEmpty();
        for (const layer of layers.values()) if (layer.visible) box.expandByObject(layer);
        if (!box.isEmpty()) {
            const radius = Math.max(0.1, box.getSize(new THREE.Vector3()).length() / 2);
            const half = THREE.MathUtils.degToRad(camera.fov / 2);
            const distance = radius * 1.08 / Math.sin(Math.atan(Math.tan(half) * Math.min(camera.aspect, 1)));
            camera.near = radius / 10000;
            camera.far = distance * 100;
            camera.updateProjectionMatrix();
            controls.target.copy(box.getCenter(new THREE.Vector3()));
            camera.position.set(1, 0.78, 1.35).normalize().multiplyScalar(distance).add(controls.target);
            controls.update();
        }
        section();
    }
    axis.onchange = section;
    cut.oninput = section;
    get('[data-fit]').onclick = fit;
    const toggles = [...root.querySelectorAll('[data-src]')];
    for (const toggle of toggles) toggle.disabled = true;
    await api.Init(name => new URL(name.split('/').pop(), import.meta.url).href, true);
    const props = get('[data-properties]');
    const hint = props.textContent;
    let selected = [], token = 0;
    const highlight = new THREE.MeshLambertMaterial({color:0x168eed, side:THREE.DoubleSide});
    function clear() {
        token++;
        for (const [part, material] of selected) part.material = material;
        selected = [];
        props.textContent = hint;
    }
    async function toggleLayer(toggle) {
        clear();
        if (layers.has(toggle)) {
            layers.get(toggle).visible = toggle.checked;
            fit();
            return;
        }
        status(root.dataset.loading);
        for (const item of toggles) item.disabled = true;
        let id = -1;
        try {
            const response = await fetch(toggle.dataset.src, {
                mode:'same-origin', cache:'no-store', redirect:'error', headers:{'X-CDE-Preview':'ifc'},
            });
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/octet-stream')) {
                throw Error('Download failed');
            }
            let bytes = new Uint8Array(await response.arrayBuffer());
            if (toggle.dataset.zip === '1') bytes = unpack(bytes);
            // Keep each model in the same project coordinate system. Rebase all of them together.
            id = api.OpenModel(bytes, {COORDINATE_TO_ORIGIN:false});
            if (id < 0) throw Error('Invalid IFC');
            const layer = geometry(api, id);
            layer.name = toggle.dataset.name;
            if (!layers.size) new THREE.Box3().setFromObject(layer).getCenter(origin);
            layer.position.copy(origin).negate();
            layer.updateMatrixWorld(true);
            layers.set(toggle, layer);
            scene.add(layer);
            fit();
            status('');
        } catch {
            if (id >= 0) api.CloseModel(id);
            toggle.checked = false;
            status(root.dataset.failed);
        } finally {
            for (const item of toggles) item.disabled = false;
        }
    }
    function property(key, value) {
        if (value === undefined || value === null || typeof value === 'object') return;
        const row = document.createElement('div');
        row.textContent = key + ' · ' + value;
        props.append(row);
    }
    const ray = new THREE.Raycaster();
    let down;
    canvas.addEventListener('pointerdown', e => { down = [e.clientX,e.clientY]; });
    canvas.addEventListener('click', async e => {
        if (!down || Math.hypot(e.clientX-down[0], e.clientY-down[1]) > 5) return;
        clear();
        const rect = canvas.getBoundingClientRect();
        ray.setFromCamera(new THREE.Vector2((e.clientX-rect.left)/rect.width*2-1, 1-(e.clientY-rect.top)/rect.height*2), camera);
        const hit = ray.intersectObjects([...layers.values()].filter(g => g.visible), true)
            .find(h => renderer.clippingPlanes.every(p => p.distanceToPoint(h.point) >= 0));
        if (!hit) { draw(); return; }
        const {id, express} = hit.object.userData;
        const model = hit.object.parent;
        for (const part of model.children) {
            if (part.userData.express !== express) continue;
            selected.push([part,part.material]);
            part.material = highlight;
        }
        draw();
        props.textContent = model.name;
        const item = api.GetLine(id, express);
        property('IFC', api.GetNameFromTypeCode(item.type));
        for (const key of ['GlobalId','Name','Description','ObjectType','Tag']) property(key,item[key]?.value);
        const current = token;
        try {
            const sets = await api.properties.getPropertySets(id,express,true);
            if (token !== current) return;
            for (const set of sets) {
                for (const prop of set.HasProperties || []) property(prop.Name?.value,prop.NominalValue?.value);
            }
        } catch { /* The basic IFC attributes remain available. */ }
    });
    for (const toggle of toggles) toggle.onchange = () => toggleLayer(toggle);
    await toggleLayer(toggles[0]);
}
start().catch(() => status(root.dataset.failed));
