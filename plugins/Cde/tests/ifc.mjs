// End-to-end parser and geometry test without a browser or NAS.
import assert from 'node:assert/strict';
import {IfcAPI} from 'web-ifc';
import {zipSync} from 'fflate';
import {Box3, Vector3} from 'three';
import {geometry, unpack} from '../resources/ifc/geometry.mjs';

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
    const item = api.GetLine(id,group.children[0].userData.express);
    assert.equal(item.Name.value,'Test wall');
    assert.equal(api.GetNameFromTypeCode(item.type).toUpperCase(),'IFCWALL');
    api.CloseModel(id);
}
console.log('IFC and IFCZIP: wall dimensions, axes and properties verified.');
