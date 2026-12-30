import {Vector3} from 'three';

// web-ifc rotates Z-up to Y-up. Undo both that rotation and the viewer's shared rebase.
export function toIfc(point, origin) {
    return [point.x + origin.x, -point.z - origin.z, point.y + origin.y];
}

export function fromIfc([x, y, z], origin) {
    return new Vector3(x, z, -y).sub(origin);
}

export function cutPercent(anchor, box, origin) {
    const index = 'XYZ'.indexOf(anchor.axis);
    const start = toIfc(box.min, origin)[index];
    const end = toIfc(box.max, origin)[index];
    return start === end ? 50 : 100 * (anchor.cut - Math.min(start, end)) / Math.abs(end - start);
}

export function projectPin(anchor, camera, origin, planes) {
    const point = fromIfc(anchor.point, origin);
    if (planes.some(p => p.distanceToPoint(point) < -1e-6)) return null;
    point.project(camera);
    if (Math.max(Math.abs(point.x), Math.abs(point.y), Math.abs(point.z)) > 1) return null;
    return {x: (point.x + 1) / 2, y: (1 - point.y) / 2};
}
