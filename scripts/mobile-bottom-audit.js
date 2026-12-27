/**
 * Mobile Bottom-Nav Clipping Audit Script (Rahima Enterprise ERP)
 *
 * Paste into DevTools Console at 390x844 or 360x640.
 * Scrolls to the very bottom of the page and prints PASS/FAIL with the exact gap in px
 * between the lowest visible content element and the top of the bottom nav / FAB / sticky bar.
 */
(function erpMobileBottomAudit() {
    const se = document.scrollingElement || document.documentElement;
    window.scrollTo({ top: se.scrollHeight, behavior: 'instant' });

    const nav = document.querySelector('.erp-mobile-bottom-nav');
    const navRect = nav && getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect() : null;
    const fab = nav ? nav.querySelector('.erp-mobile-nav-center, .is-plus, [data-fab]') : null;
    const fabRect = fab && getComputedStyle(fab).display !== 'none' ? fab.getBoundingClientRect() : null;

    const stickyBar = document.querySelector('.erp-ov-sticky-primary');
    const stickyRect = stickyBar && getComputedStyle(stickyBar).display !== 'none' && getComputedStyle(stickyBar).position === 'fixed'
        ? stickyBar.getBoundingClientRect()
        : null;

    const obstructionTops = [navRect?.top, fabRect?.top, stickyRect?.top].filter((v) => typeof v === 'number' && v > 0);
    const obstructionTop = obstructionTops.length > 0 ? Math.min(...obstructionTops) : window.innerHeight;

    const main = document.querySelector('.fi-main') || document.body;
    const candidates = Array.from(main.querySelectorAll(
        '.erp-usr-card, .erp-ord-row, .erp-allin-row, .erp-stk-row, .erp-exp-card, .erp-notif-row, .erp-ov-card, .erp-profile-signout-wrap, .fi-form-actions, .fi-wi-stats-overview, .fi-section, .fi-ta-ctn, .erp-report-export-card, .erp-cust-row, .erp-cat-card, .erp-mod-row, article, tr'
    )).filter((el) => {
        if (el.closest('.erp-mobile-bottom-nav') || el.closest('.fi-sidebar') || el.closest('.fi-topbar')) return false;
        const cs = getComputedStyle(el);
        if (cs.display === 'none' || cs.visibility === 'hidden' || cs.position === 'fixed') return false;
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0;
    });

    let lastEl = null;
    let maxBottom = -Infinity;
    for (const el of candidates) {
        const b = el.getBoundingClientRect().bottom;
        if (b > maxBottom) {
            maxBottom = b;
            lastEl = el;
        }
    }

    const gapPx = maxBottom > -Infinity ? Math.round(obstructionTop - maxBottom) : 0;
    const status = gapPx >= 4 ? 'PASS' : 'FAIL';
    const result = {
        path: window.location.pathname + window.location.search,
        viewport: window.innerWidth + 'x' + window.innerHeight,
        status,
        gapPx,
        lastElementBottom: Math.round(maxBottom),
        obstructionTop: Math.round(obstructionTop),
        scrollHeight: Math.round(se.scrollHeight),
        visibleHeight: window.innerHeight,
        fiMainPaddingBottom: getComputedStyle(main).paddingBottom,
        lastElementTag: lastEl ? (lastEl.tagName.toLowerCase() + (lastEl.className ? '.' + String(lastEl.className).trim().split(/\s+/).slice(0, 2).join('.') : '')) : 'none',
    };

    console.log(`[ERP BOTTOM AUDIT] ${result.status} | gap=${result.gapPx}px | ${result.path} (${result.viewport})`, result);
    return result;
})();
