import './bootstrap';
import Alpine from 'alpinejs';

const api = window.axios.create({ baseURL: '/api/v1', headers: { Accept: 'application/json' } });
api.interceptors.request.use((c) => {
    const token = localStorage.getItem('token');
    if (token) c.headers.Authorization = `Bearer ${token}`;
    return c;
});
api.interceptors.response.use(null, (e) => {
    if (e.response?.status === 401) toLogin();
    return Promise.reject(e);
});

const user = () => JSON.parse(localStorage.getItem('user') || 'null');
const toLogin = () => {
    localStorage.removeItem('token');
    location.href = `/login?next=${encodeURIComponent(location.pathname)}`;
};
const needLogin = () => !localStorage.getItem('token') && (toLogin(), true);
const localDate = (days) => new Date(Date.now() + days * 864e5).toLocaleDateString('en-CA');
// Same-origin paths only: `//host` and `/\host` would leave the site.
const safeNext = (next) => {
    try { const u = new URL(next ?? '/', location.origin); return u.origin === location.origin ? u.pathname + u.search + u.hash : '/'; } catch { return '/'; }
};
const signOut = async () => {
    // Revoke on the server first so a copied token stops working too; the local wipe happens even when offline.
    try { await api.post('auth/logout'); } catch {}
    ['token', 'user', 'piggyback'].forEach((k) => localStorage.removeItem(k));
    location.href = '/';
};
Alpine.store('auth', { signedIn: !!localStorage.getItem('token'), signOut });
Alpine.store('shop', { manifest: null, get paused() { return this.manifest?.license_status === 'read_only_locked'; } });
api.get('system/manifest').then(({ data }) => (Alpine.store('shop').manifest = data)).catch(() => {});
const message = (e) => e.response?.data?.error === 'ordering_paused'
    ? 'Online ordering is temporarily paused. You can still track your orders.'
    : e.response?.data?.message ?? 'Something went wrong. Please try again.';

window.money = (v) => '৳' + Number(v ?? 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
window.day = (d) => new Date(`${String(d).slice(0, 10)}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
window.time = (iso) => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

Alpine.store('basket', {
    items: JSON.parse(localStorage.getItem('basket') || '[]'),
    piggyback: JSON.parse(localStorage.getItem('piggyback') || 'null'),
    get count() { return this.items.reduce((n, l) => n + l.qty, 0); },
    get subtotal() { return this.items.reduce((n, l) => n + l.unit * l.qty, 0); },
    add(line) {
        const found = this.items.find((l) => l.key === line.key);
        found ? found.qty++ : this.items.push({ ...line, qty: 1 });
        this.save();
    },
    change(key, by) {
        const l = this.items.find((x) => x.key === key);
        l.qty += by;
        this.items = this.items.filter((x) => x.qty > 0);
        this.save();
    },
    clear() { this.items = []; this.piggyback = null; this.save(); },
    save() {
        localStorage.setItem('basket', JSON.stringify(this.items));
        localStorage.setItem('piggyback', JSON.stringify(this.piggyback));
    },
});

Alpine.data('login', () => ({
    phone: '', code: '', sent: false, busy: false, error: '',
    async send() {
        this.busy = true; this.error = '';
        try { await api.post('auth/otp', { phone: this.phone }); this.sent = true; } catch (e) { this.error = message(e); }
        this.busy = false;
    },
    async verify() {
        this.busy = true; this.error = '';
        try {
            const { data } = await api.post('auth/otp/verify', { phone: this.phone, code: this.code });
            localStorage.setItem('token', data.token);
            localStorage.setItem('user', JSON.stringify(data.user));
            location.href = safeNext(new URLSearchParams(location.search).get('next'));
        } catch (e) { this.error = message(e); this.busy = false; }
    },
}));

Alpine.data('home', () => ({
    tab: 'order', items: [], me: null, brand: 'All', q: '', builder: null, loading: true, busy: false, error: '',
    plan: { days: 30, picks: [], start: localDate(2) },
    tomorrow: localDate(1),

    async init() {
        await this.loadMenu();
        if (localStorage.getItem('token')) this.me = (await api.get('me')).data;
        setInterval(() => document.visibilityState === 'visible' && this.loadMenu(), 20000);
    },
    async loadMenu() {
        try { this.items = (await api.get('menu/availability')).data.items ?? []; } catch (e) { this.error = message(e); }
        this.loading = false;
    },
    get brands() { return [...new Set(this.items.map((i) => i.brand))]; },
    get shown() {
        const q = this.q.trim().toLowerCase();
        return this.items.filter((i) => (this.brand === 'All' || i.brand === this.brand) && (!q || i.name.toLowerCase().includes(q)));
    },
    qty(i) { return Alpine.store('basket').items.find((l) => l.key === `${i.menu_item_id}`)?.qty ?? 0; },
    badge(i) { return i.sold_out ? 'Sold Out' : i.remaining_qty <= 5 ? `Only ${i.remaining_qty} left` : ''; },
    pct(d) { return Math.round((window.STORE.discounts[d] ?? 0) * 100) + '%'; },
    get smartPrompt() { return this.me?.lunch_orders_this_week >= 3 && !this.me.subscriptions.some((s) => s.status === 'active'); },
    usePiggyback() {
        const b = Alpine.store('basket');
        b.piggyback = b.piggyback ? null : this.me.piggyback.subscription_calendar_id;
        b.save();
    },

    add(i) {
        if (!i.combo_groups.length) return Alpine.store('basket').add({ key: `${i.menu_item_id}`, menu_item_id: i.menu_item_id, name: i.name, brand: i.brand, unit: +i.price, combo_option_ids: [] });
        this.builder = { item: i, picks: Object.fromEntries(i.combo_groups.map((g) => [g.combo_group_id, []])) };
    },
    picked(g, o) { return this.builder.picks[g.combo_group_id].includes(o.combo_option_id); },
    toggle(g, o) {
        const p = this.builder.picks[g.combo_group_id];
        if (p.includes(o.combo_option_id)) p.splice(p.indexOf(o.combo_option_id), 1);
        else if (g.max === 1) p.splice(0, 1, o.combo_option_id);
        else if (p.length < g.max) p.push(o.combo_option_id);
    },
    get chosen() { return this.builder.item.combo_groups.flatMap((g) => g.options.filter((o) => this.picked(g, o))); },
    get totals() {
        const i = this.builder.item, c = this.chosen;
        return {
            price: +i.price + c.reduce((n, o) => n + +o.extra_price, 0),
            kcal: (i.kcal ?? 0) + c.reduce((n, o) => n + (o.kcal ?? 0), 0),
            protein: Math.round((i.protein_g ?? 0) + c.reduce((n, o) => n + (o.protein_g ?? 0), 0)),
        };
    },
    get comboOk() { return this.builder.item.combo_groups.every((g) => this.builder.picks[g.combo_group_id].length >= g.min); },
    addCombo() {
        const i = this.builder.item, ids = this.chosen.map((o) => o.combo_option_id).sort((a, b) => a - b);
        Alpine.store('basket').add({ key: `${i.menu_item_id}:${ids}`, menu_item_id: i.menu_item_id, name: i.name, brand: i.brand,
            summary: this.chosen.map((o) => o.name).join(', '), unit: this.totals.price, combo_option_ids: ids });
        this.builder = null;
    },

    get planDishes() {
        const brand = this.items.find((i) => i.menu_item_id === this.plan.picks[0])?.virtual_brand_id;
        return this.items.filter((i) => !i.combo_groups.length && (!brand || i.virtual_brand_id === brand));
    },
    togglePlanDish(i) {
        const p = this.plan.picks;
        p.includes(i.menu_item_id) ? p.splice(p.indexOf(i.menu_item_id), 1) : p.length < 7 && p.push(i.menu_item_id);
    },
    get planPrice() {
        const prices = this.plan.picks.map((id) => +this.items.find((i) => i.menu_item_id === id).price);
        const full = Array.from({ length: this.plan.days }, (_, d) => prices[d % prices.length]).reduce((a, b) => a + b, 0);
        return { full, total: Math.round(full * (1 - (window.STORE.discounts[this.plan.days] ?? 0)) * 100) / 100 };
    },
    async createPlan() {
        if (needLogin()) return;
        this.busy = true; this.error = '';
        try {
            const { data } = await api.post('subscriptions', { menu_item_ids: this.plan.picks, plan_days: this.plan.days, plan_type: 'lunch', start_date: this.plan.start });
            location.href = `/plans/${data.subscription_id}`;
        } catch (e) { this.error = message(e); this.busy = false; }
    },
}));

Alpine.data('checkout', () => ({
    zones: [], zone: null, lat: null, lng: null, pay: 'cod', mfsMode: null, mfs: null, trx: '', last4: '', busy: false, error: '',
    async init() {
        if (needLogin()) return;
        try {
            const [m, z] = await Promise.all([api.get('system/manifest'), api.get('delivery-zones')]);
            this.mfsMode = m.data.mfs_mode;
            Alpine.store('shop').manifest = m.data;
            this.zones = z.data.zones;
            this.zone = this.zones[0]?.id ?? null;
        } catch (e) { this.error = message(e); }
    },
    get fee() {
        return Alpine.store('basket').piggyback ? 0 : +(this.zones.find((z) => z.id === this.zone)?.base_fee ?? 0);
    },
    locate() {
        if (!navigator.geolocation) return (this.error = 'Location is not available on this device.');
        navigator.geolocation.getCurrentPosition(
            (p) => { this.lat = p.coords.latitude; this.lng = p.coords.longitude; this.error = ''; },
            () => (this.error = 'Allow location access so the rider can find you.'),
            { enableHighAccuracy: true, timeout: 15000 },
        );
    },
    async place() {
        const b = Alpine.store('basket');
        this.busy = true; this.error = '';
        try {
            const { data } = await api.post('orders', {
                items: b.items.map((l) => ({ menu_item_id: l.menu_item_id, qty: l.qty, combo_option_ids: l.combo_option_ids })),
                payment_method: this.pay, delivery_zone_id: this.zone, drop_lat: this.lat, drop_lng: this.lng,
                subscription_calendar_id: b.piggyback,
            });
            b.clear();
            if (this.pay === 'cod') return (location.href = `/orders/${data.order_id}`);
            const res = await api.post('checkout/mfs', { order_id: data.order_id, provider: this.pay, phone: user().phone });
            this.mfs = { ...res.data, order_id: data.order_id };
        } catch (e) { this.error = message(e); }
        this.busy = false;
    },
    async submitTrx() {
        this.busy = true; this.error = '';
        try {
            await api.post(`payments/${this.mfs.payment_id}/trxid`, { phone: user().phone, trx_id: this.trx.toUpperCase(), sender_last4: this.last4 });
            location.href = `/orders/${this.mfs.order_id}`;
        } catch (e) { this.error = message(e); this.busy = false; }
    },
}));

Alpine.data('tracker', (id) => ({
    id, t: null, error: '', map: null, rider: null, timer: null, google: null,
    steps: [['placed', 'Order placed'], ['accepted', 'Accepted'], ['ready', 'Ready'], ['picked_up', 'On the way'], ['delivered', 'Delivered']],
    canNotify: 'PushManager' in window && 'serviceWorker' in navigator && window.Notification?.permission === 'default',

    init() {
        if (needLogin()) return;
        this.poll();
        document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.poll());
    },
    async poll() {
        clearTimeout(this.timer);
        try {
            this.t = (await api.get(`orders/${this.id}/tracking`)).data;
            this.error = '';
        } catch (e) { this.error = message(e); }
        const live = this.t?.status === 'out_for_delivery';
        if (live) this.$nextTick(() => this.plot());
        if (!['delivered', 'cancelled', 'voided'].includes(this.t?.status) && document.visibilityState === 'visible') {
            this.timer = setTimeout(() => this.poll(), live ? 7000 : 20000);
        }
    },
    async plot() {
        if (this.t.maps_provider === 'google' && window.STORE.googleMapsKey && this.google !== false) {
            try { return await this.plotGoogle(); } catch { this.google = false; } // key or network failure: fall back to OSM
        }
        const L = (await import('leaflet')).default;
        await import('leaflet/dist/leaflet.css');
        const at = this.t.rider_location, drop = this.t.drop;
        if (!this.map) {
            this.map = L.map(this.$refs.map).setView(at ? [at.lat, at.lng] : drop ? [drop.lat, drop.lng] : [23.78, 90.4], 15);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(this.map);
            if (drop) L.circleMarker([drop.lat, drop.lng], { radius: 8, color: '#b91c1c' }).addTo(this.map).bindTooltip('You');
            if (drop && at) this.map.fitBounds([[drop.lat, drop.lng], [at.lat, at.lng]], { padding: [40, 40] });
        }
        if (!at) return;
        this.rider ??= L.circleMarker([at.lat, at.lng], { radius: 10, color: '#15803d', fillOpacity: 0.9 }).addTo(this.map).bindTooltip('Rider');
        this.rider.setLatLng([at.lat, at.lng]);
        if (!this.map.getBounds().contains([at.lat, at.lng])) this.map.panTo([at.lat, at.lng]);
    },
    async plotGoogle() {
        window.google?.maps || await new Promise((ok, fail) => {
            const s = Object.assign(document.createElement('script'), { src: `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(window.STORE.googleMapsKey)}`, onload: ok, onerror: fail });
            document.head.append(s);
        });
        const g = window.google.maps, pt = (p) => p && { lat: p.lat, lng: p.lng };
        const at = pt(this.t.rider_location), drop = pt(this.t.drop);
        if (!this.map) {
            this.map = new g.Map(this.$refs.map, { center: at ?? drop ?? { lat: 23.78, lng: 90.4 }, zoom: 15, disableDefaultUI: true, zoomControl: true });
            this.google = true;
            if (drop) new g.Marker({ position: drop, map: this.map, title: 'You' });
        }
        if (!at) return;
        this.rider ??= new g.Marker({ map: this.map, title: 'Rider', label: '🛵' });
        this.rider.setPosition(at);
        if (!this.map.getBounds()?.contains(at)) this.map.panTo(at);
    },
    async notify() {
        try {
            const key = (await api.get('push/vapid-key')).data.public_key;
            if (!key || (await Notification.requestPermission()) !== 'granted') return (this.canNotify = false);
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
            await api.post('push/subscribe', sub.toJSON());
        } catch { this.error = 'Notifications could not be turned on. We will text you instead.'; }
        this.canNotify = false;
    },
}));

Alpine.data('plan', (id) => ({
    data: null, sel: null, swapTo: '', busy: false, error: '',
    init() { needLogin() || this.load(); },
    async load() {
        try { this.data = (await api.get(`subscriptions/${id}/calendar`)).data; } catch (e) { this.error = message(e); }
    },
    editable(d) { return ['scheduled', 'swapped'].includes(d.status) && new Date() < new Date(d.editable_until); },
    dish(d) {
        const itemId = d.menu?.[0]?.menu_item_id;
        return this.data.swap_options.find((o) => o.id === itemId)?.name ?? `#${itemId}`;
    },
    select(d) { this.sel = d; this.swapTo = ''; this.error = ''; },
    async act(action) {
        this.busy = true; this.error = '';
        try {
            await api.patch(`subscriptions/${id}/calendar/${this.sel.date.slice(0, 10)}`, { action, menu_item_id: action === 'swap' ? this.swapTo : null });
            this.sel = null;
            await this.load();
        } catch (e) { this.error = message(e); }
        this.busy = false;
    },
}));

window.Alpine = Alpine;
Alpine.start();

if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js');
