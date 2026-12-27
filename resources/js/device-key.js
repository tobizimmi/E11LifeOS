/**
 * The key of this browser for the protected areas (server: App\Support\Security\DeviceKey). The private
 * half is created as "not extractable" and lives in IndexedDB: it can sign, but no script can read it.
 */
const STORE = 'keys';
const ALGORITHM = { name: 'ECDSA', namedCurve: 'P-256' };

const wait = (request) => new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
});

async function store(mode, work) {
    const open = indexedDB.open('e11lifeos-device', 1);
    open.onupgradeneeded = () => open.result.createObjectStore(STORE);
    const database = await wait(open);

    try {
        return await wait(work(database.transaction(STORE, mode).objectStore(STORE)));
    } finally {
        database.close();
    }
}

const base64 = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer)));

/** A new key. It takes the place of the old one only with keep(), once the server took it. */
export async function createDeviceKey(slot) {
    const pair = await crypto.subtle.generateKey(ALGORITHM, false, ['sign', 'verify']);
    const publicKey = base64(await crypto.subtle.exportKey('spki', pair.publicKey));
    // Fails here already where the browser cannot store keys.
    await store('readwrite', (keys) => keys.put(pair.privateKey, `${slot}:new`));

    return {
        publicKey,
        async keep() {
            await store('readwrite', (keys) => keys.put(pair.privateKey, slot));
            await store('readwrite', (keys) => keys.delete(`${slot}:new`)).catch(() => {});

            // Asks the browser not to clear it when space runs low; Firefox would show a question.
            if (!/Firefox/.test(navigator.userAgent)) {
                navigator.storage?.persist?.().catch(() => {});
            }
        },
    };
}

/** Signs the challenge of the server; null when this browser has no key. */
export async function signWithDeviceKey(slot, challenge) {
    const key = await store('readonly', (keys) => keys.get(slot)).catch(() => null);

    if (!key) {
        return null;
    }

    return base64(await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, new TextEncoder().encode(`e11lifeos-device|${challenge}`)));
}
