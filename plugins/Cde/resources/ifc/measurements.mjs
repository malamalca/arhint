import {createPicker, polygonArea} from './measure.mjs';

export function createMeasurements(root, camera, orbit, walk, models, getPlanes) {
    const get = selector => root.querySelector(selector);
    const canvas = get('canvas'), marks = get('.ifc-marks'), help = get('.measure-help');
    const buttons = root.querySelectorAll('[data-measure]');
    const finish = get('[data-finish]'), undo = get('[data-undo]');
    const clear = get('[data-clear-measures]'), result = get('[data-result]');
    const number = new Intl.NumberFormat(document.documentElement.lang || undefined,
        {minimumFractionDigits: 2, maximumFractionDigits: 3});
    const saved = [];
    let mode, pick, hover, frame;
    let draft = [];

    function label(type, anchors) {
        const points = anchors.map(a => a.point);
        if (type === 'distance') return number.format(points[0].distanceTo(points[1])) + ' m';
        const area = polygonArea(points);
        return area === null ? '' : number.format(area) + ' m²';
    }

    function shape(tag, attrs) {
        const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
        for (const [key, value] of Object.entries(attrs)) node.setAttribute(key, value);
        marks.append(node);
        return node;
    }
    function project(point, width, height) {
        const p = point.clone().project(camera);
        return {x: (1 + p.x) * width / 2, y: (1 - p.y) * height / 2, z: p.z};
    }
    function render() {
        marks.replaceChildren();
        if (walk.active || (!saved.length && !mode)) return;
        const width = canvas.clientWidth, height = canvas.clientHeight;
        function plot(type, anchors, value, preview = false) {
            const points = anchors.map(a => project(a.point, width, height));
            if (points.some(p => Math.abs(p.z) > 1)) return;
            const area = type === 'area' && points.length >= 3;
            if (points.length > 1) {
                shape(area ? 'polygon' : 'polyline', {
                    points: points.map(p => p.x + ',' + p.y).join(' '),
                    class: [area && value ? 'area' : '', preview ? 'draft' : ''].join(' '),
                });
            }
            for (const {x, y} of points) shape('circle', {cx: x, cy: y, r: 4});
            if (value) {
                const x = points.reduce((sum, p) => sum + p.x, 0) / points.length;
                const y = points.reduce((sum, p) => sum + p.y, 0) / points.length;
                shape('text', {x, y: y - (area ? 0 : 10)}).textContent = value;
            }
        }
        for (const item of saved) plot(item.type, item.anchors, item.value);
        if (!mode) return;
        const points = hover && !hover.close && !duplicate(hover) ? [...draft, hover] : draft;
        const value = points.length > 1 ? label(mode, points) : '';
        plot(mode, points, value, true);
        if (hover?.snap) {
            const {x, y} = project(hover.point, width, height);
            if (hover.snap === 'midpoint') {
                shape('polygon', {class: 'snap', points: `${x},${y-7} ${x+7},${y+5} ${x-7},${y+5}`});
            } else {
                shape('rect', {class: 'snap', x: x-5, y: y-5, width: 10, height: 10});
            }
        }
    }

    function refresh(invalid = false) {
        cancelAnimationFrame(frame);
        hover = null;
        help.hidden = !mode;
        help.textContent = invalid ? help.dataset.invalid : help.dataset[mode] || '';
        help.classList.toggle('invalid', invalid);
        finish.disabled = mode !== 'area' || draft.length < 3;
        undo.disabled = !draft.length && !saved.length;
        clear.disabled = !mode && !saved.length;
        result.value = draft.length ? (draft.length >= 3 ? label(mode, draft) : '') : saved.at(-1)?.value || '';
        render();
    }
    function activate(type) {
        mode = type;
        draft = [];
        pick = null;
        for (const button of buttons) button.setAttribute('aria-pressed', String(mode === button.dataset.measure));
        canvas.classList.toggle('measuring', !!mode);
        if (mode) {
            walk.stop();
            canvas.focus({preventScroll: true});
        }
        orbit.enabled = !mode && !walk.active;
        get('[data-orbit]').setAttribute('aria-pressed', String(orbit.enabled));
        get('[data-fit]').disabled = !!mode;
        refresh();
    }
    function complete() {
        canvas.focus({preventScroll: true});
        const value = label(mode, draft);
        if (!value) return refresh(true);
        saved.push({type: mode, anchors: draft, value});
        draft = [];
        refresh();
    }
    for (const button of buttons) {
        button.onclick = () => activate(mode === button.dataset.measure ? null : button.dataset.measure);
    }
    finish.onclick = complete;
    undo.onclick = () => {
        if (mode) canvas.focus({preventScroll: true});
        if (draft.length) draft.pop();
        else saved.pop();
        refresh();
    };
    function reset() {
        saved.length = 0;
        activate(null);
    }
    clear.onclick = reset;
    get('[data-orbit]').addEventListener('click', () => activate(null));
    root.addEventListener('keydown', e => {
        if (!mode || e.defaultPrevented) return;
        if (e.key === 'Escape') activate(null);
        else if (e.target === canvas && e.key === 'Enter' && !finish.disabled) complete();
        else if (e.target === canvas && e.key === 'Backspace') undo.click();
        else return;
        e.preventDefault();
    });

    function duplicate(anchor) {
        return draft.some(a => a.point.distanceTo(anchor.point) < 1e-5);
    }
    function locate(e) {
        const rect = canvas.getBoundingClientRect();
        const x = e.clientX - rect.left, y = e.clientY - rect.top;
        const radius = e.pointerType === 'touch' ? 16 : 10;
        if (mode === 'area' && draft.length >= 3) {
            const start = project(draft[0].point, rect.width, rect.height);
            if (Math.abs(start.z) <= 1 && Math.hypot(start.x-x, start.y-y) <= radius) {
                return {...draft[0], close: true, snap: 'vertex'};
            }
        }
        pick ??= createPicker(models(), camera);
        return pick(x, y, rect.width, rect.height, getPlanes(), radius);
    }
    canvas.addEventListener('pointermove', e => {
        if (!mode || e.buttons || e.pointerType === 'touch') return;
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(() => {
            hover = locate(e);
            render();
        });
    });
    function redraw() {
        cancelAnimationFrame(frame);
        hover = null;
        render();
    }
    canvas.addEventListener('pointerleave', redraw);
    canvas.addEventListener('pointerdown', redraw);
    return {
        get active() { return !!mode; },
        redraw,
        stop: () => activate(null),
        layersChanged() {
            const empty = !models().length;
            for (const button of buttons) button.disabled = empty;
            reset();
        },
        click(e) {
            const anchor = locate(e);
            if (!anchor) return;
            if (anchor.close) return complete();
            if (duplicate(anchor)) return;
            draft.push(anchor);
            if (mode === 'distance' && draft.length === 2) complete();
            else refresh();
        },
    };
}
