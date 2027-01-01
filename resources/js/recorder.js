/**
 * Records what is said and lets the server write it down. Safari on an iPad or iPhone has a speech recognition that
 * often never answers, above all in an app on the home screen; recording works there.
 */
const address = () => document.querySelector('meta[name="e11-speech"]')?.content ?? '';
const LONGEST = 20000;
const NOTHING = 8000;
const PAUSE = 1700;
const TICK = 60;
const QUIET = 0.008;

export const canRecord = () => !!(address() && navigator.mediaDevices?.getUserMedia && window.MediaRecorder);

/**
 * Has to be called within the tap itself. "stop" sends what was said, "abort" throws it away.
 * Calls back with onStart(), onSending(), onText(text) and onError("blocked" | "unheard" | "failed"), never after "abort".
 */
export function record({ language = 'de', onStart, onSending, onText, onError }) {
    const Context = window.AudioContext || window.webkitAudioContext;
    const sending = new AbortController();
    const chunks = [];
    let context = null;
    let stream = null;
    let recorder = null;
    let meter = null;
    let limit = null;
    let isOver = false;
    let isStopped = false;
    let isSilent = false;

    try {
        // iOS only lets it run when it is made within the tap.
        context = Context ? new Context() : null;
        context?.resume?.().catch(() => {});
    } catch {
        // Without it there is no end by itself after a pause: a tap or the time limit ends it.
    }

    const release = () => {
        window.clearInterval(meter);
        window.clearTimeout(limit);
        stream?.getTracks().forEach((track) => track.stop());
        context?.close?.().catch(() => {});
        stream = context = null;
    };

    const fail = (reason) => {
        if (isOver) return;
        isOver = true;
        release();
        onError?.(reason);
    };

    const stop = () => {
        isStopped = true;
        if (recorder?.state === 'recording') recorder.stop();
    };

    /** Ends by itself when somebody has spoken and then pauses. */
    const listenForPause = () => {
        if (!context) return;
        const analyser = context.createAnalyser();
        analyser.fftSize = 1024;
        context.createMediaStreamSource(stream).connect(analyser);
        const samples = new Uint8Array(analyser.fftSize);
        const began = performance.now();
        let floor = null;
        let loud = 0;
        let lastLoud = 0;

        meter = window.setInterval(() => {
            if (context?.state !== 'running') return;
            analyser.getByteTimeDomainData(samples);
            const level = Math.sqrt(samples.reduce((sum, value) => sum + ((value - 128) / 128) ** 2, 0) / samples.length);
            // The kitchen itself (fan, radio) is the floor; it follows quickly down and slowly up.
            floor = floor === null || level < floor ? level : floor * 1.004;
            const now = performance.now();

            if (level > Math.max(QUIET, floor * 2.2)) {
                loud += 1;
                lastLoud = now;
            }

            if (loud >= 4 && now - lastLoud > PAUSE) return stop();
            if (loud < 4 && now - began > NOTHING) {
                isSilent = true;
                stop();
            }
        }, TICK);
    };

    const send = async () => {
        const type = recorder.mimeType || chunks[0]?.type || 'audio/mp4';
        const audio = new Blob(chunks, { type });
        release();
        if (isOver) return;
        if (isSilent || audio.size < 500) return fail('unheard');
        onSending?.();

        try {
            const body = new FormData();
            body.append('audio', audio, type.includes('webm') ? 'speech.webm' : type.includes('ogg') ? 'speech.ogg' : 'speech.mp4');
            body.append('language', language.slice(0, 2).toLowerCase());
            const response = await fetch(address(), {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                body,
                signal: sending.signal,
            });
            if (!response.ok) return fail('failed');
            const text = String((await response.json()).text ?? '').trim();
            if (isOver) return;
            if (text === '') return fail('unheard');
            isOver = true;
            onText?.(text);
        } catch {
            fail('failed');
        }
    };

    navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } }).then((opened) => {
        stream = opened;
        if (isOver || isStopped) return isOver ? release() : fail('unheard');
        const type = ['audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'].find((name) => MediaRecorder.isTypeSupported?.(name));
        recorder = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
        recorder.ondataavailable = (event) => event.data.size > 0 && chunks.push(event.data);
        recorder.onerror = () => fail('failed');
        recorder.onstop = send;
        recorder.start();
        limit = window.setTimeout(stop, LONGEST);
        onStart?.();

        try {
            listenForPause();
        } catch {
            // As above: a tap or the time limit ends it.
        }
    }).catch((error) => fail(['NotAllowedError', 'SecurityError'].includes(error?.name) ? 'blocked' : 'failed'));

    return {
        stop,
        abort() {
            isOver = true;
            sending.abort();
            if (recorder?.state === 'recording') recorder.stop();
            release();
        },
    };
}
