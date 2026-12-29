import {Frustum, Matrix4, Raycaster, Vector2, Vector3} from 'three';
import {outline} from './display.mjs';

// Signed triangle contributions also work for concave outlines. Compute relative to
// the first vertex to retain precision at large project coordinates.
export function polygonArea(points) {
    if (points.length < 3) return null;
    const offsets = points.map(p => p.clone().sub(points[0]));
    const normal = new Vector3(), cross = new Vector3();
    const next = i => offsets[(i + 1) % offsets.length];
    for (let i = 0; i < offsets.length; i++) normal.add(cross.crossVectors(offsets[i], next(i)));
    const area = normal.length() / 2;
    normal.normalize();
    if (area < 1e-8 || offsets.some(p => Math.abs(normal.dot(p)) > 0.001)) return null;

    // Reject crossings, repeated vertices and edges that double back.
    const side = (a, b, p) => {
        const d = cross.crossVectors(b.clone().sub(a), p.clone().sub(a)).dot(normal);
        return Math.abs(d) < 1e-10 ? 0 : Math.sign(d);
    };
    const between = (a, b, p) => p.clone().sub(a).dot(p.clone().sub(b)) <= 0;
    for (let i = 0; i < offsets.length; i++) {
        const a = offsets[i], b = next(i);
        for (let j = 0; j < offsets.length; j++) {
            const c = offsets[j], d = next(j);
            if (c === a || c === b) continue;
            const s = side(a, b, c);
            if (!s && between(a, b, c)) return null;
            if (s * side(a, b, d) < 0 && side(c, d, a) * side(c, d, b) < 0) return null;
        }
    }
    return area;
}

// Placements in the viewer are static. Cull to a small screen-space neighbourhood
// before looking for endpoints and true 3D midpoints, including just outside a silhouette.
export function createPicker(models, camera) {
    const objects = [];
    for (const model of models) {
        for (const mesh of model.children) {
            if (!mesh.geometry.boundingBox) mesh.geometry.computeBoundingBox();
            objects.push({mesh, box: mesh.geometry.boundingBox.clone().applyMatrix4(mesh.matrixWorld)});
        }
    }
    const ray = new Raycaster();
    return (x, y, width, height, planes, radius = 10) => {
        camera.updateMatrixWorld();
        const cursor = new Vector2(x * 2 / width - 1, 1 - y * 2 / height);
        const scale = 2 * radius;
        const crop = new Matrix4().makeScale(width / scale, height / scale, 1)
            .multiply(new Matrix4().makeTranslation(-cursor.x, -cursor.y, 0))
            .multiply(camera.projectionMatrix).multiply(camera.matrixWorldInverse);
        const region = new Frustum().setFromProjectionMatrix(crop);
        const nearby = objects.filter(o => region.intersectsBox(o.box)).map(o => o.mesh);
        const visible = point => planes.every(p => p.distanceToPoint(point) >= 0);
        const screen = new Vector3();
        function surface(ndc) {
            ray.setFromCamera(ndc, camera);
            return ray.intersectObjects(nearby, false).find(hit =>
                visible(hit.point) && Math.abs(screen.copy(hit.point).project(camera).z) <= 1);
        }
        // Shared corners appear on multiple edges. Only raycast the nearest point
        // per screen pixel to bound the number of visibility checks in dense scenes.
        const candidates = new Map();
        function consider(point, snap) {
            screen.copy(point).project(camera);
            const dx = (screen.x - cursor.x) * width / 2, dy = (screen.y - cursor.y) * height / 2;
            const distance = dx * dx + dy * dy;
            if (distance > radius * radius || Math.abs(screen.z) > 1 || !visible(point)) return;
            const pixel = Math.round(dx) + (2 * radius + 1) * Math.round(dy);
            const prior = candidates.get(pixel);
            if (!prior || screen.z < prior.depth || (screen.z === prior.depth && distance < prior.distance)) {
                candidates.set(pixel, {point: point.clone(), snap, distance, depth: screen.z});
            }
        }
        const a = new Vector3(), b = new Vector3();
        for (const mesh of nearby) {
            const position = outline(mesh).attributes.position;
            for (let i = 0; i < position.count; i += 2) {
                a.fromBufferAttribute(position, i).applyMatrix4(mesh.matrixWorld);
                b.fromBufferAttribute(position, i + 1).applyMatrix4(mesh.matrixWorld);
                consider(a, 'vertex');
                consider(b, 'vertex');
                consider(a.lerp(b, 0.5), 'midpoint');
            }
        }
        const sorted = [...candidates.values()].sort((a, b) => a.distance - b.distance || a.depth - b.depth);
        for (const {point, snap} of sorted) {
            // A closer surface on the ray to this exact snap point hides it.
            const hit = surface(point.clone().project(camera));
            if (!hit || hit.distance + 1e-5 >= point.distanceTo(camera.position)) return {point, snap};
        }
        const hit = surface(cursor);
        return hit && {point: hit.point};
    };
}
