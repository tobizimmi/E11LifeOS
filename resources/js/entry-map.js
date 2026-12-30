/**
 * Map view of a collection: one pin per entry with an address, tapping it opens the entry. Leaflet is
 * loaded only here; the pins come from the data-pins attribute, which Livewire keeps up to date.
 */
const COLOURS = { gray: '#6b7280', blue: '#2563eb', green: '#16a34a', yellow: '#ca8a04', orange: '#ea580c', red: '#dc2626', purple: '#7c3aed', pink: '#db2777' };

const symbol = (L, icon) => {
    const element = document.createElement('span');
    element.textContent = icon;
    element.className = 'flex h-8 w-8 items-center justify-center rounded-full bg-white text-base shadow-md ring-1 ring-black/10';

    return L.divIcon({ html: element, className: '', iconSize: [32, 32], iconAnchor: [16, 16] });
};

export default () => {
    // Leaflet objects stay outside Alpine's reactivity (proxies break them).
    let L = null;
    let map = null;
    let layer = null;
    let fitted = 0;
    let near = '';

    return {
        failed: false,

        async init() {
            try {
                L = (await import('leaflet')).default;
            } catch {
                this.failed = true;

                return;
            }

            map = L.map(this.$refs.map, { scrollWheelZoom: false }).setView([51.16, 10.45], 5);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
                maxZoom: 19,
                referrerPolicy: 'strict-origin',
            }).addTo(map);
            layer = L.layerGroup().addTo(map);
            map.on('mousedown focus', () => map.scrollWheelZoom.enable());
            this.$refs.map.addEventListener('mouseleave', () => map.scrollWheelZoom.disable());
            this.observer = new MutationObserver(() => this.draw());
            this.observer.observe(this.$refs.data, { attributes: true });
            setTimeout(() => {
                map?.invalidateSize();
                this.draw();
            }, 100);
        },

        destroy() {
            this.observer?.disconnect();
            map?.remove();
            map = null;
        },

        draw() {
            if (!map) {
                return;
            }

            const pins = JSON.parse(this.$refs.data.dataset.pins || '[]');
            layer.clearLayers();

            for (const pin of pins) {
                // Places carry the symbol of their category, entries of a collection its colour.
                const marker = pin.icon ? L.marker([pin.lat, pin.lng], { icon: symbol(L, pin.icon), title: pin.title }) : L.circleMarker([pin.lat, pin.lng], { radius: 9, weight: 2, color: '#ffffff', fillColor: COLOURS[pin.color] ?? '#4f46e5', fillOpacity: 1 });
                const label = document.createElement('span');
                label.textContent = pin.title;
                marker.bindTooltip(label, { direction: 'top', offset: [0, -8] });
                marker.on('click', () => this.$wire.openEntry(pin.id));
                marker.addTo(layer);
            }

            const here = JSON.parse(this.$refs.data.dataset.here || '[]');

            if (here.length === 2) {
                L.circleMarker(here, { radius: 8, weight: 3, color: '#ffffff', fillColor: '#0a84ff', fillOpacity: 1, interactive: false }).addTo(layer);

                // Asked for "near me": show the surroundings instead of everything.
                if (near !== here.join()) {
                    near = here.join();
                    fitted = pins.length;
                    map.setView(here, 13, { animate: false });
                }
            }

            // Follow the pins while they arrive, but leave the map alone afterwards.
            if (pins.length > 0 && pins.length !== fitted && here.length !== 2) {
                fitted = pins.length;
                map.fitBounds(L.latLngBounds(pins.map((pin) => [pin.lat, pin.lng])), { padding: [40, 40], maxZoom: 14, animate: false });
            }
        },
    };
};
