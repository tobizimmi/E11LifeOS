/**
 * The weather outside, moving quietly behind the cards of the family screen: rain, snow, fog, clouds, a thunderstorm,
 * sun by day and stars by night. One canvas at 30 pictures a second, so a tablet on the wall stays cool.
 */
const FRAME = 1000 / 30;
const between = (low, high) => low + Math.random() * (high - low);

/** A soft ball of haze, drawn once and used for fog and clouds. */
function haze(colour) {
    const sprite = document.createElement('canvas');
    sprite.width = sprite.height = 256;
    const context = sprite.getContext('2d');
    const shade = context.createRadialGradient(128, 128, 0, 128, 128, 128);
    shade.addColorStop(0, `rgba(${colour}, 0.9)`);
    shade.addColorStop(0.5, `rgba(${colour}, 0.35)`);
    shade.addColorStop(1, `rgba(${colour}, 0)`);
    context.fillStyle = shade;
    context.fillRect(0, 0, 256, 256);

    return sprite;
}

const scenes = {
    rain(width, height, level) {
        const drops = Array.from({ length: Math.round((width * height) / 7500 * level) }, () => ({ x: between(-80, width), y: between(-height, height), depth: between(0.45, 1) }));

        return (context, step) => {
            context.strokeStyle = '#d6e6ff';
            context.lineCap = 'round';
            for (const drop of drops) {
                const speed = 21 * drop.depth;
                drop.x += speed * 0.13 * step;
                drop.y += speed * step;
                if (drop.y > height) Object.assign(drop, { x: between(-80, width), y: between(-120, -20) });
                context.globalAlpha = 0.42 * drop.depth;
                context.lineWidth = 1.5 * drop.depth;
                context.beginPath();
                context.moveTo(drop.x, drop.y);
                context.lineTo(drop.x - speed * 0.2, drop.y - speed * 1.6);
                context.stroke();
            }
        };
    },

    storm(width, height, level) {
        const rain = scenes.rain(width, height, Math.max(1.2, level));
        let next = performance.now() + between(1500, 4000);
        let light = 0;
        let bolt = [];

        return (context, step, now) => {
            rain(context, step, now);
            if (now > next) {
                next = now + between(6000, 16000);
                light = 1;
                let x = between(width * 0.15, width * 0.85);
                bolt = [[x, 0]];
                for (let y = 0; y < height * between(0.45, 0.75); y += between(18, 46)) bolt.push([(x += between(-26, 26)), y]);
            }
            if (light < 0.02) return;
            // Two flashes, as they mostly come.
            const flash = light > 0.55 && light < 0.68 ? 0.15 : light;
            context.globalAlpha = flash * 0.3;
            context.fillStyle = '#dfe8ff';
            context.fillRect(0, 0, width, height);
            context.globalAlpha = flash;
            context.strokeStyle = '#ffffff';
            context.lineWidth = 2.4;
            context.beginPath();
            bolt.forEach(([x, y], index) => (index ? context.lineTo(x, y) : context.moveTo(x, y)));
            context.stroke();
            light *= 0.9 ** step;
        };
    },

    snow(width, height, level) {
        const flakes = Array.from({ length: Math.round((width * height) / 8500 * level) }, () => ({ x: between(0, width), y: between(-height, height), size: between(1.2, 4.2), sway: between(0, 6.3), turn: between(0.008, 0.025) }));

        return (context, step) => {
            context.fillStyle = '#ffffff';
            for (const flake of flakes) {
                flake.sway += flake.turn * step;
                flake.x += Math.sin(flake.sway) * 0.6 * step;
                flake.y += (0.5 + flake.size * 0.42) * step;
                if (flake.y > height + 5) Object.assign(flake, { x: between(0, width), y: -8 });
                context.globalAlpha = 0.35 + flake.size * 0.12;
                context.beginPath();
                context.arc(flake.x, flake.y, flake.size, 0, Math.PI * 2);
                context.fill();
            }
        };
    },

    fog(width, height, level) {
        return drift(width, height, { count: 14, colour: '226, 232, 240', from: 0.05, to: 1, alpha: 0.24 * level, speed: 0.35 });
    },

    clouds(width, height, level) {
        return drift(width, height, { count: 11, colour: '203, 213, 232', from: -0.12, to: 0.34, alpha: 0.22 * level, speed: 0.22 });
    },

    sun(width, height) {
        const motes = Array.from({ length: 34 }, () => ({ x: between(0, width), y: between(0, height), size: between(1, 3), phase: between(0, 6.3), speed: between(0.08, 0.3) }));
        const reach = Math.max(width, height);

        return (context, step, now) => {
            const [x, y] = [width * 0.86, -height * 0.06];
            const breath = 0.85 + Math.sin(now / 5200) * 0.15;
            const glow = context.createRadialGradient(x, y, 0, x, y, reach * 0.85);
            glow.addColorStop(0, `rgba(255, 214, 120, ${0.55 * breath})`);
            glow.addColorStop(0.35, `rgba(255, 178, 84, ${0.2 * breath})`);
            glow.addColorStop(1, 'rgba(255, 170, 80, 0)');
            context.globalAlpha = 1;
            context.fillStyle = glow;
            context.fillRect(0, 0, width, height);
            context.save();
            context.translate(x, y);
            context.fillStyle = '#ffe3a3';
            for (let ray = 0; ray < 9; ray++) {
                context.save();
                context.rotate(now / 60000 + (ray * Math.PI * 2) / 9);
                context.globalAlpha = 0.03 + 0.02 * Math.sin(now / 3000 + ray * 1.7);
                context.beginPath();
                context.moveTo(0, 0);
                context.lineTo(reach * 1.2, -reach * 0.09);
                context.lineTo(reach * 1.2, reach * 0.09);
                context.fill();
                context.restore();
            }
            context.restore();
            context.fillStyle = '#fff3d1';
            for (const mote of motes) {
                mote.y -= mote.speed * step;
                mote.x += Math.sin(now / 2600 + mote.phase) * 0.2 * step;
                if (mote.y < -5) mote.y = height + 5;
                context.globalAlpha = 0.25 + 0.25 * Math.sin(now / 1500 + mote.phase);
                context.beginPath();
                context.arc(mote.x, mote.y, mote.size, 0, Math.PI * 2);
                context.fill();
            }
        };
    },

    stars(width, height) {
        const stars = Array.from({ length: Math.round((width * height) / 5200) }, () => ({ x: between(0, width), y: between(0, height) ** 1.02, size: between(0.5, 1.8), phase: between(0, 6.3), pace: between(900, 2600) }));
        let next = performance.now() + between(5000, 12000);
        let falling = null;

        return (context, step, now) => {
            context.fillStyle = '#ffffff';
            for (const star of stars) {
                context.globalAlpha = 0.45 + 0.4 * Math.sin(now / star.pace + star.phase);
                context.beginPath();
                context.arc(star.x, star.y, star.size, 0, Math.PI * 2);
                context.fill();
            }
            if (now > next) {
                next = now + between(14000, 30000);
                falling = { x: between(width * 0.2, width), y: between(0, height * 0.3), life: 1 };
            }
            if (!falling) return;
            falling.x -= 13 * step;
            falling.y += 6 * step;
            falling.life -= 0.022 * step;
            if (falling.life <= 0) return (falling = null);
            const tail = context.createLinearGradient(falling.x, falling.y, falling.x + 130, falling.y - 60);
            tail.addColorStop(0, `rgba(255, 255, 255, ${falling.life})`);
            tail.addColorStop(1, 'rgba(255, 255, 255, 0)');
            context.globalAlpha = 1;
            context.strokeStyle = tail;
            context.lineWidth = 2;
            context.beginPath();
            context.moveTo(falling.x, falling.y);
            context.lineTo(falling.x + 130, falling.y - 60);
            context.stroke();
        };
    },
};

function drift(width, height, { count, colour, from, to, alpha, speed }) {
    const sprite = haze(colour);
    const banks = Array.from({ length: count }, (_, index) => ({ x: between(-0.3, 1.1) * width, y: between(from, to) * height, wide: between(0.5, 1) * Math.max(width, 700), high: between(0.22, 0.42) * height, speed: between(0.5, 1.4) * speed * (index % 4 === 0 ? 1.6 : 1), phase: between(0, 6.3) }));

    return (context, step, now) => {
        for (const bank of banks) {
            bank.x += bank.speed * step;
            if (bank.x > width) bank.x = -bank.wide;
            context.globalAlpha = Math.max(0, alpha * (0.75 + 0.25 * Math.sin(now / 7000 + bank.phase)));
            context.drawImage(sprite, bank.x, bank.y - bank.high / 2, bank.wide, bank.high);
        }
    };
}

export default function weather(canvas) {
    const context = canvas.getContext('2d');
    let scene = null;
    let current = '';
    let level = 1;
    let frame = null;
    let last = 0;
    let [width, height] = [0, 0];

    const build = () => {
        const ratio = Math.min(window.devicePixelRatio || 1, 1.5);
        [width, height] = [window.innerWidth, window.innerHeight];
        canvas.width = width * ratio;
        canvas.height = height * ratio;
        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        scene = scenes[current]?.(width, height, level) ?? null;
    };

    const draw = (now) => {
        frame = requestAnimationFrame(draw);
        if (now - last < FRAME - 2) return;
        const step = Math.min((now - last) / 16.7, 4);
        last = now;
        context.globalAlpha = 1;
        context.clearRect(0, 0, width, height);
        scene?.(context, step, now);
    };

    window.addEventListener('resize', build);

    return {
        set(kind, strength = 1) {
            if (kind === current && strength === level) return;
            canvas.style.opacity = '0';
            window.setTimeout(() => {
                [current, level] = [kind, strength];
                build();
                canvas.style.opacity = scene ? '1' : '0';
                cancelAnimationFrame(frame);
                last = performance.now();
                if (scene) frame = requestAnimationFrame(draw);
            }, current ? 900 : 0);
        },
        stop() {
            cancelAnimationFrame(frame);
            window.removeEventListener('resize', build);
        },
    };
}
