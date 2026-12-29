import {Euler, MathUtils, Vector3} from 'three';

const keys = {
    KeyW: 'forward', ArrowUp: 'forward', KeyS: 'back', ArrowDown: 'back',
    KeyA: 'left', ArrowLeft: 'left', KeyD: 'right', ArrowRight: 'right',
    KeyQ: 'up', KeyE: 'down',
};

// web-ifc supplies metres. Pitch changes the view without changing walking height.
export function step(position, yaw, directions, distance) {
    const delta = new Vector3(
        directions.has('right') - directions.has('left'),
        directions.has('up') - directions.has('down'),
        directions.has('back') - directions.has('forward'),
    );
    delta.normalize().applyAxisAngle(new Vector3(0, 1, 0), yaw);
    position.addScaledVector(delta, distance);
}

export function createWalk(root, camera, orbit, draw, getGround, orbitTarget, onStart) {
    const canvas = root.querySelector('canvas');
    const toggle = root.querySelector('[data-walk]');
    const orbitButton = root.querySelector('[data-orbit]');
    const pad = root.querySelector('.walk-pad');
    const help = root.querySelector('.walk-help');
    const rotation = new Euler(0, 0, 0, 'YXZ');
    const pressed = new Map();
    let active = false;
    let drag, frame, last, ground;

    function travel(directions, distance) {
        const destination = camera.position.clone();
        step(destination, rotation.y, directions, distance);
        ground.follow(camera.position, destination);
        draw();
    }

    function move(now) {
        const dt = MathUtils.clamp((now - last) / 1000, 0, 0.08);
        last = now;
        const speed = pressed.has('ShiftLeft') || pressed.has('ShiftRight') ? 4.5 : 1.6;
        travel(new Set(pressed.values()), speed * dt);
        frame = requestAnimationFrame(move);
    }
    function press(id, direction) {
        pressed.set(id, direction);
        if (!frame) {
            last = performance.now();
            frame = requestAnimationFrame(move);
        }
    }
    function release(id) {
        pressed.delete(id);
        if (![...pressed.values()].some(Boolean)) {
            cancelAnimationFrame(frame);
            frame = null;
        }
    }
    function pause() {
        drag = null;
        pressed.clear();
        release();
    }
    function land() {
        ground.land(camera.position);
        canvas.focus({preventScroll: true});
        draw();
    }
    function enable(walking) {
        if (active === walking) return;
        active = walking;
        orbit.enabled = !active;
        orbitButton.setAttribute('aria-pressed', String(!active));
        toggle.setAttribute('aria-pressed', String(active));
        pad.hidden = help.hidden = !active;
        canvas.classList.toggle('walking', active);
        if (active) {
            onStart();
            ground = getGround();
            rotation.setFromQuaternion(camera.quaternion, 'YXZ');
            rotation.x = rotation.z = 0;
            camera.quaternion.setFromEuler(rotation);
            camera.fov = 68;
            camera.near = 0.025;
            camera.far = Math.max(1000, camera.far);
            camera.updateProjectionMatrix();
            land();
        } else {
            pause();
            ground = null;
            // Pivot about the centre of the current view without moving the observer.
            orbit.target.copy(orbitTarget());
            orbit.update();
            draw();
        }
    }
    toggle.onclick = () => {
        enable(true);
        canvas.focus({preventScroll: true});
    };
    orbitButton.onclick = () => enable(false);
    document.addEventListener('keydown', event => {
        if (event.code !== 'KeyR' || event.repeat || event.defaultPrevented || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey || toggle.disabled) return;
        if (event.target.isContentEditable || event.target.closest('textarea, select, [role="textbox"]') ||
            (event.target.matches('input') && !root.contains(event.target))) return;
        event.preventDefault();
        if (active) land();
        else enable(true);
    });
    root.addEventListener('keydown', event => {
        if (!active) return;
        if (event.key === 'Escape') {
            enable(false);
            orbitButton.focus({preventScroll: true});
            return;
        }
        if (event.target !== canvas || event.ctrlKey || event.altKey || event.metaKey) return;
        if (keys[event.code]) {
            event.preventDefault();
            press(event.code, keys[event.code]);
        } else if (event.key === 'Shift') {
            pressed.set(event.code, null);
        }
    });
    canvas.addEventListener('keyup', event => release(event.code));
    canvas.addEventListener('blur', pause);
    window.addEventListener('blur', pause);
    canvas.addEventListener('pointerdown', event => {
        if (!active || event.button !== 0 || !event.isPrimary) return;
        canvas.focus({preventScroll: true});
        canvas.setPointerCapture(event.pointerId);
        drag = {id: event.pointerId, x: event.clientX, y: event.clientY};
    });
    canvas.addEventListener('pointermove', event => {
        if (event.pointerId !== drag?.id) return;
        rotation.y -= (event.clientX - drag.x) * 0.004;
        rotation.x = MathUtils.clamp(rotation.x - (event.clientY - drag.y) * 0.004, -1.53, 1.53);
        drag.x = event.clientX;
        drag.y = event.clientY;
        camera.quaternion.setFromEuler(rotation);
        draw();
    });
    canvas.addEventListener('lostpointercapture', () => { drag = null; });
    for (const button of pad.querySelectorAll('button')) {
        button.onpointerdown = event => {
            event.preventDefault();
            canvas.focus({preventScroll: true});
            button.setPointerCapture(event.pointerId);
            press(event.pointerId, button.dataset.move);
        };
        button.onlostpointercapture = event => release(event.pointerId);
        button.onclick = event => {
            if (event.detail !== 0) return;
            travel(new Set([button.dataset.move]), 0.4);
        };
    }
    return {
        get active() { return active; },
        stop: () => enable(false),
        place(point) {
            ground.follow(camera.position, point.clone().setY(camera.position.y));
            rotation.x = 0;
            camera.quaternion.setFromEuler(rotation);
            draw();
        },
    };
}
