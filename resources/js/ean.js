/**
 * Reads product barcodes (EAN-13, EAN-8, UPC-A) from a blurred picture. ZXing needs sharp edges and gives up
 * on what a hand-held phone usually sees; here every digit is compared with how it looks when blurred. A code
 * only counts with valid parity and check digit, and the caller waits until it was read twice.
 */
const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
const R = L.map((bits) => [...bits].map((bit) => (bit === '1' ? '0' : '1')).join(''));
const G = R.map((bits) => [...bits].reverse().join(''));
const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

/** Samples per module, and how blurred a digit may be (in modules). */
const FINE = 4;
const BLURS = [0.35, 0.7, 1];
const WINDOW = 9 * FINE;

/** Zero mean and length one, so that only the shape counts; null for a plain area. */
function normal(values) {
    let mean = 0;
    for (const value of values) mean += value;
    mean /= values.length;
    let length = 0;
    const out = values.map((value) => value - mean);
    for (const value of out) length += value * value;
    length = Math.sqrt(length);

    return length < 1e-6 ? null : { out: out.map((value) => value / length), length };
}

/** A digit with one module of its neighbours, whose colour is known on both halves. */
function template(bits, before, after, blur) {
    const line = [...(before.repeat(4) + bits + after.repeat(4))].flatMap((bit) => Array(FINE).fill(bit === '1' ? -1 : 1));
    const reach = Math.ceil(blur * FINE * 3);
    const kernel = Array.from({ length: 2 * reach + 1 }, (_, i) => Math.exp(-((i - reach) ** 2) / (2 * (blur * FINE) ** 2)));
    const start = 3 * FINE;

    return normal(Array.from({ length: WINDOW }, (_, i) => kernel.reduce((sum, weight, k) => sum + weight * (line[Math.min(line.length - 1, Math.max(0, start + i + k - reach))] ?? 1), 0))).out;
}

const SHAPES = BLURS.map((blur) => ({
    left: [...L.map((bits, digit) => ({ digit, set: 'L', shape: template(bits, '1', '0', blur) })), ...G.map((bits, digit) => ({ digit, set: 'G', shape: template(bits, '1', '0', blur) }))],
    right: R.map((bits, digit) => ({ digit, set: 'R', shape: template(bits, '0', '1', blur) })),
}));

export function isValid(code) {
    const digits = [...code].map(Number);
    const check = digits.pop();
    const sum = digits.reverse().reduce((total, digit, i) => total + digit * (i % 2 === 0 ? 3 : 1), 0);

    return (10 - (sum % 10)) % 10 === check;
}

/** Reads the digits of a line whose bars begin at `from` and end at `to`; null when it does not add up. */
function read(line, from, to, half, blur) {
    const modules = half * 14 + 11;
    const step = (to - from) / modules / FINE;
    const at = (position) => {
        const x = Math.min(line.length - 2, Math.max(0, position));
        const i = Math.floor(x);

        return line[i] + (line[i + 1] - line[i]) * (x - i);
    };
    let digits = '';
    let sets = '';
    let score = 0;

    for (let place = 0; place < 2 * half; place++) {
        const module = place < half ? 3 + place * 7 : 8 + place * 7;
        const window = normal(Array.from({ length: WINDOW }, (_, i) => at(from + ((module - 1) * FINE + i + 0.5) * step)));

        if (window === null) return null;

        let best = -1;
        let second = -1;
        let found = null;

        for (const candidate of place < half ? SHAPES[blur].left : SHAPES[blur].right) {
            if (half === 4 && candidate.set === 'G') continue;
            let match = 0;
            for (let i = 0; i < WINDOW; i++) match += window.out[i] * candidate.shape[i];
            if (match > best) {
                second = best;
                best = match;
                found = candidate;
            } else if (match > second) {
                second = match;
            }
        }

        if (best < 0.8) return null;
        digits += found.digit;
        sets += place < half ? found.set : '';
        score += best + (best - second);
    }

    if (half === 6) {
        const first = PARITY.indexOf(sets);
        if (first < 0) return null;
        digits = first + digits;
    }

    return isValid(digits) ? { code: digits, score: score / (2 * half) } : null;
}

/** Where the bars begin and end: a stretch full of contrast between two plain areas. */
function stretches(line) {
    const width = line.length;
    const unit = Math.max(4, Math.round(width / 60));
    const contrast = [];
    for (let x = 0; x < width; x += unit) {
        let low = 255;
        let high = 0;
        for (let i = Math.max(0, x - unit); i < Math.min(width, x + 2 * unit); i++) {
            low = Math.min(low, line[i]);
            high = Math.max(high, line[i]);
        }
        contrast.push(high - low);
    }
    const limit = Math.max(18, Math.max(...contrast) * 0.3);
    const found = [];
    let from = -1;
    for (let i = 0; i <= contrast.length; i++) {
        if (contrast[i] > limit) {
            if (from < 0) from = i;
        } else if (from >= 0) {
            if ((i - from) * unit > width * 0.12) found.push([from * unit, Math.min(width - 1, i * unit)]);
            from = -1;
        }
    }

    // The exact edges: where it first gets darker than the paper, seen from each side.
    return found.flatMap(([a, b]) => {
        const part = line.slice(a, b);
        const sorted = [...part].sort((x, y) => x - y);
        const dark = sorted[Math.floor(sorted.length * 0.05)];
        const light = sorted[Math.floor(sorted.length * 0.95)];
        const edge = light - (light - dark) * 0.3;
        let left = Math.max(0, a - unit);
        let right = Math.min(width - 1, b + unit);
        // Past what is dark beside the label.
        while (left < right && line[left] < edge) left++;
        while (right > left && line[right] < edge) right--;
        while (left < right && line[left] >= edge) left++;
        while (right > left && line[right] >= edge) right--;

        return right - left > width * 0.1 ? [[left, right + 1]] : [];
    });
}

/**
 * @param {Uint8ClampedArray} rgba pixels of a canvas
 * @returns {string|null} the number of the barcode
 */
export function readEan(rgba, width, height, lines = 9) {
    let best = null;

    for (let n = 0; n < lines && !best; n++) {
        // From the middle outwards; a few rows together take the noise out.
        const y = Math.round(height * (0.5 + (n % 2 ? 1 : -1) * Math.ceil(n / 2) * (0.7 / lines)));
        const line = new Array(width).fill(0);
        const rows = [-2, -1, 0, 1, 2].map((dy) => Math.min(height - 1, Math.max(0, y + dy)));
        for (const row of rows) {
            for (let x = 0, i = row * width * 4; x < width; x++, i += 4) line[x] += (rgba[i] * 0.3 + rgba[i + 1] * 0.59 + rgba[i + 2] * 0.11) / rows.length;
        }

        for (const [from, to] of stretches(line)) {
            for (const half of [6, 4]) {
                const module = (to - from) / (half * 14 + 11);
                if (module < 0.9) continue;
                for (let blur = 0; blur < BLURS.length; blur++) {
                    for (const a of [0, -0.4, 0.4, -0.8, 0.8]) {
                        for (const b of [0, -0.4, 0.4, -0.8, 0.8]) {
                            const result = read(line, from + a * module, to + b * module, half, blur);
                            if (result && (!best || result.score > best.score)) best = result;
                        }
                    }
                }
            }
        }
    }

    if (best === null) return null;

    // An American UPC-A is an EAN-13 with a leading zero.
    return best.code.length === 13 && best.code[0] === '0' ? best.code.slice(1) : best.code;
}
