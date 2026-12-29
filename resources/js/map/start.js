// Starts the page: buttons, the back button, and the map.
function sizeRoot() { root.style.setProperty('--nm-top', `${Math.round(root.getBoundingClientRect().top + window.scrollY)}px`); }

/** ISPGrid keeps a copy of a page that is left and shows it again on Back or Forward. It must be the page as it was before the map was drawn. */
function leavePage() {
    map?.remove();
    map = null;
    root.className = firstClass;
    root.innerHTML = firstContent;
}

function startPage() {
    root.querySelectorAll('[data-icon]').forEach(item => item.prepend(icon(item.dataset.icon)));
    root.querySelector('#nm-add')?.addEventListener('click', addDialog);
    root.querySelector('#nm-breaks')?.addEventListener('click', () => ui.mode?.type === 'cut' ? closeCard() : startCuts());
    root.querySelector('#nm-names').addEventListener('click', () => { ui.names = !ui.names; draw(); });
    // A tap beside the window closes it.
    dialogBox.addEventListener('click', event => { if (event.target === dialogBox) closeDialog(); });
    document.addEventListener('livewire:navigating', leavePage, {once: true});
    listen(window, 'popstate', followAddress);
    listen(window, 'resize', sizeRoot);
    listen(document, 'keydown', event => {
        if (event.key !== 'Escape' || dialogBox.open || event.defaultPrevented) return;
        if (root.querySelector('.nm-more .nm-menu')) return closeMore();
        if (!networkMenu.hidden || !results.hidden) { const back = networkMenu.hidden ? search : switcher; closeMenus(); return back.focus(); }
        if (ui.sel) return choose(null);
        if (ui.page) return goBack();
        if (ui.mode) return stopMode();
        if (ui.card || ui.trace) closeCard();
    });
    let phone = isPhone();
    const width = new ResizeObserver(() => {
        if (!root.isConnected) return width.disconnect();
        if (phone !== isPhone()) { phone = isPhone(); drawPage(); } else drawWires();
    });
    width.observe(pageBox);
    // Messages stand above the card on a phone.
    new ResizeObserver(() => root.style.setProperty('--nm-card', `${cardBox.offsetHeight}px`)).observe(cardBox);
}

(async () => {
    sizeRoot();
    startPicker();
    startPage();
    if (typeof L === 'undefined') return toast('The map could not load. Check your connection and open the page again.', {bad: true});
    startMap();
    await attempt(async () => {
        await reload();
        const address = new URLSearchParams(window.location.search), asked = address.get('network'), page = pageInAddress(), account = Number(address.get('account'));
        openNetwork(byId(graph.networks, asked) ? asked : null);
        if (page && HAS_PAGE.includes(placeOf(page)?.kind)) { openPage(page); map.setView(point(placeOf(page)), 18, {animate: false}); }
        if (!account || !canEdit || !canSeeCustomers) return;
        const customer = await $wire.customer(account);
        returnTo = customer.return_url;
        startPlace('customer', customer);
        if (customer.place) map.setView(point(customer.place), 18, {animate: false});
    });
})();
