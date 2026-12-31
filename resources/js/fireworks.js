/**
 * Fireworks over the whole page: once at the start of a year, otherwise a small secret (see app.js).
 * A canvas that removes itself; a tap or Escape ends it early. `ambient` is the short one for the family screen: only
 * the light, without a word or a dark sheet, and everything below stays usable.
 */
const COLOURS = ['#ff5d73', '#ffd166', '#4ade80', '#60a5fa', '#c084fc', '#fb923c', '#f472b6', '#fef3c7'];
const GRAVITY = 0.045;
const DURATION = 7500;

let running = false;

export default function fireworks({ text = '', ambient = false } = {}) {
    const lasting = ambient ? 6500 : DURATION;
    if (running || (ambient && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) return;
    running = true;

    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const overlay = document.createElement('div');
    if (ambient) overlay.setAttribute('aria-hidden', 'true');
    else overlay.setAttribute('role', 'status');
    Object.assign(overlay.style, { position: 'fixed', inset: '0', zIndex: '2000', background: 'rgba(5, 8, 25, 0.86)', opacity: '0', transition: 'opacity 500ms ease', cursor: 'pointer', touchAction: 'none' });
    if (ambient) Object.assign(overlay.style, { background: 'none', pointerEvents: 'none', zIndex: '60' });
    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-hidden', 'true');
    Object.assign(canvas.style, { position: 'absolute', inset: '0', width: '100%', height: '100%' });
    overlay.append(canvas);

    if (text) {
        const greeting = document.createElement('p');
        greeting.textContent = text;
        Object.assign(greeting.style, { position: 'absolute', insetInline: '1.5rem', top: '42%', margin: '0', textAlign: 'center', color: '#fff', fontSize: 'clamp(1.75rem, 7vw, 3.5rem)', fontWeight: '800', lineHeight: '1.15', letterSpacing: '-0.02em', textShadow: '0 2px 24px rgba(0, 0, 0, 0.6)' });
        overlay.append(greeting);
    }

    document.body.append(overlay);
    requestAnimationFrame(() => { overlay.style.opacity = '1'; });

    const context = canvas.getContext('2d');
    let width = 0;
    let height = 0;
    const measure = () => {
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        width = window.innerWidth;
        height = window.innerHeight;
        canvas.width = width * ratio;
        canvas.height = height * ratio;
        context.setTransform(ratio, 0, 0, ratio, 0, 0);
    };
    measure();

    const start = performance.now();
    let rockets = [];
    let sparks = [];
    let next = 0;
    let last = start;
    let frame = null;
    let ending = false;

    const end = () => {
        if (ending) return;
        ending = true;
        overlay.style.opacity = '0';
        window.setTimeout(() => {
            cancelAnimationFrame(frame);
            window.removeEventListener('resize', measure);
            document.removeEventListener('keydown', key, true);
            overlay.remove();
            running = false;
        }, 500);
    };
    const key = (event) => event.key === 'Escape' && (event.stopPropagation(), end());

    const launch = () => {
        const peak = height * (0.12 + Math.random() * 0.33);
        rockets.push({ x: width * (0.12 + Math.random() * 0.76), y: height, vx: (Math.random() - 0.5) * 1.2, vy: -Math.sqrt(2 * GRAVITY * 2 * (height - peak)), colour: COLOURS[Math.floor(Math.random() * COLOURS.length)] });
    };

    const burst = ({ x, y, colour }) => {
        const count = width < 640 ? 60 : 95;
        const power = 2.6 + Math.random() * 2;
        const second = Math.random() < 0.4 ? COLOURS[Math.floor(Math.random() * COLOURS.length)] : colour;
        for (let i = 0; i < count; i++) {
            const angle = (i / count) * Math.PI * 2 + Math.random() * 0.1;
            const speed = power * (i % 3 === 0 ? 0.5 : 0.85 + Math.random() * 0.25);
            sparks.push({ x, y, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, life: 1, fade: 0.009 + Math.random() * 0.009, size: 1.4 + Math.random() * 1.4, colour: i % 3 === 0 ? second : colour });
        }
        if (!ambient) window.E11Haptic?.(8);
    };

    const draw = (now) => {
        // The same speed on 60 and 120 Hz screens.
        const step = Math.min((now - last) / 16.7, 3);
        last = now;
        const elapsed = now - start;

        // Fading the picture instead of clearing it leaves the trails.
        context.globalCompositeOperation = 'destination-out';
        context.fillStyle = `rgba(0, 0, 0, ${1 - 0.84 ** step})`;
        context.fillRect(0, 0, width, height);
        context.globalCompositeOperation = 'lighter';

        if (elapsed > next && elapsed < lasting - 2200) {
            launch();
            if (Math.random() < 0.35) launch();
            next = elapsed + 260 + Math.random() * 420;
        }

        rockets = rockets.filter((rocket) => {
            rocket.vy += GRAVITY * 2 * step;
            rocket.x += rocket.vx * step;
            rocket.y += rocket.vy * step;
            context.globalAlpha = 1;
            context.fillStyle = '#ffe9b0';
            context.fillRect(rocket.x - 1, rocket.y - 1, 2.4, 5);
            if (rocket.vy < -0.6) return true;
            burst(rocket);
            return false;
        });

        sparks = sparks.filter((spark) => {
            spark.vx *= 0.985 ** step;
            spark.vy = spark.vy * 0.985 ** step + GRAVITY * step;
            spark.x += spark.vx * step;
            spark.y += spark.vy * step;
            spark.life -= spark.fade * step;
            if (spark.life <= 0) return false;
            context.globalAlpha = spark.life;
            context.fillStyle = spark.colour;
            context.beginPath();
            context.arc(spark.x, spark.y, spark.size, 0, Math.PI * 2);
            context.fill();
            return true;
        });

        if (elapsed > lasting) end();
        frame = requestAnimationFrame(draw);
    };

    window.addEventListener('resize', measure);
    if (!ambient) document.addEventListener('keydown', key, true);
    // The finger that called it up must not end it at once.
    if (!ambient) window.setTimeout(() => overlay.addEventListener('pointerdown', (event) => { event.preventDefault(); end(); }), 600);

    if (still) window.setTimeout(end, 4000);
    else frame = requestAnimationFrame(draw);
}
