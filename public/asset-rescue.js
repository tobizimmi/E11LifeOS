// When styles or scripts of the build do not arrive (seen on an iPad), the page throws away the kept files and
// loads once more. A file of its own outside the build, so that it needs nothing from there.
window.addEventListener('error', async function (event) {
    var source = event.target && (event.target.href || event.target.src);
    if (!source || String(source).indexOf('/build/') === -1 || !/^(LINK|SCRIPT)$/.test(event.target.tagName) || !navigator.onLine) return;
    try {
        if (Date.now() - Number(sessionStorage.getItem('e11-asset-rescue') || 0) < 60000) return;
        sessionStorage.setItem('e11-asset-rescue', Date.now());
        var names = await caches.keys();
        await Promise.all(names.filter(function (name) { return name.indexOf('e11lifeos-assets-') === 0; }).map(function (name) { return caches.delete(name); }));
    } catch (error) {
        if (!sessionStorage.getItem('e11-asset-rescue')) return;
    }
    window.location.reload();
}, true);
