// End-to-end parser and geometry test without a browser or NAS.
import assert from 'node:assert/strict';
import {IfcAPI} from 'web-ifc';
import {zipSync} from 'fflate';
import {
    Box3, BoxGeometry, BufferGeometry, DoubleSide, Float32BufferAttribute, Group, Mesh, MeshBasicMaterial,
    PerspectiveCamera, Plane, Vector3,
} from 'three';
import {featureEdges} from '../resources/ifc/edges.mjs';
import {createPicker, polygonArea} from '../resources/ifc/measure.mjs';
import {geometry, unpack} from '../resources/ifc/geometry.mjs';
import {createDisplay, sectionPlane} from '../resources/ifc/display.mjs';
import {step} from '../resources/ifc/walk.mjs';
import {createGround} from '../resources/ifc/ground.mjs';
import {fromIfc, toIfc, cutPercent, projectPin} from '../resources/ifc/annotations.mjs';

// Annotations are saved in project coordinates, independent of the viewer origin and screen size.
const shift = new Vector3(500000, 320, -100000);
const target = new Vector3(1, 2, -3);
const pin = {point: toIfc(target, shift)};
assert.deepEqual(pin.point, [500001, 100003, 322]);
assert.deepEqual(fromIfc(pin.point, shift), target);
const view = new PerspectiveCamera(42, 2, 0.1, 200);
view.position.set(1, 2, 10);
view.lookAt(target);
view.updateMatrixWorld();
assert.deepEqual(projectPin(pin, view, shift, []), {x: 0.5, y: 0.5});
assert.equal(projectPin({point: toIfc(new Vector3(1, 2, 20), shift)}, view, shift, []), null);
const pinBounds = new Box3(new Vector3(-5, -5, -5), new Vector3(5, 5, 5));
for (const axis of ['X', 'Y', 'Z']) {
    const plane = sectionPlane(pinBounds, axis, 25, true);
    const cut = toIfc(plane.coplanarPoint(new Vector3()), shift)['XYZ'.indexOf(axis)];
    assert.equal(cutPercent({axis, cut}, pinBounds, shift), 25);
    assert.equal(projectPin(pin, view, shift, [plane.clone().negate()]), null);
}

function edgeCount(points, indices, scale = 1) {
    const surface = new BufferGeometry();
    surface.setAttribute('position', new Float32BufferAttribute(points, 3));
    surface.setIndex(indices);
    return featureEdges(surface, scale).attributes.position.count / 2;
}
const rectangle = [0,0,0, 2,0,0, 2,1,0, 0,1,0, 1,0.5,0];
for (const faces of [[0,1,2, 2,3,0], [0,1,2, 0,3,2], [0,1,2, 2,3,4, 4,3,0]]) {
    assert.equal(edgeCount(rectangle, faces), 4);
}
// Adjacent faces of a millimetre-scale IFC wall can differ by a fraction of a micron.
assert.equal(edgeCount([0,0,124.9998, 2000,0,125, 2000,1000,124.9998,
    2000,1000,125.0002, 0,1000,125, 0,0,125.0002], [0,1,2, 3,4,5], 0.001), 4);
assert.equal(edgeCount([0,0,0, 4,0,0, 4,3,0, 0,3,0, 1,1,0, 3,1,0, 3,2,0, 1,2,0],
    [0,1,5, 0,5,4, 1,2,6, 1,6,5, 2,3,7, 2,7,6, 3,0,4, 3,4,7]), 8);

// Concave, tilted outlines use their actual 3D area, independent of winding.
const tilted = [[0,0], [4,0], [4,3], [2,1], [0,3]].map(([x,y]) =>
    new Vector3(x + 500000, 0.6*y + 100000, 0.8*y));
assert.ok(Math.abs(polygonArea(tilted) - 8) < 1e-8);
assert.ok(Math.abs(polygonArea(tilted.reverse()) - 8) < 1e-8);
const planar = points => polygonArea(points.map(([x,y,z]) => new Vector3(x,y,z)));
assert.equal(planar([[0,0], [2,0], [5,0]]), null);
assert.equal(planar([[0,0], [4,2], [0,2], [2,0]]), null);
assert.equal(planar([[0,0], [4,0], [2,0], [2,2]]), null);
assert.equal(planar([[0,0], [4,0], [4,2,0.1], [0,2]]), null);

const bytes = new TextEncoder().encode(`ISO-10303-21;
HEADER;
FILE_DESCRIPTION(('ViewDefinition [CoordinationView]'),'2;1');
FILE_NAME('Wall.ifc','2026-01-01T00:00:00',('CDE'),('CDE'),'CDE','CDE','');
FILE_SCHEMA(('IFC4'));
ENDSEC;
DATA;
#1=IFCCARTESIANPOINT((0.,0.,0.));
#2=IFCDIRECTION((0.,0.,1.));
#3=IFCDIRECTION((1.,0.,0.));
#4=IFCAXIS2PLACEMENT3D(#1,#2,#3);
#5=IFCGEOMETRICREPRESENTATIONCONTEXT($,'Model',3,1.E-5,#4,$);
#6=IFCSIUNIT(*,.LENGTHUNIT.,$,.METRE.);
#7=IFCUNITASSIGNMENT((#6));
#8=IFCPROJECT('0tgJRl41L0U8eS1VbHHTbJ',$,'Test',$,$,$,$,(#5),#7);
#9=IFCLOCALPLACEMENT($,#4);
#15=IFCCARTESIANPOINT((0.,0.));
#16=IFCAXIS2PLACEMENT2D(#15,$);
#10=IFCRECTANGLEPROFILEDEF(.AREA.,$,#16,4.,0.2);
#11=IFCEXTRUDEDAREASOLID(#10,#4,#2,3.);
#12=IFCSHAPEREPRESENTATION(#5,'Body','SweptSolid',(#11));
#13=IFCPRODUCTDEFINITIONSHAPE($,$,(#12));
#14=IFCWALL('2w7D3FHZX3z9lYWBuqbfB6',$,'Test wall',$,$,#9,#13,$,.STANDARD.);
#17=IFCCOLOURRGB($,0.6,0.4,0.2);
#18=IFCSURFACESTYLESHADING(#17,0.);
#19=IFCSURFACESTYLE($,.BOTH.,(#18));
#20=IFCSTYLEDITEM(#11,(#19),$);
ENDSEC;
END-ISO-10303-21;`);
const api = new IfcAPI();
await api.Init();
const zip = zipSync({'wall.ifc':bytes});
assert.throws(() => unpack(zipSync({'wall.ifc':bytes, 'other.ifc':bytes})));
for (const data of [bytes,unpack(zip)]) {
    const id = api.OpenModel(data, {COORDINATE_TO_ORIGIN:false});
    const group = geometry(api, id);
    const size = new Box3().setFromObject(group).getSize(new Vector3());
    assert.ok(size.distanceTo(new Vector3(4,3,0.2)) < 0.001, JSON.stringify(size));
    const wall = group.children[0];
    const display = createDisplay(group);
    display({edges:true, transparent:false});
    const enhanced = wall.material.color.getHexString();
    assert.notEqual(enhanced, '996633');
    const lines = wall.children[0];
    assert.equal(lines.geometry.attributes.position.count, 24); // Twelve exterior edges, no triangle diagonals.
    display({edges:false, transparent:true});
    assert.equal(wall.material.color.getHexString(), enhanced);
    assert.equal(wall.material.depthWrite, false);
    assert.ok(wall.material.opacity > 0 && wall.material.opacity < 1);
    assert.equal(lines.visible, false);
    // Snap just outside a transformed IFC wall even with outlines hidden.
    const center = new Vector3(12, -3, 5);
    group.position.subVectors(center, new Box3().setFromObject(group).getCenter(new Vector3()));
    group.updateMatrixWorld(true);
    const view = new PerspectiveCamera(50, 1, 0.01, 100);
    view.position.set(12, -3, 12);
    view.updateMatrixWorld();
    const pick = createPicker([group], view);
    function at(x, y, dx = 0, dy = 0, planes = []) {
        const p = new Vector3(x, y, 0.1).add(center).project(view);
        return pick(400 * (1+p.x) + dx, 400 * (1-p.y) + dy, 800, 800, planes, 10);
    }
    const corners = [[-2,-1.5], [2,-1.5], [2,1.5], [-2,1.5]].map(([x,y]) => at(x,y,3,4));
    assert.ok(corners.every(hit => hit.snap === 'vertex'));
    assert.equal(corners[0].point.distanceTo(corners[1].point), 4);
    assert.equal(polygonArea(corners.map(hit => hit.point)), 12);
    assert.equal(at(0,1.5,2,-4).snap, 'midpoint');
    assert.equal(at(0,0).snap, undefined); // No diagonal midpoint on the face.
    assert.equal(at(2,1.5,15), undefined);
    assert.equal(at(2,1.5,0,0,[new Plane(new Vector3(-1,0,0),12)]), undefined);
    // The front face occludes the rear midpoint until a section removes it.
    const rear = new Vector3(12,-1.5,4.9).project(view);
    const rearY = 400 * (1-rear.y);
    assert.equal(pick(400,rearY,800,800,[],2).snap, undefined);
    assert.equal(pick(400,rearY,800,800,[new Plane(new Vector3(0,0,-1),5)],2).snap, 'midpoint');
    display({edges:true, transparent:false});
    assert.equal(wall.material.color.getHexString(), enhanced);
    assert.equal(wall.material.opacity, 1);
    assert.equal(wall.material.depthWrite, true);
    assert.equal(wall.children.length, 1);
    assert.ok(lines.visible);
    const item = api.GetLine(id,group.children[0].userData.express);
    assert.equal(item.Name.value,'Test wall');
    assert.equal(api.GetNameFromTypeCode(item.type).toUpperCase(),'IFCWALL');
    api.CloseModel(id);
}
// Identical solid geometry must only be passable when classified as a door or window.
for (const type of ['IFCWALL', 'IFCDOOR', 'IFCWINDOW', 'IFCDOORSTANDARDCASE', 'IFCWINDOWSTANDARDCASE']) {
    const source = new TextDecoder().decode(bytes).replace('IFCWALL(', type + '(')
        .replace('.STANDARD.);', type === 'IFCWALL' ? '.STANDARD.);' : '3.,4.,.NOTDEFINED.,.NOTDEFINED.,$);');
    const id = api.OpenModel(new TextEncoder().encode(source));
    const model = geometry(api, id);
    const surface = createGround([model], 0, () => []);
    const position = new Vector3(0, 3, 1);
    surface.land(position);
    surface.follow(position, new Vector3(0, 1.65, -1));
    if (type === 'IFCWALL') {
        assert.ok(position.z > 0.1);
        surface.follow(position, new Vector3(1, 1.65, -1));
        assert.ok(position.x > 0.9 && position.z > 0.1);
    } else {
        assert.ok(position.z < -0.99, type);
    }
    api.CloseModel(id);
}
const assembled = new TextDecoder().decode(bytes).replace('#17=IFCCOLOURRGB', `
#21=IFCDOOR('1tgJRl41L0U8eS1VbHHTbJ',$,'Door',$,$,#9,$,$,3.,4.,.DOOR.,.NOTDEFINED.,$);
#22=IFCRELAGGREGATES('2tgJRl41L0U8eS1VbHHTbJ',$,$,$,#21,(#14));
#17=IFCCOLOURRGB`);
const assemblyID = api.OpenModel(new TextEncoder().encode(assembled));
const assembly = geometry(api, assemblyID);
assert.ok(assembly.children.find(mesh => mesh.userData.express === 14).userData.passable);
api.CloseModel(assemblyID);

const bounds = new Box3(new Vector3(1,2,-9), new Vector3(5,10,-1));
const point = new Vector3(2,4,-3);
for (const axis of ['X','Y','Z']) {
    const plane = sectionPlane(bounds, axis, 25, false);
    assert.equal(plane.distanceToPoint(point), 0);
    const flipped = sectionPlane(bounds, axis, 25, true);
    assert.equal(flipped.distanceToPoint(bounds.min), -plane.distanceToPoint(bounds.min));
}
const eye = new Vector3(0,1.65,0);
step(eye, 0, new Set(['forward','right']), 2);
assert.ok(Math.abs(eye.distanceTo(new Vector3(0,1.65,0)) - 2) < 1e-6);
assert.equal(eye.y, 1.65);
const side = eye.clone();
step(eye, Math.PI / 2, new Set(['forward']), 1);
assert.ok(eye.distanceTo(side.add(new Vector3(-1,0,0))) < 1e-6);
step(eye, 0, new Set(['up']), 1);
assert.equal(eye.y, 2.65);

// Offset the model as in the viewer. Include two stair treads, a high step and a thin wall.
const stairs = new Group();
const solid = new MeshBasicMaterial({side: DoubleSide});
// Upstairs window, with either a classified frame or just a void in a wall proxy.
for (const framed of [true, false]) {
    const facade = new Group();
    const floor = new Mesh(new BoxGeometry(5, 0.2, 3), solid);
    floor.position.set(0, 2.9, -1.5);
    facade.add(floor);
    const faces = [];
    for (const [width, height, x, y] of [[4,3.9,0,1.95], [4,0.4,0,5.5], [1.4,1.4,1.3,4.6]]) {
        const part = new BoxGeometry(width, height, 0.3).translate(x, y, 0).toNonIndexed();
        faces.push(...part.attributes.position.array);
    }
    const wall = new Mesh(new BufferGeometry().setAttribute('position', new Float32BufferAttribute(faces, 3)), solid);
    wall.userData.wall = !framed;
    facade.add(wall);
    if (framed) {
        const frame = new Mesh(new BoxGeometry(1.2, 1.4, 0.05), solid);
        frame.position.y = 4.6;
        frame.userData.passable = true;
        facade.add(frame);
    }
    facade.updateMatrixWorld(true);
    const walk = createGround([facade], 0, () => []);
    for (const x of [0, 1.2]) {
        const pos = new Vector3(x, 8, 1);
        walk.land(pos);
        walk.follow(pos, new Vector3(x, 4.65, 1));
        walk.follow(pos, new Vector3(x, 4.65, -1));
        assert.ok(x ? pos.z > 0.15 : pos.z < -0.99);
        assert.ok(Math.abs(pos.y - 4.65) < 1e-5);
        if (!x) {
            walk.land(pos);
            walk.follow(pos, new Vector3(x, 4.65, 1));
            assert.ok(pos.z > 0.99);
        }
    }
}
for (const [x, width, height] of [[0, 4, 0.1], [0.15, 0.3, 0.2], [0.45, 0.3, 0.6],
    [0.75, 0.3, 1.01], [-0.5, 0.01, 3]]) {
    const block = new Mesh(new BoxGeometry(width, height, 2), solid);
    block.position.set(x, x === 0 ? -0.05 : height / 2, 0);
    stairs.add(block);
}
stairs.position.y = -4;
stairs.updateMatrixWorld(true);
const ground = createGround([stairs], -6, () => []);
const walker = new Vector3(8, 12, 0);
ground.land(walker);
assert.equal(walker.y, -6 + 1.65);
walker.set(-0.15, 12, 0);
ground.land(walker);
const atHeight = h => assert.ok(Math.abs(walker.y - (-4 + 1.65 + h)) < 1e-5, String(walker.y));
atHeight(0);
const goTo = x => ground.follow(walker, walker.clone().setX(x));
goTo(0.15);
atHeight(0.2);
goTo(0.45);
atHeight(0.6);
goTo(0.75);
assert.ok(walker.x < 0.6);
atHeight(0.6);
goTo(-0.15);
atHeight(0);
goTo(-1);
assert.ok(walker.x > -0.5);
goTo(0.45);
atHeight(0.6);
const ceiling = new Mesh(new BoxGeometry(2, 0.1, 2), solid);
ceiling.position.y = 2.4;
const room = new Group();
room.add(ceiling);
room.updateMatrixWorld(true);
const inside = createGround([room], 0, () => []);
const camera = new Vector3(0, 2, 0);
inside.land(camera);
inside.follow(camera, new Vector3(0, 3, 0));
assert.ok(camera.y < 2.35);
console.log('IFC and IFCZIP: measurements, snapping, display, clipping, navigation and properties verified.');
