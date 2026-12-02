import { animate } from 'motion';

const reduced = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? true;

/** Popup nở ra từ mũi nhọn, tooltip hiện mờ dần; chỉ chạm DOM popup/tooltip, không đụng canvas hay tile. */
export function initLeafletMotion(map) {
    map.on('popupopen', (e) => {
        const el = e.popup.getElement()?.querySelector('.leaflet-popup-content-wrapper');
        if (!el || reduced()) return;
        el.style.transformOrigin = '50% 100%';
        animate(el, { scale: [0.92, 1], opacity: [0, 1] }, { type: 'spring', stiffness: 420, damping: 30 });
    });
    map.on('tooltipopen', (e) => {
        const el = e.tooltip.getElement();
        if (!el || reduced()) return;
        animate(el.firstElementChild ?? el, { opacity: [0, 1] }, { duration: 0.12 });
    });
}
