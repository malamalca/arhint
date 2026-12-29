import {BufferGeometry, Float32BufferAttribute, Triangle, Vector3} from 'three';

const threshold = Math.cos(25 * Math.PI / 180);
const key = v => [v.x, v.y, v.z].map(n => Math.round(n * 10000)).join(',');

// IFC exporters may split one side of a diagonal into several collinear edges.
// Compare the unmatched spans between successive endpoints, keeping open boundaries and folds.
function boundaries(edges, emit) {
    const lines = new Map();
    const direction = new Vector3(), origin = new Vector3();
    for (const edge of edges) {
        const {a, b} = edge;
        direction.subVectors(b, a).normalize();
        if ([direction.x, direction.y, direction.z].find(n => Math.abs(n) > 1e-5) < 0) direction.negate();
        origin.copy(a).addScaledVector(direction, -a.dot(direction));
        const line = key(direction) + ':' + key(origin);
        if (!lines.has(line)) lines.set(line, []);
        const events = lines.get(line);
        for (const point of [a, b]) events.push({point, t: point.dot(direction), edge});
    }
    for (const events of lines.values()) {
        if (events.length === 2) {
            emit(events[0].point, events[1].point);
            continue;
        }
        events.sort((a, b) => a.t - b.t);
        const active = new Set();
        let last;
        for (const event of events) {
            if (active.size && event.t - last.t > 1e-5) {
                const first = active.values().next().value;
                if (active.size === 1 || [...active].some(e => Math.abs(e.normal.dot(first.normal)) < threshold)) {
                    emit(last.point, event.point);
                }
            }
            if (!active.delete(event.edge)) active.add(event.edge);
            last = event;
        }
    }
}

// IFC meshes may use millimetres locally. Weld only the outline copy, within
// 0.01 mm in world space, including vertices on opposite sides of a cell boundary.
function weld(position, tolerance) {
    const cells = new Map(), ids = [];
    const cell = 2 * tolerance;
    let count = 0;
    for (let i = 0; i < position.count; i++) {
        const point = new Vector3().fromBufferAttribute(position, i);
        const x = point.x / cell, y = point.y / cell, z = point.z / cell;
        const hash = [Math.round(x), Math.round(y), Math.round(z)].join(',');
        let bucket = cells.get(hash);
        const close = v => v.point.distanceToSquared(point) <= tolerance * tolerance;
        let vertex = bucket?.find(close);
        if (!vertex) {
            search: for (const a of [Math.floor(x), Math.ceil(x)]) {
                for (const b of [Math.floor(y), Math.ceil(y)]) {
                    for (const c of [Math.floor(z), Math.ceil(z)]) {
                        vertex = cells.get(a + ',' + b + ',' + c)?.find(close);
                        if (vertex) break search;
                    }
                }
            }
        }
        if (!vertex) {
            vertex = {point, id: count++};
            if (!bucket) cells.set(hash, bucket = []);
            bucket.push(vertex);
        }
        ids.push(vertex);
    }
    return ids;
}

export function featureEdges(geometry, scale = 1) {
    const {index, attributes: {position}} = geometry;
    const count = index ? index.count : position.count;
    const ids = weld(position, 1e-5 / (scale || 1));
    const edges = new Map(), vertices = [];
    const emit = (a, b) => vertices.push(a.x, a.y, a.z, b.x, b.y, b.z);
    // Match by position and ignore winding. Some coplanar faces have opposite normals.
    for (let i = 0; i < count; i += 3) {
        const corners = [0, 1, 2].map(j => ids[index ? index.getX(i + j) : i + j]);
        const normal = Triangle.getNormal(corners[0].point, corners[1].point, corners[2].point, new Vector3());
        if (!normal.lengthSq()) continue;
        for (let j = 0; j < 3; j++) {
            const a = corners[j], b = corners[(j + 1) % 3];
            const hash = Math.min(a.id, b.id) * ids.length + Math.max(a.id, b.id);
            const existing = edges.get(hash);
            if (existing) {
                existing.shared = true;
                if (Math.abs(existing.normal.dot(normal)) < threshold) existing.fold = true;
            } else {
                edges.set(hash, {a: a.point, b: b.point, normal});
            }
        }
    }
    const unmatched = [];
    for (const edge of edges.values()) {
        if (edge.fold) emit(edge.a, edge.b);
        else if (!edge.shared) unmatched.push(edge);
    }
    boundaries(unmatched, emit);
    return new BufferGeometry().setAttribute('position', new Float32BufferAttribute(vertices, 3));
}
