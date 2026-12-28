    const switcher = root.querySelector('#nm-switch'), networkMenu = root.querySelector('#nm-networks'), networkEdit = root.querySelector('#nm-network-edit'), emptyNote = root.querySelector('#nm-empty'), results = root.querySelector('#nm-results');
    const DETAIL_ZOOM = 16;
    let currentNetwork = null;
    const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;
    const listNames = names => names.length < 3 ? names.join(' and ') : `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
    const sortedNetworks = () => [...graph.networks].sort((a, b) => String(a.name).localeCompare(String(b.name)));
    const networkName = id => id === null ? 'Full network' : byId(graph.networks, id)?.name ?? 'Unknown network';
    const crossingNetworks = cable => NetworkView.cableNetworks(graph, cable).map(networkName);

    /** What a network holds. Staff who may not see customers are not told how many there are. */
    function networkSummary(id) {
        const {pops, customers} = NetworkView.counts(graph, id, canSeeCustomers);
        if (id === null) return [plural(graph.networks.length, 'network'), customers === null ? null : plural(customers, 'customer')].filter(Boolean).join(', ');
        if (customers !== null && !graph.places.some(place => Number(place.network_id) === id)) return 'Empty';
        return [plural(pops, 'POP'), customers === null ? null : plural(customers, 'customer')].filter(Boolean).join(', ');
    }

    function renderHeader() {
        root.querySelector('#nm-network').textContent = networkName(currentNetwork);
        root.querySelector('#nm-counts').textContent = networkSummary(currentNetwork);
        if (networkEdit) networkEdit.hidden = currentNetwork === null;
        const empty = !graph.places.some(place => currentNetwork === null || Number(place.network_id) === currentNetwork);
        emptyNote.hidden = !empty || mode !== 'select' || !panel.hidden;
        if (emptyNote.hidden) return;
        emptyNote.replaceChildren(node('strong', !canSeeCustomers ? 'No equipment to show here' : currentNetwork === null ? 'Nothing on the map yet' : `Nothing in ${networkName(currentNetwork)} yet`),
            node('span', canEdit ? canSeeCustomers ? 'Add its first POP or pole to begin.' : 'You can add a POP or pole.' : 'Someone with edit permission can add equipment.'));
        if (canEdit) emptyNote.append(button('Add equipment', () => root.querySelector('[data-mode=add]').click()));
    }

    /** Fits the map to some points, leaving room for the sheet, the tools and the network names. */
    function fitTo(points, maxZoom = 18) {
        if (!points.length) return;
        const phone = root.clientWidth <= 760, open = !panel.hidden;
        const top = currentNetwork === null && !open ? 90 : 45;
        map.fitBounds(points, {maxZoom, paddingTopLeft: [55, top], paddingBottomRight: [open && !phone ? panel.offsetWidth + 35 : 45, phone ? (open ? panel.offsetHeight + 115 : 135) : 95]});
    }
    function fitNetwork() {
        const ends = NetworkView.exits(graph, currentNetwork).map(exit => exit.placeId);
        fitTo(graph.places.filter(place => currentNetwork === null || Number(place.network_id) === currentNetwork || ends.includes(Number(place.id))).map(point));
    }

    function rememberNetwork() {
        const address = new URL(window.location.href);
        if (currentNetwork === null) address.searchParams.delete('network'); else address.searchParams.set('network', currentNetwork);
        window.history.replaceState(window.history.state, '', address);
    }

    /** Opens one network, or the Full network for null. A drawing, a simulated cut and an open form are kept. */
    function openNetwork(id, {fit = true} = {}) {
        currentNetwork = id === null ? null : Number(id);
        closeMenus();
        if (['details', 'trace'].includes(panel.dataset.kind)) { panel.hidden = true; reopen.hidden = true; }
        trace = null;
        rememberNetwork();
        render();
        if (panel.dataset.kind === 'cut' && simulation) { const closed = panel.hidden; showSimulation(); panel.hidden = closed; reopen.hidden = !closed; }
        if (fit) fitNetwork();
    }

    /** After fresh data: the open network may have been deleted by someone else. */
    function checkOpenNetwork() {
        if (currentNetwork === null || byId(graph.networks, currentNetwork)) return;
        currentNetwork = null;
        rememberNetwork();
        // Waits for the message of the change that is being saved, so both are shown.
        setTimeout(() => currentNetwork === null && notify(`${message.hidden ? '' : `${message.textContent} `}This network was deleted. Showing Full network.`));
    }

    function closeMenus() { networkMenu.hidden = true; results.hidden = true; switcher.setAttribute('aria-expanded', 'false'); }
    function openNetworkMenu() {
        if (!graph) return;
        closeMenus();
        const row = id => {
            const item = node('button'); item.type = 'button'; item.append(node('b', networkName(id)), node('small', id === null ? 'Every network together' : networkSummary(id)));
            item.setAttribute('aria-current', String(currentNetwork === id)); item.addEventListener('click', () => { openNetwork(id); switcher.focus(); }); return item;
        };
        networkMenu.replaceChildren(row(null), ...sortedNetworks().map(network => row(Number(network.id))));
        if (canEdit) networkMenu.append(button('+ New network', () => { closeMenus(); networkForm(); }, 'nm-new'));
        networkMenu.hidden = false;
        switcher.setAttribute('aria-expanded', 'true');
        networkMenu.querySelector('[aria-current=true]').focus();
    }
    switcher.addEventListener('click', () => networkMenu.hidden ? openNetworkMenu() : closeMenus());
    networkEdit?.addEventListener('click', () => networkForm(byId(graph.networks, currentNetwork)));
    root.addEventListener('keydown', event => { if (event.key !== 'Escape') return; const back = !networkMenu.hidden ? switcher : !results.hidden ? search : null; if (back) { closeMenus(); back.focus(); } });
    root.addEventListener('pointerdown', event => { if (!event.target.closest('.nm-header')) closeMenus(); });

    const found = (title, note, choose) => { const item = node('button'); item.type = 'button'; item.append(node('b', title), node('small', note)); item.addEventListener('click', choose); return item; };
    function searchMap() {
        if (!graph) return;
        const {here, other} = NetworkView.search(graph, search.value, currentNetwork);
        networkMenu.hidden = true;
        switcher.setAttribute('aria-expanded', 'false');
        results.hidden = !search.value.trim();
        const rows = list => list.slice(0, 10).map(result => found(result.item.name, `${result.type === 'cable' ? 'Cable' : kindNames[result.item.kind] ?? result.item.kind} in ${listNames(result.networkIds.map(networkName))}`, () => openResult(result)));
        results.replaceChildren(...rows(here));
        if (other.length) results.append(node('p', 'In other networks'), ...rows(other));
        if (!here.length && !other.length) results.append(node('p', 'No matching equipment.'));
    }
    function openResult({type, item, networkIds}) {
        closeMenus();
        if (currentNetwork !== null && networkIds.length && !networkIds.includes(currentNetwork)) openNetwork(networkIds[0], {fit: false});
        if (type === 'place') map.setView(point(item), 18, {animate: false}); else fitTo(cablePoints(item));
        // While a cable is drawn, a result only moves the map, so the drawing is not lost.
        if (!drawing) { if (type === 'place') { placePanel(item); keepVisible(point(item)); } else { cablePanel(item); fitTo(cablePoints(item)); } }
    }
    search.addEventListener('input', searchMap);
    search.addEventListener('focus', searchMap);

    /** The network to put equipment in. Not asked while there is only one. */
    function fillNetworks(select, wanted) {
        select.parentElement.hidden = graph.networks.length < 2;
        const known = byId(graph.networks, wanted);
        // Never falls back to another network by itself: the person chooses again.
        replaceChoices(select, [...(known ? [] : [['', 'Choose a network']]), ...sortedNetworks().map(network => [network.id, network.name])]);
        select.value = known ? String(known.id) : '';
    }
    function networkChoice(wanted) {
        const select = choose('Network', []);
        select.dataset.networks = '';
        fillNetworks(select, wanted);
        return select;
    }
    async function refreshNetworks() {
        try { await reload(); } catch (error) { return; }
        panel.querySelectorAll('[data-networks]').forEach(select => fillNetworks(select, select.value));
    }

    function movePanel(place) {
        if (place.mounted_on_id) { panel.append(node('p', `Follows ${byId(graph.places, place.mounted_on_id)?.name ?? 'its pole'}`, 'quiet')); return; }
        if (!canEdit || graph.networks.length < 2) return;
        const select = networkChoice(Number(place.network_id));
        const move = button('Move to this network', () => handle(async () => {
            await send('movePlace', Number(place.id), Number(select.value), Number(place.revision));
            await reload();
            placePanel(byId(graph.places, place.id));
            notify(`${place.name} moved to ${networkName(Number(byId(graph.places, place.id).network_id))}.`);
        }));
        const update = () => { move.disabled = Number(select.value) === Number(place.network_id); };
        select.addEventListener('change', update);
        update();
        panel.append(node('p', 'Its cables stay connected.', 'quiet'), move);
    }

    /** Customers a cut concerns, marked as on the map, under their network when there are several. */
    function customerList(ids, mark) {
        const list = names => { const items = node('ul', null, 'nm-customers'); names.forEach(name => { const item = node('li'); item.append(node('i', null, `nm-dot ${mark}`), name); items.append(item); }); return items; };
        NetworkView.group(graph, ids).forEach(({network, placeIds}) => {
            if (graph.networks.length > 1) { const title = node('h4', `${network.name} `); title.append(node('span', String(placeIds.length), 'nm-count')); panel.append(title); }
            panel.append(list(placeIds.map(id => byId(graph.places, id).name)));
        });
        const unknown = ids.filter(id => !byId(graph.places, id));
        if (unknown.length) panel.append(list(unknown.map(() => 'Customer unavailable')));
    }
    function outsideNote(ids) {
        if (currentNetwork === null) return;
        const outside = NetworkView.group(graph, [...new Set(ids)]).filter(entry => Number(entry.network.id) !== currentNetwork), count = outside.reduce((sum, entry) => sum + entry.placeIds.length, 0);
        if (count) panel.append(node('p', `${count} of these ${count === 1 ? 'is' : 'are'} in ${listNames(outside.map(entry => entry.network.name))}, outside the network you have open.`, 'notice'), button('Show Full network', () => openNetwork(null)));
    }

    /** Moves the map just enough to keep a spot clear of the open sheet and the tools. */
    function keepVisible(spot) {
        const phone = root.clientWidth <= 760;
        map.panInside(spot, {paddingTopLeft: [50, 70], paddingBottomRight: phone ? [50, panel.offsetHeight + 125] : [panel.offsetWidth + 50, 110]});
    }

    /** While the network form covers a drawing, a new location or a cut, taps on the map wait. */
    const paused = () => resume !== null && !panel.hidden && mode !== 'select';

    /** Sets the open sheet aside, with what was typed in it, and returns how to bring it back. */
    function setSheetAside() {
        if (resume) resume();
        const kept = {nodes: [...panel.childNodes], kind: panel.dataset.kind ?? '', compact: panel.classList.contains('compact'), hidden: panel.hidden, closed: reopen.hidden, spot: addSpot, mode, drawing};
        return () => {
            resume = null;
            const same = mode === kept.mode && drawing === kept.drawing;
            panel.hidden = !same || kept.hidden;
            reopen.hidden = !same || kept.closed;
            if (same) {
                panel.replaceChildren(...kept.nodes);
                panel.dataset.kind = kept.kind;
                panel.classList.toggle('compact', kept.compact);
                addSpot = kept.spot;
                panel.querySelectorAll('[data-networks]').forEach(select => fillNetworks(select, select.value));
            }
            drawDraft();
            renderHeader();
        };
    }

    function networkForm(network = null) {
        const back = setSheetAside();
        show(network ? 'Edit network' : 'New network', 'network');
        resume = back;
        const name = field('Name', network?.name ?? ''), refused = node('p', '', 'notice');
        name.maxLength = 120; name.placeholder = 'For example, Market Area'; refused.hidden = true;
        // A refusal is about this form, so it is shown here. Anything else is handled as usual.
        const attempt = change => handle(async () => {
            refused.hidden = true;
            try { await change(); } catch (error) {
                if (!error.refused || error.stale) throw error;
                refused.textContent = error.message; refused.hidden = false;
            }
        });
        panel.append(refused, button(network ? 'Save name' : 'Create network', () => attempt(async () => {
            const saved = network ? await send('renameNetwork', Number(network.id), name.value, Number(network.revision)) : await send('createNetwork', name.value);
            await reload();
            resume?.();
            // Equipment being added goes into the network that was just made for it.
            if (!network && panel.dataset.kind === 'add') panel.querySelectorAll('[data-networks]').forEach(select => fillNetworks(select, saved.id));
            openNetwork(Number(saved.id), {fit: !network && !drawing && !addSpot});
            notify(network ? 'Name saved.' : `${saved.name} created.`);
        }), 'primary'), button('Cancel', () => resume?.()));
        if (network) {
            const used = graph.places.some(place => Number(place.network_id) === Number(network.id)), last = graph.networks.length === 1;
            const remove = button('Delete network', () => attempt(async () => {
                await send('deleteNetwork', Number(network.id), Number(network.revision));
                currentNetwork = null;
                await reload();
                resume?.();
                openNetwork(null);
                notify(`${network.name} deleted.`);
            }));
            remove.disabled = used || last;
            panel.append(node('h3', 'Delete'), node('p', last ? 'Keep at least one network.' : used ? 'Move or delete everything in this network first.' : canSeeCustomers ? 'This network is empty and can be deleted.' : 'Only an empty network can be deleted.', 'quiet'), remove);
        }
        renderHeader();
        name.focus();
    }

    /** Tinted areas with name plates in the Full network, and signs where a cable leaves an open one. */
    function renderNetworks() {
        layers.areas.clearLayers();
        layers.plates.clearLayers();
        const sign = (latlng, name, note, open, below) => {
            const plate = node('div', null, `nm-plate${below ? ' below' : ''}`); plate.append(node('b', name)); if (note) plate.append(node('small', note));
            L.marker(latlng, {icon: L.divIcon({className: '', html: plate, iconSize: [0, 0]}), alt: name, zIndexOffset: 1000}).on('click', event => { L.DomEvent.stopPropagation(event); open(); }).addTo(layers.plates);
        };
        if (currentNetwork !== null) {
            if (!trace) NetworkView.exits(graph, currentNetwork).forEach(exit => {
                const spot = map.latLngToLayerPoint(point(byId(graph.places, exit.placeId))).add([0, 24]);
                sign(map.layerPointToLatLng(spot), `Continues in ${networkName(exit.networkId)}`, null, () => openNetwork(exit.networkId), true);
            });
            return;
        }
        const taken = [], meet = (a, b) => a[0] < b[2] && a[2] > b[0] && a[1] < b[3] && a[3] > b[1];
        const outlines = graph.networks.map(network => {
            const id = Number(network.id), spots = NetworkView.hull(graph.places.filter(place => Number(place.network_id) === id).map(place => { const spot = map.latLngToLayerPoint(point(place)); return [spot.x, spot.y]; }));
            return {network, id, spots, xs: spots.map(spot => spot[0]), ys: spots.map(spot => spot[1])};
        }).filter(outline => outline.spots.length).sort((a, b) => Math.min(...a.ys) - Math.min(...b.ys));
        // The outermost networks choose first: their names have open map above and below them.
        if (outlines.length > 2) outlines.splice(1, 0, outlines.pop());
        const pins = graph.places.filter(place => !zoomedOut() || !['customer', 'pole'].includes(place.kind)).map(place => { const {x, y} = map.latLngToLayerPoint(point(place)); return [x - 16, y - 16, x + 16, y + 16]; });
        outlines.forEach(({network, id, spots, xs, ys}) => {
            const inView = map.getBounds().intersects(L.latLngBounds(spots.map(spot => map.layerPointToLatLng(spot))));
            const outline = spots.map(spot => map.layerPointToLatLng(spot)), style = {pane: 'nm-areas', interactive: false, className: 'nm-area', weight: 46, opacity: 1, fillOpacity: 1};
            (spots.length === 1 ? L.circleMarker(outline[0], {...style, radius: 12, weight: 24}) : spots.length === 2 ? L.polyline(outline, {...style, className: 'nm-area line'}) : L.polygon(outline, style)).addTo(layers.areas);
            if (!inView) return;
            const note = networkSummary(id), middle = (Math.min(...xs) + Math.max(...xs)) / 2;
            const {x: edge, y: roof} = map.containerPointToLayerPoint([0, 0]), floor = roof + map.getSize().y - 95;
            const width = Math.min(244, Math.max(String(network.name).length * 9.5, note.length * 7) + 26);
            const left = Math.min(...xs) + width / 2, right = Math.max(...xs) - width / 2, above = Math.min(...ys) - 78, under = Math.max(...ys) + 30;
            const box = (x, top) => { const at = Math.max(edge + width / 2 + 6, Math.min(edge + map.getSize().x - width / 2 - 6, x)); return [at - width / 2, top, at + width / 2, top + 48]; };
            // Closest place that covers no other name and as little equipment as possible, inside the visible map.
            const cost = (area, away) => away + pins.filter(pin => meet(area, pin)).length * 40 + (area[1] < roof || area[3] > floor ? 400 : 0) + (taken.some(other => meet(area, other)) ? 1000 : 0);
            const choices = [0, 1, 2].flatMap(step => [middle, left, right].flatMap((x, side) => [above - step * 54, under + step * 54].map((top, below) => { const area = box(x, top); return {area, cost: cost(area, step * 54 + (side ? 12 : 0) + below * 6)}; })));
            const spot = choices.reduce((best, next) => next.cost < best.cost ? next : best).area;
            taken.push(spot);
            sign(map.layerPointToLatLng([(spot[0] + spot[2]) / 2, spot[1]]), network.name, note, () => openNetwork(id), true);
        });
    }
