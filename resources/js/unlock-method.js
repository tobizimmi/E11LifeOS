/**
 * How this device confirms a passkey: 'face' (Face ID), 'touch' (Touch ID), 'hello' (Windows Hello) or
 * 'passkey' where it cannot be told. The browser never says it, so it follows from the device: iPhones
 * with a home button have the old, wider screen; iPads come with either and pose as a Mac with touch.
 */
export function unlockMethod(navigator, screen) {
    const agent = navigator.userAgent;

    if (/iPhone/.test(agent)) {
        const [short, long] = [screen.width, screen.height].sort((a, b) => a - b);

        return long / short > 2 ? 'face' : 'touch';
    }

    if (/Macintosh/.test(agent) && !(navigator.maxTouchPoints > 1)) {
        return 'touch';
    }

    return /Windows/.test(agent) ? 'hello' : 'passkey';
}
