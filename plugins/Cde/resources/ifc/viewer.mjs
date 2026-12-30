import * as THREE from 'three';
import {OrbitControls} from 'three/addons/controls/OrbitControls.js';
import {IfcAPI} from 'web-ifc';
import {geometry, unpack} from './geometry.mjs';
import {createDisplay, sectionPlane} from './display.mjs';
import {createWalk} from './walk.mjs';
import {createGround, walkable} from './ground.mjs';
import {createMeasurements} from './measurements.mjs';
import {toIfc, fromIfc, cutPercent, projectPin} from './annotations.mjs';

const root = document.querySelector('.ifc-reader');
const get = selector => root.querySelector(selector);
const notice = get('[role=status]');
const status = text => {
    notice.hidden = !text;
    notice.textContent = text;
};

// Capture only the first fitted frame, before interaction or additional layers.
function capture(canvas, ticket) {
    const form = root.querySelector('[data-capture]');
    if (!ticket || !form || !canvas.width || !canvas.height) return;
    const scale = Math.min(1, 480 / Math.max(canvas.width, canvas.height));
    const still = document.createElement('canvas');
    still.width = Math.max(1, Math.round(canvas.width * scale));
    still.height = Math.max(1, Math.round(canvas.height * scale));
    const context = still.getContext('2d');
    context.imageSmoothingQuality = 'high';
    context.drawImage(canvas, 0, 0, still.width, still.height);
    still.toBlob(blob => {
        if (!blob) return;
        const data = new FormData(form);
        data.set('ticket', ticket);
        data.set('image', blob, 'thumbnail.png');
        fetch(form.action, {method: 'POST', mode: 'same-origin', redirect: 'error', body: data})
            .catch(() => {}); // A later preview can retry without interrupting the viewer.
    });
}

async function start() {
    status(root.dataset.loading);
    const api = new IfcAPI();
    const canvas = get('canvas');
    const renderer = new THREE.WebGLRenderer({canvas, antialias: true});
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    const scene = new THREE.Scene();
    scene.background = new THREE.Color(0xe9eff5);
    scene.add(new THREE.HemisphereLight(0xffffff, 0xdde2ea, 1.55));
    const sun = new THREE.DirectionalLight(0xfffcf4, 1.95);
    sun.position.set(8, 10, 3);
    scene.add(sun);
    const defaultFov = 42;
    const camera = new THREE.PerspectiveCamera(defaultFov, 1, 0.01, 100000);
    const controls = new OrbitControls(camera, canvas);
    const draw = () => {
        renderer.render(scene, camera);
        measurements.redraw();
        canvas.reviewNotes?.redraw();
    };
    const layers = new Map();
    const origin = new THREE.Vector3();
    const visibleModels = () => [...layers.values()].map(layer => layer.model).filter(model => model.visible);
    const ray = new THREE.Raycaster();
    function pick(x, y, skipOpenings = false) {
        camera.updateMatrixWorld();
        ray.setFromCamera(new THREE.Vector2(x, y), camera);
        return ray.intersectObjects(visibleModels(), true)
            .find(h => h.distance >= camera.near && (!skipOpenings || !h.object.userData.passable) &&
                renderer.clippingPlanes.every(p => p.distanceToPoint(h.point) >= 0));
    }
    function orbitTarget() {
        const hit = pick(0, 0);
        return hit?.point ?? ray.ray.at(3, new THREE.Vector3());
    }
    const walk = createWalk(root, camera, controls, draw,
        () => createGround(visibleModels(), -origin.y, () => renderer.clippingPlanes), orbitTarget,
        () => { canvas.reviewNotes?.cancel(); measurements.stop(); });
    const measurements = createMeasurements(root, camera, controls, walk, visibleModels, () => renderer.clippingPlanes);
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
    const axes = get('.ifc-axes'), cut = get('[data-cut]'), flip = get('[data-flip]');
    const edges = get('[data-edges]'), transparent = get('[data-transparent]');
    function displayOptions() {
        return {edges: edges.checked, transparent: transparent.checked};
    }
    function updateDisplay() {
        const options = displayOptions();
        for (const {model, display} of layers.values()) if (model.visible) display(options);
        draw();
    }
    edges.onchange = transparent.onchange = updateDisplay;
    const box = new THREE.Box3();
    function section() {
        const axis = axes.querySelector(':checked').value;
        cut.disabled = flip.disabled = !axis;
        get('output[for="ifc-cut"]').value = cut.value + '%';
        renderer.clippingPlanes = axis && !box.isEmpty()
            ? [sectionPlane(box, axis, cut.valueAsNumber, flip.checked)] : [];
        draw();
    }
    function fit() {
        walk.stop();
        resize();
        box.makeEmpty();
        for (const {model} of layers.values()) if (model.visible) box.expandByObject(model);
        get('[data-walk]').disabled = box.isEmpty();
        if (!box.isEmpty()) {
            camera.fov = defaultFov;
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
    axes.onchange = flip.onchange = section;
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
        canvas.reviewNotes?.cancel();
        clear();
        if (layers.has(toggle)) {
            const {model, display} = layers.get(toggle);
            model.visible = toggle.checked;
            if (model.visible) display(displayOptions());
            measurements.layersChanged();
            fit();
            return;
        }
        status(root.dataset.loading);
        for (const item of toggles) item.disabled = true;
        let id = -1;
        try {
            const headers = {'X-CDE-Preview':'ifc'};
            if (toggle === toggles[0]) headers['X-CDE-Capture'] = '1';
            const response = await fetch(toggle.dataset.src, {
                mode:'same-origin', cache:'no-store', redirect:'error', headers,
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
            const display = createDisplay(layer);
            display(displayOptions());
            layers.set(toggle, {model: layer, display});
            scene.add(layer);
            measurements.layersChanged();
            fit();
            if (toggle === toggles[0]) {
                canvas.reviewNotes?.ready({
                    prepare: isolateRevision,
                    show: showAnnotation,
                    project: anchor => layer.visible && projectPin(anchor, camera, origin, renderer.clippingPlanes),
                });
                try {
                    capture(canvas, response.headers.get('X-CDE-Capture'));
                } catch { /* Still generation is optional. */ }
                const checksum = response.headers.get('X-CDE-Checksum');
                const copy = checksum && toggles.find(item => item.dataset.checksum === checksum);
                if (copy) {
                    // Identical bytes do not turn a working file into a protected revision.
                    const label = copy.closest('label');
                    const match = label.querySelector('.ifc-match');
                    if (match) {
                        match.hidden = false;
                        toggle.closest('label').after(match);
                    }
                    label.remove();
                    toggles.splice(toggles.indexOf(copy), 1);
                }
            }
            status('');
        } catch {
            if (id >= 0) api.CloseModel(id);
            toggle.checked = false;
            status(root.dataset.failed);
        } finally {
            for (const item of toggles) item.disabled = false;
        }
    }
    // Coordination overlays may belong to other disciplines. Never include them in a review snapshot.
    function isolateRevision() {
        walk.stop();
        measurements.stop();
        clear();
        const primary = layers.get(toggles[0]);
        if (!primary.model.visible || visibleModels().length !== 1) {
            for (const [toggle, {model}] of layers) model.visible = toggle.checked = toggle === toggles[0];
            primary.display(displayOptions());
            measurements.layersChanged();
            fit();
        }
        draw();
    }
    function showAnnotation(anchor) {
        isolateRevision();
        axes.querySelector('input[value="' + (anchor.axis || '') + '"]').checked = true;
        if (anchor.axis) {
            cut.value = cutPercent(anchor, box, origin);
            flip.checked = anchor.flip;
        }
        camera.position.copy(fromIfc(anchor.eye, origin));
        camera.fov = anchor.fov;
        camera.updateProjectionMatrix();
        controls.target.copy(fromIfc(anchor.point, origin));
        controls.update();
        section();
    }
    for (const button of root.querySelectorAll('[data-measure], [data-orbit]')) {
        button.addEventListener('click', () => canvas.reviewNotes?.cancel());
    }
    function property(key, value) {
        if (value === undefined || value === null || typeof value === 'object') return;
        const row = document.createElement('div');
        row.textContent = key + ' · ' + value;
        props.append(row);
    }
    let down;
    canvas.addEventListener('pointerdown', e => { down = [e.clientX,e.clientY]; });
    canvas.addEventListener('click', async e => {
        if (!down || Math.hypot(e.clientX-down[0], e.clientY-down[1]) > 5) return;
        if (measurements.active) return measurements.click(e);
        // Clearing a long properties list can scroll the page and move the canvas.
        // Pick against the rectangle that was under the pointer before any DOM changes.
        const rect = canvas.getBoundingClientRect();
        const hit = pick((e.clientX-rect.left)/rect.width*2-1, 1-(e.clientY-rect.top)/rect.height*2, walk.active);
        if (!walk.active) clear();
        if (!hit) { draw(); return; }
        if (walk.active) {
            // Ignore walls and ceilings instead of placing the camera inside them.
            if (walkable(hit) && ray.ray.direction.y < 0) walk.place(hit.point);
            return;
        }
        const {id, express} = hit.object.userData;
        const model = hit.object.parent;
        if (canvas.reviewNotes?.placing) {
            if (model !== layers.get(toggles[0]).model || visibleModels().length !== 1) return;
            const anchor = {
                point: toIfc(hit.point, origin), eye: toIfc(camera.position, origin),
                fov: camera.fov, aspect: camera.aspect,
            };
            const guid = api.GetLine(id, express)?.GlobalId?.value;
            if (/^[A-Za-z0-9_$]{22}$/.test(guid)) anchor.guid = guid;
            const plane = renderer.clippingPlanes[0];
            if (plane) {
                anchor.axis = axes.querySelector(':checked').value;
                anchor.flip = flip.checked;
                anchor.cut = toIfc(plane.coplanarPoint(new THREE.Vector3()), origin)['XYZ'.indexOf(anchor.axis)];
            }
            draw();
            canvas.reviewNotes.edit(anchor, (e.clientX-rect.left)/rect.width, (e.clientY-rect.top)/rect.height);
            return;
        }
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
