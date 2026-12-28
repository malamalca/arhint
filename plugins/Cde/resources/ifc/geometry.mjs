import {unzipSync} from 'fflate';
import * as THREE from 'three';

// Never unpack an archive to disk. Select a single IFC, with a bound on the output allocation.
export function unpack(bytes) {
    let count = 0;
    const entries = unzipSync(bytes, {filter: entry => {
        if (!/\.ifc$/i.test(entry.name)) return false;
        if (++count > 1 || entry.originalSize > 256 * 1024 * 1024) throw Error('Invalid IFCZIP');
        return true;
    }});
    if (count !== 1) throw Error('Missing IFC');
    return Object.values(entries)[0];
}

export function geometry(api, id) {
    const group = new THREE.Group();
    const geometries = new Map(), materials = new Map();
    api.StreamAllMeshes(id, flat => {
        for (let i = 0; i < flat.geometries.size(); i++) {
            const shape = flat.geometries.get(i);
            let geo = geometries.get(shape.geometryExpressID);
            if (!geo) {
                const raw = api.GetGeometry(id, shape.geometryExpressID);
                try {
                    const vertices = api.GetVertexArray(raw.GetVertexData(), raw.GetVertexDataSize()).slice();
                    const faces = api.GetIndexArray(raw.GetIndexData(), raw.GetIndexDataSize()).slice();
                    if (!faces.length) continue;
                    const buffer = new THREE.InterleavedBuffer(vertices, 6);
                    geo = new THREE.BufferGeometry();
                    geo.setAttribute('position', new THREE.InterleavedBufferAttribute(buffer, 3, 0));
                    geo.setAttribute('normal', new THREE.InterleavedBufferAttribute(buffer, 3, 3));
                    geo.setIndex(new THREE.BufferAttribute(faces, 1));
                    geometries.set(shape.geometryExpressID, geo);
                } finally {
                    raw.delete();
                }
            }
            const c = shape.color;
            const key = [c.x, c.y, c.z, c.w].join(',');
            if (!materials.has(key)) {
                materials.set(key, new THREE.MeshLambertMaterial({
                    color: new THREE.Color(c.x, c.y, c.z), side: THREE.DoubleSide,
                    opacity: c.w, transparent: c.w < 1, depthWrite: c.w >= 1,
                }));
            }
            const mesh = new THREE.Mesh(geo, materials.get(key));
            mesh.matrixAutoUpdate = false;
            mesh.matrix.fromArray(shape.flatTransformation);
            mesh.userData = {id, express: flat.expressID};
            group.add(mesh);
        }
    });
    if (!group.children.length) throw Error('No geometry');
    // Apply the IFC placement matrices before computing the shared bounds, even for static meshes.
    group.updateMatrixWorld(true);
    return group;
}
