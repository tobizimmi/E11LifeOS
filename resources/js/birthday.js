/**
 * Balloons rise and confetti falls over the family screen for a few seconds. Everything below stays usable.
 */
const COLOURS = [['#ff8fa3', '#e63956'], ['#ffd97d', '#f0a202'], ['#8ce99a', '#2b9348'], ['#8ecbff', '#1d6fd1'], ['#cdb4ff', '#7b3fe4'], ['#ffb38a', '#ee6c2c']];
const DURATION = 8500;

let running = false;

export default function birthday() {
    if (running || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    running = true;

    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-hidden', 'true');
    Object.assign(canvas.style, { position: 'fixed', inset: '0', width: '100%', height: '100%', pointerEvents: 'none', zIndex: '60', transition: 'opacity 700ms ease' });
    document.body.append(canvas);

    const context = canvas.getContext('2d');
    const ratio = Math.min(window.devicePixelRatio || 1, 2);
    const width = window.innerWidth;
    const height = window.innerHeight;
    canvas.width = width * ratio;
    canvas.height = height * ratio;
    context.scale(ratio, ratio);

    const pick = () => COLOURS[Math.floor(Math.random() * COLOURS.length)];
    const balloons = Array.from({ length: Math.round(Math.min(18, width / 70)) }, () => {
        const size = 26 + Math.random() * 24;

        return { x: Math.random() * width, y: height + size * 2 + Math.random() * height * 0.55, size, speed: 2 + Math.random() * 1.1, sway: Math.random() * Math.PI * 2, colours: pick() };
    });
    const confetti = Array.from({ length: Math.round(Math.min(120, width / 9)) }, () => ({ x: Math.random() * width, y: -20 - Math.random() * height * 0.9, size: 5 + Math.random() * 5, speed: 1.6 + Math.random() * 1.8, turn: Math.random() * Math.PI, spin: 0.04 + Math.random() * 0.08, colour: pick()[0] }));

    const draw = ({ x, y, size, colours }, lean) => {
        context.save();
        context.translate(x, y);
        context.rotate(lean * 0.12);
        context.strokeStyle = 'rgba(255, 255, 255, 0.45)';
        context.lineWidth = 1.2;
        context.beginPath();
        context.moveTo(0, size * 1.24);
        context.bezierCurveTo(size * 0.3 * lean, size * 1.8, -size * 0.3 * lean, size * 2.4, size * 0.15 * lean, size * 3);
        context.stroke();
        const shade = context.createRadialGradient(-size * 0.35, -size * 0.45, size * 0.1, 0, 0, size * 1.25);
        shade.addColorStop(0, '#ffffff');
        shade.addColorStop(0.22, colours[0]);
        shade.addColorStop(1, colours[1]);
        context.fillStyle = shade;
        context.beginPath();
        context.moveTo(0, size * 1.18);
        context.bezierCurveTo(size * 0.75, size * 0.8, size, size * 0.2, size, -size * 0.18);
        context.bezierCurveTo(size, -size * 0.8, size * 0.55, -size * 1.18, 0, -size * 1.18);
        context.bezierCurveTo(-size * 0.55, -size * 1.18, -size, -size * 0.8, -size, -size * 0.18);
        context.bezierCurveTo(-size, size * 0.2, -size * 0.75, size * 0.8, 0, size * 1.18);
        context.fill();
        context.beginPath();
        context.moveTo(0, size * 1.12);
        context.lineTo(size * 0.12, size * 1.28);
        context.lineTo(-size * 0.12, size * 1.28);
        context.fill();
        context.restore();
    };

    const start = performance.now();
    let last = start;
    const frame = (now) => {
        const step = Math.min((now - last) / 16.7, 3);
        last = now;
        context.clearRect(0, 0, width, height);

        for (const piece of confetti) {
            piece.y += piece.speed * step;
            piece.turn += piece.spin * step;
            context.save();
            context.translate(piece.x + Math.sin(piece.turn) * 14, piece.y);
            context.rotate(piece.turn);
            context.scale(1, Math.cos(piece.turn * 1.7));
            context.fillStyle = piece.colour;
            context.fillRect(-piece.size / 2, -piece.size / 3, piece.size, piece.size * 0.66);
            context.restore();
        }

        for (const balloon of balloons) {
            balloon.y -= balloon.speed * step;
            balloon.sway += 0.02 * step;
            draw({ ...balloon, x: balloon.x + Math.sin(balloon.sway) * 16 }, Math.cos(balloon.sway));
        }

        if (now - start > DURATION - 700) canvas.style.opacity = '0';
        if (now - start < DURATION) return requestAnimationFrame(frame);
        canvas.remove();
        running = false;
    };
    requestAnimationFrame(frame);
}
