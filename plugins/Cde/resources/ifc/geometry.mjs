import {unzipSync} from 'fflate';
import * as THREE from 'three';
import {IFCDOOR, IFCWINDOW, IFCRELAGGREGATES, IFCRELNESTS, IFCWALL, IFCBUILDINGELEMENTPROXY} from 'web-ifc';

// Keep door/window meshes selectable, but let the walker pass through the entire assembly.
function passableElements(api, id) {
    const passable = new Set(api.GetLineIDsWithType(id, IFCDOOR, true));
    for (const express of api.GetLineIDsWithType(id, IFCWINDOW, true)) passable.add(express);
    if (!passable.size) return passable;
    const children = new Map();
    for (const type of [IFCRELAGGREGATES, IFCRELNESTS]) {
        for (const relation of api.GetLineIDsWithType(id, type)) {
            const line = api.GetLine(id, relation);
            const parent = line?.RelatingObject?.value;
            if (!parent || !line.RelatedObjects) continue;
            if (!children.has(parent)) children.set(parent, []);
            for (const part of line.RelatedObjects) children.get(parent).push(part.value);
        }
    }
    // Set iteration also visits descendants added here, without following a cycle twice.
    for (const express of passable) {
        for (const child of children.get(express) ?? []) passable.add(child);
    }
    return passable;
}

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
    const passable = passableElements(api, id);
    const walls = new Set(api.GetLineIDsWithType(id, IFCWALL, true));
    for (const express of api.GetLineIDsWithType(id, IFCBUILDINGELEMENTPROXY, true)) walls.add(express);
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
                // Decode the exported display colours before Three.js applies lighting in linear space.
                materials.set(key, new THREE.MeshLambertMaterial({
                    color: new THREE.Color().setRGB(c.x, c.y, c.z, THREE.SRGBColorSpace),
                    side: THREE.DoubleSide,
                    opacity: c.w, transparent: c.w < 1, depthWrite: c.w >= 1,
                }));
            }
            const mesh = new THREE.Mesh(geo, materials.get(key));
            mesh.matrixAutoUpdate = false;
            mesh.matrix.fromArray(shape.flatTransformation);
            const express = flat.expressID;
            mesh.userData = {id, express, passable: passable.has(express), wall: walls.has(express)};
            group.add(mesh);
        }
    });
    if (!group.children.length) throw Error('No geometry');
    // Apply the IFC placement matrices before computing the shared bounds, even for static meshes.
    group.updateMatrixWorld(true);
    return group;
}
