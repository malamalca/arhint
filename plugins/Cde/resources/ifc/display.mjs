import * as THREE from 'three';
import {featureEdges} from './edges.mjs';

function enhancedColour(colour) {
    // Work in display space. Keep the hue, neutral surfaces and black/white endpoints.
    const {h, s, l} = colour.getHSL({}, THREE.SRGBColorSpace);
    return new THREE.Color().setHSL(h, 1 - (1 - s) ** 2.4, l - 0.45 * l * (1 - l), THREE.SRGBColorSpace);
}

// The snap tool also uses these outlines when edge rendering is switched off.
const geometries = new WeakMap();
export function outline(mesh) {
    if (!geometries.has(mesh.geometry)) {
        geometries.set(mesh.geometry, featureEdges(mesh.geometry, mesh.matrixWorld.getMaxScaleOnAxis()));
    }
    return geometries.get(mesh.geometry);
}

function createEdges(model) {
    const material = new THREE.LineBasicMaterial({color: 0x182338, transparent: true, depthWrite: false});
    const lines = model.children.map(mesh => {
        const line = new THREE.LineSegments(outline(mesh), material);
        line.renderOrder = 1;
        line.raycast = () => {}; // Element selection belongs to the underlying IFC mesh.
        mesh.add(line);
        return line;
    });
    return {material, lines};
}

// Keep the original shared materials even while a selection temporarily replaces them.
export function createDisplay(model) {
    const materials = new Set(model.children.map(mesh => mesh.material));
    const originals = new Map();
    for (const material of materials) {
        material.color.copy(enhancedColour(material.color));
        originals.set(material, material.opacity);
    }
    let outlines;
    return ({edges, transparent}) => {
        for (const [material, opacity] of originals) {
            material.opacity = transparent ? opacity * 0.22 : opacity;
            const blend = material.opacity < 1;
            if (material.transparent !== blend) {
                material.transparent = blend;
                material.depthWrite = !blend;
                material.needsUpdate = true;
            }
        }
        if (edges && !outlines) outlines = createEdges(model);
        if (outlines) {
            outlines.material.opacity = transparent ? 0.35 : 0.72;
            for (const line of outlines.lines) line.visible = edges;
        }
    };
}

export function sectionPlane(box, axis, position, flip) {
    // IFC is Z-up. The viewer maps IFC Y to -Z and IFC Z to Y.
    const direction = {X:[1,0,0], Y:[0,0,-1], Z:[0,1,0]}[axis];
    const normal = new THREE.Vector3(...direction);
    const center = box.getCenter(new THREE.Vector3());
    const extent = Math.abs(box.getSize(new THREE.Vector3()).dot(normal));
    const offset = center.dot(normal) + extent * (position / 100 - 0.5);
    const plane = new THREE.Plane(normal.negate(), offset);
    return flip ? plane.negate() : plane;
}
