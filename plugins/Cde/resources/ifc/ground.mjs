import {Box3, Matrix3, Raycaster, Triangle, Vector3} from 'three';

const eye = 1.65;
const stepLimit = 0.40 + 0.0001; // Allow for rounding in IFC vertex coordinates.
const down = new Vector3(0, -1, 0);

export function walkable(hit) {
    const matrix = new Matrix3().getNormalMatrix(hit.object.matrixWorld);
    return Math.abs(hit.face.normal.clone().applyNormalMatrix(matrix).y) > 0.7;
}

// Model placements are static. Only raycast nearby meshes, never their edge overlays.
export function createGround(models, zero, clippingPlanes) {
    const objects = [], openings = [];
    for (const model of models) {
        const frames = new Map();
        for (const mesh of model.children) {
            const geometry = mesh.geometry;
            if (!geometry.boundingBox) geometry.computeBoundingBox();
            const box = geometry.boundingBox.clone().applyMatrix4(mesh.matrixWorld);
            if (mesh.userData.passable) {
                const id = mesh.userData.express;
                if (!frames.has(id)) frames.set(id, new Box3());
                frames.get(id).union(box);
            } else {
                objects.push({mesh, box});
            }
        }
        // Include the wall reveal on both sides of a thin window frame.
        for (const frame of frames.values()) openings.push(frame.expandByVector(new Vector3(0.5, 0, 0.5)));
    }
    const ray = new Raycaster();
    const center = new Vector3(Infinity, 0, Infinity);
    const region = new Box3(), body = new Box3();
    let nearby = [], triangles = [], nearbyOpenings = [], sills = [];
    function refresh(start) {
        if (Math.abs(start.x - center.x) <= 1 && Math.abs(start.z - center.z) <= 1) return;
        center.copy(start);
        region.min.set(start.x - 1.3, -Infinity, start.z - 1.3);
        region.max.set(start.x + 1.3, Infinity, start.z + 1.3);
        const candidates = objects.filter(({box}) => box.intersectsBox(region));
        nearby = candidates.map(item => item.mesh);
        nearbyOpenings = openings.filter(box => box.intersectsBox(region));
        // Test actual triangles so a wall's bounding box does not close its doorways.
        triangles = [];
        sills = [];
        const triangle = new Triangle(), bounds = new Box3();
        for (const {mesh, box} of candidates) {
            const {index, attributes: {position}} = mesh.geometry;
            const count = index ? index.count : position.count;
            for (let i = 0; i < count; i += 3) {
                if (index) {
                    triangle.setFromAttributeAndIndices(position, index.getX(i), index.getX(i+1), index.getX(i+2));
                } else {
                    triangle.setFromAttributeAndIndices(position, i, i+1, i+2);
                }
                triangle.a.applyMatrix4(mesh.matrixWorld);
                triangle.b.applyMatrix4(mesh.matrixWorld);
                triangle.c.applyMatrix4(mesh.matrixWorld);
                bounds.makeEmpty().expandByPoint(triangle.a).expandByPoint(triangle.b).expandByPoint(triangle.c);
                if (!region.intersectsBox(bounds)) continue;
                const face = triangle.clone();
                triangles.push(face);
                // Some exports contain only a cut-out in a wall (or proxy), without an IfcWindow.
                // A sill is a horizontal ledge partway up the wall, not its top or a stair tread.
                if (mesh.userData.wall && bounds.max.y - bounds.min.y < 0.001 &&
                    bounds.min.y > box.min.y + stepLimit && bounds.max.y < box.max.y - 0.4) {
                    sills.push({face, top: box.max.y});
                }
            }
        }
    }

    function floorAt(start) {
        refresh(start);
        ray.set(start, down);
        const planes = clippingPlanes();
        return ray.intersectObjects(nearby, false).find(hit =>
            walkable(hit) && planes.every(plane => plane.distanceToPoint(hit.point) >= 0),
        )?.point.y ?? zero;
    }

    function setBody(point, bottom, top) {
        const radius = 0.14;
        body.min.set(point.x - radius, bottom, point.z - radius);
        body.max.set(point.x + radius, top, point.z + radius);
    }

    function blocked(point, bottom, top) {
        refresh(point);
        setBody(point, bottom, top);
        return triangles.some(triangle => body.intersectsTriangle(triangle));
    }

    function inOpening(point) {
        if (nearbyOpenings.some(box => box.containsPoint(point))) return true;
        setBody(point, point.y - eye + stepLimit, point.y - 0.1);
        return sills.some(({face, top}) => top > point.y && body.intersectsTriangle(face));
    }

    let floor;
    function land(position, height = floorAt(position)) {
        floor = height;
        position.y = floor + eye;
    }

    function follow(position, destination) {
        // Sweep the camera itself during a manual lift, without stretching the body down to ground level.
        let y = Math.max(floor + 0.5, destination.y);
        if (y !== position.y && blocked(position, Math.min(y, position.y) - 0.1, Math.max(y, position.y) + 0.1)) {
            y = position.y;
        }
        const direction = destination.clone().sub(position).setY(0);
        const distance = direction.length();
        direction.normalize();
        // A fast frame must not skip risers or thin walls.
        const steps = Math.ceil(distance / 0.09);
        const start = new Vector3();
        function advance(dx, dz) {
            start.set(position.x + dx, y, position.z + dz);
            refresh(start);
            const raised = y - floor > eye + stepLimit;
            const opening = inOpening(start);
            if (opening || raised) {
                // Cross a sill at the current eye level. Jambs, lintels and solid walls still block the view.
                if (blocked(start, y - 0.1, y + 0.1)) return false;
                if (!opening) {
                    const next = floorAt(start);
                    if (Math.abs(y - next - eye) <= stepLimit) floor = next;
                }
            } else {
                const next = floorAt(start);
                const rise = next - floor;
                if (rise > stepLimit || blocked(start, next + stepLimit, y + rise + 0.1)) return false;
                y += rise;
                floor = next;
            }
            position.x = start.x;
            position.z = start.z;
            return true;
        }
        for (let i = 0; i < steps; i++) {
            const stride = distance / steps;
            const dx = direction.x * stride, dz = direction.z * stride;
            if (advance(dx, dz)) continue;
            // Slide along a wall instead of stopping all diagonal movement.
            if (dx && dz && (advance(dx, 0) || advance(0, dz))) continue;
            break;
        }
        position.y = y;
    }
    return {land, follow};
}
