<section class="nm-workspace" wire:ignore>
    <div class="nm-header">
        <h1 class="nm-sr">{{ __('Network Maps') }}</h1>
        <button type="button" id="nm-switch" class="nm-switch" aria-haspopup="true" aria-expanded="false" aria-controls="nm-networks">
            <span><strong id="nm-network">{{ __('Full network') }}</strong><small id="nm-counts">&nbsp;</small></span>
            <x-ui.icon name="chevron-down" />
        </button>
        @can('edit-network-maps')
            <button type="button" id="nm-network-edit" class="nm-icon-button" aria-label="{{ __('Edit this network') }}" hidden><x-ui.icon name="cog-6-tooth" /></button>
        @endcan
        <div id="nm-networks" class="nm-menu" hidden></div>
        <div class="nm-search"><input id="nm-search" type="search" autocomplete="off" placeholder="{{ __('Search the map') }}" aria-label="{{ __('Search the map') }}"><div id="nm-results" class="nm-menu" hidden></div></div>
    </div>
    <div class="nm-frame">
        <div id="nm-map" aria-label="{{ __('Fibre network map') }}"></div>
        <div id="nm-empty" class="nm-empty" hidden></div>
        <div id="nm-message" class="nm-message" role="status" hidden></div>
        <aside id="nm-panel" class="nm-panel" aria-label="{{ __('Map details') }}" hidden></aside>
        <div id="nm-grip" class="nm-grip" role="separator" aria-orientation="vertical" aria-controls="nm-panel" aria-label="{{ __('Width of the details window') }}" title="{{ __('Drag to change the width. Double-click to reset.') }}" tabindex="0"></div>
        <button id="nm-reopen" class="nm-reopen" type="button" hidden>{{ __('Show details') }}</button>
        <nav class="nm-dock" aria-label="{{ __('Map tools') }}">
            <button type="button" data-mode="select">{{ __('Select') }}</button>
            <button type="button" id="nm-label-toggle" aria-pressed="true">{{ __('Labels') }}</button>
            @can('edit-network-maps')
                <button type="button" data-mode="add">{{ __('Add') }}</button>
                <button type="button" data-mode="draw">{{ __('Cable') }}</button>
            @endcan
            @can('view-customers')
                <button type="button" data-mode="cut">{{ __('Simulate cut') }}</button>
            @endcan
        </nav>
    </div>
</section>

@assets
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js"></script>
<script src="https://unpkg.com/@maplibre/maplibre-gl-leaflet@0.0.22/leaflet-maplibre-gl.js"></script>
@include('network-maps::map.styles')
@endassets

@script
<script>
{!! $networkRules !!}
(() => {
    const root = document.querySelector('.nm-workspace');
    const panel = root.querySelector('#nm-panel');
    const message = root.querySelector('#nm-message');
    const reopen = root.querySelector('#nm-reopen');
    const search = root.querySelector('#nm-search');
    const labelToggle = root.querySelector('#nm-label-toggle');
    const canEdit = @js(auth()->user()->can('edit-network-maps'));
    const canSeeCustomers = @js(auth()->user()->can('view-customers'));
    const basemapStyles = {light: @js(config('network-maps.basemap_style')), dark: @js(config('network-maps.basemap_style_dark'))};
    const isDark = () => document.documentElement.classList.contains('dark');
    const basemapAttribution = @js(config('network-maps.basemap_attribution'));
    let mode = 'select', graph = null, shownPlaces = new Set(), addSpot = null, resume = null, drawnFar = false, map = null, drawing = null, cutIds = [], simulation = null, trace = null, pendingCustomer = null, returnToCustomer = false;
    const notify = text => { message.textContent = text; message.hidden = false; };
    const node = (tag, text, className) => { const item = document.createElement(tag); if (text != null) item.textContent = text; if (className) item.className = className; return item; };
    const button = (text, fn, className) => { const b = node('button', text, className); b.type = 'button'; b.addEventListener('click', fn); return b; };
    const field = (label, value, type = 'text') => { const l = node('label', label); const input = document.createElement('input'); input.type = type; input.value = value ?? ''; l.append(input); panel.append(l); return input; };
    const choose = (label, entries) => { const l = node('label', label), select = document.createElement('select'); entries.forEach(([value, text]) => { const option = node('option', text); option.value = value; select.append(option); }); l.append(select); panel.append(l); return select; };
    const coreChoices = (cable, numbers = null) => (numbers ?? Array.from({length:Number(cable.cores)},(_,i)=>i+1)).map(number=>[number,NetworkView.core(number,cable.cores).label]);
    /** A core as its colour and name, with the ring that keeps white and black visible in both themes. */
    const dotted = (number, text) => { const mark = node('span', null, 'nm-core'), dot = node('i'); dot.style.background = NetworkView.core(number, 1).hex; mark.append(dot, text); return mark; };
    const coreMark = (number, cable) => dotted(number, NetworkView.core(number, cable?.cores).label);
    const coreName = (cableId, number) => { const cable = byId(graph.cables, cableId), text = node('span', null, 'nm-end'); text.append(coreMark(number, cable), node('span', ` in ${cable?.name || 'fibre'}`, 'quiet')); return text; };
    /** A part of a sheet. The tone follows the map: 'bad' is affected, 'warn' is not known. */
    const section = (title, about = '', tone = '') => { panel.append(node('h3', title, tone)); if (about) panel.append(node('p', about)); };
    /** One line of a list, with its button at the right. */
    const lineOf = (parts, action) => { const line = node('div', null, 'nm-line'), text = node('div'); text.append(...parts); line.append(text); if (action) line.append(action); return line; };
    /** Names with their values. A value is text or a ready element. */
    const facts = entries => { const list = node('dl'); entries.forEach(([name, value]) => { const detail = node('dd'); detail.append(value); list.append(node('dt', name), detail); }); panel.append(list); };
    /**
     * A list of cores with their colours, which a normal dropdown cannot show. The hidden dropdown still holds the
     * choice, so it is read and refilled like any other.
     */
    const chooseCore = (label, cable, numbers = null) => {
        const select = choose(label, coreChoices(cable, numbers)), box = node('div', null, 'nm-core-field'), title = node('span', label), list = node('div', null, 'nm-core-list');
        const open = button('', () => toggle(list.hidden));
        const toggle = shown => { list.hidden = !shown; open.setAttribute('aria-expanded', String(shown)); if (shown) { const chosen = list.querySelector('[aria-selected=true]') ?? list.firstChild; chosen?.focus(); list.scrollIntoView({block: 'nearest'}); } };
        select.paint = () => {
            const chosen = select.options[select.selectedIndex];
            open.replaceChildren(chosen ? dotted(chosen.value, chosen.textContent) : 'No free cores');
            open.setAttribute('aria-label', `${label}: ${chosen?.textContent ?? 'none'}`);
            list.replaceChildren(...[...select.options].map(option => {
                const item = button('', () => { select.value = option.value; select.dispatchEvent(new Event('change')); toggle(false); open.focus(); });
                item.append(dotted(option.value, option.textContent)); item.setAttribute('role', 'option'); item.setAttribute('aria-selected', String(option === chosen)); item.tabIndex = -1; return item;
            }));
        };
        open.setAttribute('aria-haspopup', 'listbox'); list.setAttribute('role', 'listbox'); list.setAttribute('aria-label', label);
        box.closeList = () => toggle(false);
        box.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !list.hidden) { event.stopPropagation(); toggle(false); open.focus(); return; }
            const step = {ArrowDown: 1, ArrowUp: -1}[event.key]; if (!step) return;
            event.preventDefault();
            if (list.hidden) return toggle(true);
            const items = [...list.children]; items[Math.max(0, Math.min(items.length - 1, items.indexOf(document.activeElement) + step))].focus();
        });
        select.parentElement.replaceWith(box); select.hidden = true; box.append(title, select, open, list);
        select.addEventListener('change', select.paint); select.paint(); toggle(false);
        return select;
    };
    root.addEventListener('pointerdown', event => root.querySelectorAll('.nm-core-field').forEach(box => { if (!box.contains(event.target)) box.closeList(); }));
    const replaceChoices = (select, entries) => { select.replaceChildren(...entries.map(([value,text])=>{const option=node('option',text);option.value=value;return option;})); select.paint?.(); };
    /** What kind of sheet is open decides what switching network keeps: details and trace close, the rest stay. */
    const show = (title, kind = 'details') => { resume = null; panel.replaceChildren(); panel.dataset.kind = kind; panel.classList.remove('compact'); panel.hidden = false; reopen.hidden=true; emptyNote.hidden = true; const close = button('×', () => { if (resume) return resume(); panel.hidden = true; reopen.hidden=false; }, 'close'); close.setAttribute('aria-label', 'Close details'); panel.append(close); panel.append(node('h2', title)); if (addSpot && kind !== 'add') { addSpot = null; drawDraft(); } };
    reopen.addEventListener('click',()=>{panel.hidden=false;reopen.hidden=true;});
    const send = async (method, ...values) => { const answer = await $wire[method](...values); if (answer?.error) throw Object.assign(new Error(answer.error), {refused: true, stale: answer.stale}); return answer?.result; };
    const handle = async fn => {
        try { message.hidden = true; await fn(); } catch (error) {
            if (error.stale) { try { await reload(); } catch (failed) {} notify('Someone else changed this while you had it open. Your change was not saved, and what you typed is still here. Open the item again to see the latest version, then make your change.'); }
            else if (error.refused) { if (error.message.startsWith('This network no longer exists')) await refreshNetworks(); notify(`Not saved. ${error.message}`); }
            else notify('The change could not be completed. Check your connection and permissions, then try again.');
        }
    };
    const byId = (items, id) => items.find(item => Number(item.id) === Number(id));
    const point = place => [Number(place.latitude), Number(place.longitude)];
    const cablePoints = cable => {
        const a = byId(graph.places, cable.from_place_id), b = byId(graph.places, cable.to_place_id);
        if (!a || !b) return [];
        const points = graph.waypoints.filter(x => Number(x.cable_id) === Number(cable.id)).sort((x,y) => x.position-y.position).map(x => x.pole_id ? byId(graph.places,x.pole_id) : x).filter(Boolean).map(point);
        return [point(a), ...points, point(b)];
    };
    const layers = {areas: null, places: null, cables: null, labels: null, draft: null, plates: null};
    labelToggle.addEventListener('click',()=>{if(!map)return;const visible=map.hasLayer(layers.labels);if(visible)map.removeLayer(layers.labels);else layers.labels.addTo(map);labelToggle.setAttribute('aria-pressed',String(!visible));});
    function render() {
        Object.values(layers).forEach(layer => layer.clearLayers());
        shownPlaces.clear();
        const tracedCables = (trace?.trace?.hops ?? []).map(hop => Number(hop.cable_id));
        const view = NetworkView.shown(graph, currentNetwork, tracedCables);
        // Zoomed out, the Full network leaves out customers, drops and poles, except the ones a result is about.
        const far = drawnFar = zoomedOut(), kept = new Set([...(simulation?.affected ?? []), ...(simulation?.unknown ?? [])].map(Number));
        graph.cables.filter(cable => tracedCables.includes(Number(cable.id))).forEach(cable => [cable.from_place_id, cable.to_place_id].forEach(id => kept.add(Number(id))));
        graph.cables.forEach(cable => {
            const id = Number(cable.id), faded = view.fadedCables.has(id);
            if (!faded && !view.cables.has(id)) return;
            const points = cablePoints(cable); if (points.length < 2) return;
            const selected = cutIds.includes(id);
            const traced = tracedCables.includes(id);
            if (far && cable.kind === 'drop' && !selected && !traced && ![cable.from_place_id, cable.to_place_id].some(end => kept.has(Number(end)))) return;
            const line = L.polyline(points, {color:selected?'#b91c1c':traced?'#7c3aed':cable.kind==='feeder'?'#2563eb':cable.kind==='drop'?'#0d9488':'#ea850c',opacity:faded?.35:1,weight:traced?7:cable.kind==='drop'?3:5,dashArray:selected?'4 7':cable.kind==='drop'?'4 5':null});
            line.on('click', event => { L.DomEvent.stopPropagation(event); if (paused()) return; if (mode === 'add') return addOnFibre(cable, points, event.latlng); if (mode === 'draw' || mode === 'edit-route') return tapMap(event.latlng); if (mode === 'cut') { const id=Number(cable.id); cutIds=cutIds.includes(id)?cutIds.filter(x=>x!==id):[...cutIds,id]; return runSimulation(); } cablePanel(cable); });
            line.addTo(layers.cables);
            if (cable.name && !faded && (!far || NetworkView.cableNetworks(graph, cable).length > 1)) { const mid=points[Math.floor((points.length-1)/2)], labelMarker=L.marker(mid,{interactive:false,icon:L.divIcon({className:'',html:'<span class="nm-fibre-label"></span>',iconSize:null})}); labelMarker.on('add', function(){ const label=this.getElement()?.querySelector('.nm-fibre-label'); if(label) label.textContent=cable.name; }); labelMarker.addTo(layers.labels); }
        });
        graph.places.forEach(place => {
            const kind=place.kind, id=Number(place.id), faded=view.fadedPlaces.has(id);
            if (!faded && !view.places.has(id)) return;
            if (far && ['customer', 'pole'].includes(kind) && !kept.has(id)) return;
            const flag=simulation?.affected?.includes(id)?' affected':simulation?.unknown?.includes(id)?' unknown':kind==='customer'&&(!place.account||Number(place.account.status_id)!==1)?' inactive':'';
            shownPlaces.add(id);
            const icon=L.divIcon({className:'nm-marker',html:`<div class="nm-pin ${kind}${flag}">${kind==='pop'?'POP':kind==='closure'?'JC':kind==='splitter'?'FDB':''}</div>`,iconSize:[30,30],iconAnchor:[15,15]});
            const marker=L.marker(point(place),{icon,opacity:faded?.5:1}).bindTooltip(node('span', place.name),{direction:'bottom'});
            marker.on('click', event => { L.DomEvent.stopPropagation(event); chooseNearby(place); });
            marker.addTo(layers.places);
        });
        renderNetworks();
        renderHeader();
        drawDraft();
    }
    const zoomedOut = () => currentNetwork === null && map.getZoom() < DETAIL_ZOOM;
    function drawDraft() {
        layers.draft?.clearLayers();
        if (addSpot) L.circleMarker(addSpot, {className:'nm-draft', radius:11, color:'#141414', weight:4, fillColor:'#22c55e', fillOpacity:1, interactive:false}).addTo(layers.draft);
        if (!drawing) return;
        const start = drawing.cable ? byId(graph.places, drawing.cable.from_place_id) : drawing.from, end = drawing.cable && byId(graph.places, drawing.cable.to_place_id);
        const points = [start, ...drawing.waypoints.map(w => w.pole_id ? byId(graph.places, w.pole_id) : w), end].filter(Boolean).map(point);
        L.polyline(points, {className:'nm-draft', color:'#141414', weight:4, dashArray:'2 8', interactive:false}).addTo(layers.draft);
        L.circleMarker(points[end ? points.length - 2 : points.length - 1], {className:'nm-draft', radius:7, color:'#141414', fillColor:'#fff', fillOpacity:1, interactive:false}).addTo(layers.draft);
    }
    async function reload() { graph = await $wire.snapshot(); checkOpenNetwork(); render(); }
@include('network-maps::map.networks')
@include('network-maps::map.sheet')
    function chooseNearby(place){
        if(paused())return;
        if(mode==='add'&&pendingCustomer)return addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'customer',pendingCustomer);
        const center=map.latLngToContainerPoint(point(place));
        const nearby=graph.places.filter(p=>shownPlaces.has(Number(p.id))).filter(p=>{const other=map.latLngToContainerPoint(point(p));return Math.hypot(center.x-other.x,center.y-other.y)<=24;});
        const activate=p=>{if(mode==='draw')drawPoint(p);else if(mode==='edit-route'&&p.kind==='pole'){drawing.waypoints.push({pole_id:Number(p.id),loop_metres:0});routeEditor();}else placePanel(p);};
        if(nearby.length<2)return activate(place);
        show('Choose equipment here',drawing?'form':'details');nearby.forEach(p=>panel.append(button(`${p.name} (${kindNames[p.kind] ?? p.kind})`,()=>activate(p),'nm-result')));
    }
    function setMode(next) { mode=next; drawing=null; addSpot=null; const marked=trace||simulation; trace=null; if(next!=='cut'){cutIds=[];simulation=null;if(panel.dataset.kind==='cut'){panel.hidden=true;reopen.hidden=true;}} root.querySelectorAll('[data-mode]').forEach(b=>b.classList.toggle('active',b.dataset.mode===next)); if (graph) { if (marked) render(); else renderHeader(); } drawDraft(); }
    function nearestOnRoute(points, latlng) {
        const cos=Math.cos(latlng.lat*Math.PI/180);let best=null;
        points.slice(1).forEach((b,i)=>{const a=points[i],dx=(b[1]-a[1])*cos,dy=b[0]-a[0],t=Math.max(0,Math.min(1,((latlng.lng-a[1])*cos*dx+(latlng.lat-a[0])*dy)/(dx*dx+dy*dy||1))),lat=a[0]+t*dy,lng=a[1]+t*(b[1]-a[1]),gap=Math.hypot((latlng.lng-lng)*cos,latlng.lat-lat);if(!best||gap<best.gap)best={gap,lat,lng};});
        return {lat:Number(best.lat.toFixed(7)),lng:Number(best.lng.toFixed(7))};
    }
    function addOnFibre(cable, points, latlng) { return pendingCustomer ? tapMap(latlng) : addForm(nearestOnRoute(points, latlng), cable.kind==='drop'?'pole':'closure'); }
    function tapMap(latlng) {
        if(paused())return;
        // The customer is kept until saved or cancelled, so a second tap corrects the spot.
        if(mode==='add')addForm(latlng,'pole',pendingCustomer);
        else if(mode==='draw'&&!drawing)notify('Tap the equipment where the cable starts.');
        else if(mode==='draw'){drawing.waypoints.push({latitude:latlng.lat,longitude:latlng.lng,loop_metres:0});drawSheet();}
        else if(mode==='edit-route'&&drawing){drawing.waypoints.push({latitude:latlng.lat,longitude:latlng.lng,loop_metres:0});routeEditor();}
    }
    function addForm(latlng, chosenKind='pole', account=null, mountedPole=null) {
        show(account ? 'Set customer location' : 'Add equipment', 'add');
        const network=mountedPole||account?.place?null:networkChoice(currentNetwork ?? NetworkView.nearest(graph,Number(latlng.lat),Number(latlng.lng)));
        if(network&&graph.networks.length>1&&currentNetwork===null&&graph.places.length)panel.append(node('p','Filled in from the nearest equipment. Change it if that is wrong.','quiet'));
        const kind=choose('Type',account?[['customer','Customer']]:[['pole','Pole'],['pop','POP'],['closure','Joint closure'],['splitter','Splitter box']]); kind.value=account?'customer':chosenKind;
        const name=field('Name',account?.name || ''), latitude=field('Latitude',latlng.lat,'number'), longitude=field('Longitude',latlng.lng,'number');
        latitude.step=longitude.step='0.0000001';
        if(mountedPole)panel.append(node('p',`Follows ${mountedPole.name}`));
        panel.append(button('Save location',()=>handle(async()=>{ const existing=account?.place; const saved=await send('savePlace',{network_id:Number(network?.value ?? mountedPole?.network_id ?? graph.networks[0].id),kind:kind.value,name:name.value,latitude:latitude.value,longitude:longitude.value,account_id:account?.id ?? null,mounted_on_id:mountedPole && ['closure','splitter'].includes(kind.value) ? Number(mountedPole.id) : null},existing?.id ?? null,existing?.revision ?? null); if(account && returnToCustomer){window.location.assign(account.return_url);return;} await reload(); if(account)pendingCustomer=null; setMode('select'); if(['closure','splitter'].includes(saved.kind))placePanel(byId(graph.places,saved.id));else panel.hidden=true; notify('Location saved.'); }), 'primary'));
        panel.append(button('Cancel',()=>{if(account && returnToCustomer){window.location.assign(account.return_url);return;}pendingCustomer=null;setMode('select');panel.hidden=true;}));
        addSpot=[Number(latlng.lat),Number(latlng.lng)];drawDraft();keepVisible(addSpot);
    }
    function placePanel(place) {
        show(place.name); const about=[['Type',kindNames[place.kind] ?? place.kind],['Network',networkName(Number(place.network_id))]];if(place.kind==='customer' && place.account){const labels={1:'Active',2:'Inactive',3:'Suspended',4:'Terminated'};about.push(['Username',place.account.username],['Account',node('span',labels[place.account.status_id] || 'Unknown',Number(place.account.status_id)===1?'nm-tag good':'nm-tag')]);if(place.account.expiry)about.push(['Expiry',place.account.expiry]);}about.push(['Location',`${Number(place.latitude).toFixed(7)}, ${Number(place.longitude).toFixed(7)}`]);facts(about);
        if(currentNetwork!==Number(place.network_id))panel.append(openButton(Number(place.network_id)));
        if(place.kind==='customer' && canSeeCustomers) panel.append(button('Trace to POP',()=>handle(async()=>{trace=await $wire.traceCustomer(Number(place.id));render();showTrace(place,trace);fitTo(trace.trace.hops.flatMap(hop=>{const cable=byId(graph.cables,hop.cable_id);return cable?cablePoints(cable):[];}));}),'primary'));
        if(canEdit) panel.append(button('Edit details',()=>editPlace(place)));
        if(canEdit && place.kind==='pole') {
            panel.append(button('Mount joint closure',()=>addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'closure',null,place)));
            panel.append(button('Mount splitter box',()=>addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'splitter',null,place)));
        }
        if(canEdit)panel.append(button('Delete equipment',()=>{if(confirm('Delete this equipment? Connected fibre ends will be kept where possible.'))handle(async()=>{await send('deletePlace',Number(place.id),Number(place.revision));await reload();panel.hidden=true;notify('Equipment deleted.');});},'danger'));
        movePanel(place);
        if(place.kind==='closure' && canEdit) {cutInPanel(place);splicePanel(place);}
        if((place.kind==='closure'||place.kind==='splitter') && canEdit) splitterPanel(place);
    }
    const kindNames = {pop:'POP',pole:'Pole',closure:'Joint closure',splitter:'Splitter box',customer:'Customer',end:'Loose cable end'};
    const openButton = id => button(`Open ${networkName(id)}`, () => openNetwork(id));
    function editPlace(place) {
        show('Edit equipment', 'form'); const name=field('Name',place.name), lat=field('Latitude',place.latitude,'number'), lng=field('Longitude',place.longitude,'number');lat.step=lng.step='0.0000001';
        panel.append(button('Save changes',()=>handle(async()=>{await send('savePlace',{kind:place.kind,name:name.value,latitude:lat.value,longitude:lng.value,account_id:place.account_id,mounted_on_id:place.mounted_on_id,notes:place.notes},Number(place.id),Number(place.revision));await reload();panel.hidden=true;notify('Changes saved.');}),'primary'));
        panel.append(button('Cancel',()=>placePanel(place)));
    }
    function cablePanel(cable) {
        show(cable.name || 'Fibre'); facts([['Type',{feeder:'Feeder',distribution:'Distribution',drop:'Drop'}[cable.kind] ?? cable.kind],['Cores',String(cable.cores)],['From',byId(graph.places,cable.from_place_id)?.name || 'Unknown'],['To',byId(graph.places,cable.to_place_id)?.name || 'Unknown']]);
        const inside=NetworkView.cableNetworks(graph,cable);if(inside.length>1)panel.append(node('p',`Runs between ${listNames(inside.map(networkName))}. It is one cable, shown in both.`,'notice'));inside.filter(id=>id!==currentNetwork).forEach(id=>panel.append(openButton(id)));
        if(canEdit)panel.append(button('Edit fibre',()=>editCable(cable)));
        if(canEdit)panel.append(button('Edit route and pole loops',()=>{setMode('edit-route');drawing={cable,waypoints:graph.waypoints.filter(w=>Number(w.cable_id)===Number(cable.id)).sort((a,b)=>a.position-b.position).map(w=>({pole_id:w.pole_id?Number(w.pole_id):null,latitude:w.latitude,longitude:w.longitude,loop_metres:Number(w.loop_metres)}))};routeEditor();}));
        if(canEdit)panel.append(button('Delete fibre',()=>{if(confirm('Delete this fibre and its connections? Other fibres will be kept.'))handle(async()=>{await send('deleteCable',Number(cable.id),Number(cable.revision));await reload();panel.hidden=true;notify('Fibre deleted.');});},'danger'));
        const atPop=[cable.from_place_id,cable.to_place_id].some(id=>byId(graph.places,id)?.kind==='pop');
        if(canEdit && atPop){
            section('POP PON assignments');let assignments={};try{assignments=JSON.parse(cable.pon_cores||'{}');}catch(error){panel.append(node('p','PON assignments could not be read.','notice'));return;}
            Object.entries(assignments).forEach(([port,core])=>{panel.append(lineOf([node('b',`PON ${port} `),node('span','core ','quiet'),coreMark(core,cable)],button('Remove',()=>handle(async()=>{delete assignments[port];await send('savePons',Number(cable.id),assignments,Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));}))));});
            const pon=field('PON number',1,'number'),core=chooseCore('Fibre core',cable);pon.min=1;pon.max=256;
            panel.append(button('Assign PON',()=>handle(async()=>{assignments[Number(pon.value)]=Number(core.value);await send('savePons',Number(cable.id),assignments,Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));}),'primary'));
        }
        if(mode==='cut') panel.append(button('Simulate cut',()=>{cutIds=[...new Set([...cutIds,Number(cable.id)])];runSimulation();}));
    }
    function editCable(cable){
        show('Edit fibre', 'form');const name=field('Fibre name',cable.name),cores=field('Number of cores',cable.cores,'number'),slack=field('Extra slack (metres)',cable.slack_metres,'number'),fromLoop=field('Start loop (metres)',cable.loop_from_metres,'number'),toLoop=field('End loop (metres)',cable.loop_to_metres,'number');
        cores.min=1;cores.max=288;[slack,fromLoop,toLoop].forEach(input=>{input.min=0;input.step='0.01';});
        panel.append(button('Save fibre',()=>handle(async()=>{await send('saveCable',{name:name.value,kind:cable.kind,from_place_id:Number(cable.from_place_id),to_place_id:Number(cable.to_place_id),cores:Number(cores.value),slack_metres:slack.value,loop_from_metres:fromLoop.value,loop_to_metres:toLoop.value},Number(cable.id),Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));notify('Fibre saved.');}),'primary'));
        panel.append(button('Cancel',()=>cablePanel(cable)));
    }
    function routeEditor(){
        if(!drawing||!drawing.cable)return;drawDraft();const draft=drawing,cable=draft.cable;show('Edit fibre route', 'form');panel.append(node('p','Tap a pole or the map to add a point. Changes are saved only when you press Save route.'));
        draft.waypoints.forEach((waypoint,index)=>{const row=node('div');row.append(node('p',`${index+1}. ${waypoint.pole_id?byId(graph.places,waypoint.pole_id)?.name||'Pole':'Map bend'}`));const input=document.createElement('input');input.type='number';input.min=0;input.step='0.01';input.value=waypoint.loop_metres;input.setAttribute('aria-label',`Loop at point ${index+1}, metres`);input.onchange=()=>waypoint.loop_metres=input.value;row.append(input);row.append(button('Remove',()=>{draft.waypoints.splice(index,1);routeEditor();}));if(index>0)row.append(button('Move up',()=>{[draft.waypoints[index-1],draft.waypoints[index]]=[draft.waypoints[index],draft.waypoints[index-1]];routeEditor();}));panel.append(row);});
        panel.append(button('Save route',()=>handle(async()=>{await send('saveCable',{name:cable.name,kind:cable.kind,from_place_id:Number(cable.from_place_id),to_place_id:Number(cable.to_place_id),cores:Number(cable.cores),waypoints:draft.waypoints},Number(cable.id),Number(cable.revision));await reload();setMode('select');cablePanel(byId(graph.cables,cable.id));notify('Route saved.');}),'primary'));
        panel.append(button('Cancel',()=>{setMode('select');cablePanel(cable);}));
    }
    function splicePanel(place) {
        section('Splices');
        const attached=graph.cables.filter(c=>Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id));
        graph.connections.filter(c=>Number(c.place_id)===Number(place.id)&&c.kind==='splice').forEach(connection=>{
            const ends=graph.core_ends.filter(e=>Number(e.connection_id)===Number(connection.id));
            panel.append(lineOf(ends.map(e=>coreName(e.cable_id,e.core_number)),button('Remove',()=>handle(async()=>{await send('removeSplice',Number(place.id),Number(connection.id),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}))));
        });
        if(attached.length<2){panel.append(node('p','Two fibres need to end at this closure.'));return;}
        // Only what can still be joined is offered. With no free pair left there is nothing to add.
        const free=c=>NetworkView.freeCores(graph,place.id,c),open=attached.filter(c=>free(c).length);
        if(open.length<2){panel.append(node('p',open.length?'No free cores left to splice between two fibres.':'All cores are spliced.','quiet'));return;}
        const a=choose('First fibre',open.map(c=>[c.id,c.name || `Fibre ${c.id}`]));
        const ac=chooseCore('First core',open[0],free(open[0]));
        const b=choose('Second fibre',open.map(c=>[c.id,c.name || `Fibre ${c.id}`]));b.value=String(open[1].id);
        const bc=chooseCore('Second core',open[1],free(open[1]));
        const update=(c,s)=>{const cable=byId(open,c.value);replaceChoices(s,coreChoices(cable,free(cable)));};a.onchange=()=>update(a,ac);b.onchange=()=>update(b,bc);
        panel.append(button('Add splice',()=>handle(async()=>{await send('splice',Number(place.id),Number(a.value),Number(ac.value),Number(b.value),Number(bc.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}),'primary'));
        panel.append(button('Splice matching cores',()=>handle(async()=>{const result=await send('spliceMatching',Number(place.id),Number(a.value),Number(b.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify(`${result.added} added, ${result.skipped} occupied cores skipped.`);}))); 
    }
    function cutInPanel(place){
        const nearSegment=(p,a,b)=>{const scale=111320,cos=Math.cos(p[0]*Math.PI/180),x=(p[1]-a[1])*cos*scale,y=(p[0]-a[0])*scale,dx=(b[1]-a[1])*cos*scale,dy=(b[0]-a[0])*scale,t=Math.max(0,Math.min(1,(x*dx+y*dy)/(dx*dx+dy*dy||1)));return Math.hypot(x-t*dx,y-t*dy)<=3;};
        const passing=graph.cables.filter(c=>{if(c.kind==='drop'||Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id))return false;if(place.mounted_on_id)return graph.waypoints.some(w=>Number(w.cable_id)===Number(c.id)&&Number(w.pole_id)===Number(place.mounted_on_id));const points=cablePoints(c);return points.slice(1).some((p,i)=>nearSegment(point(place),points[i],p));});
        if(!passing.length)return;
        section('Passing fibres');
        passing.forEach(cable=>panel.append(button(`Cut in ${cable.name || 'fibre'}`,()=>cutInForm(place,cable))));
    }
    function cutInForm(place,cable){
        show('Name the two fibres', 'form');panel.append(node('p','Keep the suggested names or change them before cutting in.'));
        const first=field('First fibre',cable.name?`${cable.name} (1)`:''),second=field('Second fibre',cable.name?`${cable.name} (2)`:'');
        panel.append(button('Cut in and splice',()=>handle(async()=>{const result=await send('cutIn',Number(cable.id),Number(place.id),first.value,second.value,Number(cable.revision),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify(`Fibre cut in. ${result.spliced} used cores spliced through.`);}),'primary'));
        panel.append(button('Cancel',()=>placePanel(place)));
    }
    function splitterPanel(place) {
        section(place.kind==='closure'?'Splitters inside':'Splitter connections');
        const splitters=graph.connections.filter(c=>Number(c.place_id)===Number(place.id)&&c.kind==='splitter');
        const attached=graph.cables.filter(c=>Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id));
        splitters.forEach((splitter,index)=>{
            panel.append(node('h4',`Splitter ${index+1}, 1:${splitter.ratio}`));
            graph.core_ends.filter(e=>Number(e.connection_id)===Number(splitter.id)).forEach(end=>{
                panel.append(lineOf([node('b',`${end.role==='input'?'Input':'Output'}${end.port_number?' '+end.port_number:''}`),coreName(end.cable_id,end.core_number)],button('Remove',()=>handle(async()=>{await send('removeSplitterAssignment',Number(place.id),Number(splitter.id),Number(end.id),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}))));
            });
            const outputs=graph.core_ends.filter(e=>Number(e.connection_id)===Number(splitter.id)&&e.role==='output'&&e.port_number);
            if(place.kind==='splitter'&&outputs.length>=2){
                const options=outputs.map(end=>[end.cable_id,`Port ${end.port_number}: ${byId(graph.cables,end.cable_id)?.name||'Customer drop'}`]);
                const first=choose('Swap first customer',options),second=choose('Swap second customer',options);second.value=String(options[1][0]);
                panel.append(button('Swap ports',()=>handle(async()=>{await send('swapSplitterPorts',Number(place.id),Number(splitter.id),Number(first.value),Number(second.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify('Customer ports swapped.');})));
            }
            if(attached.length){
                const role=choose('Connection',[['input','Input'],['output','Output']]),port=field('Output port',1,'number'),cable=choose('Fibre',attached.map(c=>[c.id,c.name||`Fibre ${c.id}`])),core=chooseCore('Core',attached[0]);port.min=1;port.max=splitter.ratio;cable.onchange=()=>replaceChoices(core,coreChoices(byId(attached,cable.value)));
                panel.append(button('Connect core',()=>handle(async()=>{await send('assignSplitter',Number(place.id),Number(splitter.id),role.value,role.value==='output'?Number(port.value):null,Number(cable.value),Number(core.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}),'primary'));
            }
        });
        if(place.kind==='closure'||splitters.length===0){const ratio=choose('Splitter ratio',[2,4,8,16,32,64].map(n=>[n,`1:${n}`]));ratio.value='8';panel.append(button('Add splitter',()=>handle(async()=>{await send('createSplitter',Number(place.id),Number(ratio.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));})));}
    }
    function findCustomerPanel(){show('Find customer', 'form');const query=field('Name or username','');const results=node('div');panel.append(button('Search',()=>handle(async()=>{const matches=await $wire.findCustomers(query.value);results.replaceChildren();if(!matches.length)results.append(node('p','No matching customer.'));matches.forEach(customer=>results.append(button(`${customer.name} (${customer.username})`,()=>handle(async()=>{pendingCustomer=await $wire.customer(Number(customer.id));panel.hidden=true;notify(`Tap the map to place ${customer.name}.`);}), 'nm-result')));})));panel.append(results);}
    function drawSheet() {
        const count=drawing.waypoints.length;show('Draw cable', 'form');panel.classList.add('compact');
        panel.append(node('p',`${count} route ${count===1?'point':'points'} from ${drawing.from.name}. Tap a pole, a bend or the end.`));
        const undo=button('Undo point',()=>{drawing.waypoints.pop();drawSheet();});undo.disabled=!count;panel.append(undo);
        panel.append(button('Cancel drawing',()=>{setMode('select');panel.hidden=true;}));drawDraft();
        const last=drawing.waypoints.at(-1),place=last?(last.pole_id?byId(graph.places,last.pole_id):last):drawing.from;
        keepVisible(point(place));
    }
    function drawPoint(place) {
        if(!drawing){message.hidden=true;drawing={from:place,waypoints:[]};drawSheet();return;}
        if(Number(place.id)===Number(drawing.from.id))return notify('The cable starts here. Tap the next pole, a bend or the end.');
        if(place.kind==='pole'){
            if(drawing.waypoints.some(w=>Number(w.pole_id)===Number(place.id)))return notify(`${place.name} is already on this route.`);
            show(place.name, 'form');panel.classList.add('compact');panel.append(node('p','Continue the route through this pole or finish the fibre here.'));
            panel.append(button('Add as route point',()=>{drawing.waypoints.push({pole_id:Number(place.id),loop_metres:0});drawSheet();},'primary'));panel.append(button('Finish at this pole',()=>finishCable(place)));panel.append(button('Back',drawSheet));return;
        }
        finishCable(place);
    }
    function finishCable(end) {
        const draft=drawing;show('Save cable', 'form');panel.append(button('Back to drawing',drawSheet));panel.append(node('p',`${draft.from.name} to ${end.name}`));const crossing=NetworkView.linkName(graph,draft.from.id,end.id);if(crossing)panel.append(node('p',`This cable runs between ${networkName(Number(draft.from.network_id))} and ${networkName(Number(end.network_id))}. It will show in both.`,'notice'));const name=field('Fibre name',crossing.slice(0,120)), kind=choose('Type',[['feeder','Feeder'],['distribution','Distribution'],['drop','Drop']]), cores=field('Number of cores',12,'number');cores.min=1;cores.max=288;
        panel.append(button('Save cable',()=>handle(async()=>{await send('saveCableWithPoleEnds',{name:name.value,kind:kind.value,from_place_id:Number(draft.from.id),to_place_id:Number(end.id),cores:Number(cores.value),waypoints:draft.waypoints});await reload();setMode('select');panel.hidden=true;notify('Cable saved.');}),'primary'));
        panel.append(button('Cancel',()=>{setMode('select');panel.hidden=true;}));
    }
    function showTrace(place,result){show(`Trace ${place.name}`, 'trace');const t=result.trace;panel.append(node('p',t.status==='complete'?`Complete path to PON ${t.pon}`:t.reason || 'The path is incomplete.',t.status==='complete'?'nm-good':'notice')); const crossed=[...new Set(t.hops.flatMap(h=>{const cable=byId(graph.cables,h.cable_id);return cable?NetworkView.cableNetworks(graph,cable):[];}))];if(crossed.length>1)panel.append(node('p',`Crosses ${listNames(crossed.map(networkName))}.`));if(result.power){const p=result.power;facts([['Receive power',`${Number(p.estimatedReceiveDbm).toFixed(1)} dBm (estimated)`]]);panel.append(node('p',`Estimate only: ${Number(p.lengthMetres).toFixed(0)} m of fibre, OLT ${Number(p.oltTransmitDbm).toFixed(1)} dBm, fibre ${Number(p.fibreLossDb).toFixed(2)} dB, splitters ${Number(p.splitterLossDb).toFixed(2)} dB, splices ${Number(p.spliceLossDb).toFixed(2)} dB, connectors ${Number(p.connectorLossDb).toFixed(2)} dB.`));}if(t.hops.length)section('Path from the customer');t.hops.forEach(h=>panel.append(lineOf([coreName(h.cable_id,h.core)])));panel.append(button('Clear trace',()=>{trace=null;render();panel.hidden=true;}));}
    function runSimulation(){return handle(async()=>{simulation=await $wire.simulateCuts(cutIds);showSimulation();render();});}
    function showSimulation(){
        show('Cut simulation', 'cut');panel.append(node('p','This is a simulation. Saved fibre records are unchanged.'));
        const {affected,unknown}=simulation,totals=node('div',null,'nm-totals');
        [[affected.length,'affected','bad'],[unknown.length,'not known','warn']].forEach(([count,label,tone])=>{const total=node('p',null,count?tone:'');total.append(node('b',String(count)),` ${label}`);totals.append(total);});panel.append(totals);
        if(affected.length){section('Affected','These customers lose service.','bad');customerList(affected,'affected');}
        if(unknown.length){section('Needs a complete trace','Their recorded path is not complete, so this cut cannot be checked for them.','warn');customerList(unknown,'unknown');}
        outsideNote([...affected,...unknown]);
        if(cutIds.length){section('Simulated cuts');cutIds.forEach(id=>panel.append(lineOf([node('i',null,'nm-cut-mark'),byId(graph.cables,id)?.name||'Fibre'],button('Restore',()=>{cutIds=cutIds.filter(cableId=>cableId!==id);runSimulation();}))));}
        panel.append(button('Clear cuts',()=>{cutIds=[];simulation=null;panel.hidden=true;render();}));
    }
    root.querySelectorAll('[data-mode]').forEach(b=>b.addEventListener('click',()=>{setMode(b.dataset.mode);pendingCustomer=null;if(mode==='add'){show('Add equipment', 'form');panel.append(node('p','Tap the map to place a pole, POP, closure or splitter box.'));if(canSeeCustomers)panel.append(button('Find a customer',findCustomerPanel));}if(mode==='draw')notify(zoomedOut()?'Tap the cable start. Zoom in to see poles and customers.':'Tap the cable start.');if(mode==='cut')notify('Tap a cable to simulate a cut.');}));
    if(typeof L==='undefined'){notify('The map library could not load. Check your connection and reload.');return;}
    map=L.map(root.querySelector('#nm-map')).setView([20.5937,78.9629],5);map.createPane('nm-areas').style.zIndex=350;map.getPane('nm-areas').style.pointerEvents='none';Object.keys(layers).forEach(name=>layers[name]=L.layerGroup().addTo(map));
    const basemapUnavailable=()=>notify('The background map could not load. Network records remain available. Check your connection or map provider.');
    /** Changes only the background map, so open sheets and typed text stay. */
    function followTheme(gl){let dark=isDark();const watcher=new MutationObserver(()=>{if(!root.isConnected)return watcher.disconnect();if(dark===isDark())return;dark=isDark();gl.setStyle(basemapStyles[dark?'dark':'light']);});watcher.observe(document.documentElement,{attributes:true,attributeFilter:['class']});}
    const frameSize=new ResizeObserver(()=>{if(root.isConnected)map.invalidateSize();else frameSize.disconnect();});frameSize.observe(root.querySelector('#nm-map'));
    if(typeof L.maplibreGL==='function'){try{const base=L.maplibreGL({style:basemapStyles[isDark()?'dark':'light'],attribution:basemapAttribution}).addTo(map);const gl=base.getMaplibreMap?.();if(gl){followTheme(gl);gl.on('error',basemapUnavailable);gl.on('load',()=>{if(message.textContent.startsWith('The background map'))message.hidden=true;});}else basemapUnavailable();}catch(error){basemapUnavailable();}}else basemapUnavailable();
    map.on('click',event=>tapMap(event.latlng));
    map.on('zoomend',()=>{if(!graph)return;if(zoomedOut()!==drawnFar)render();else renderNetworks();});
    map.on('moveend',()=>{if(graph&&currentNetwork===null)renderNetworks();});
    handle(async()=>{await reload();const asked=new URLSearchParams(window.location.search).get('network');openNetwork(byId(graph.networks,asked)?asked:null);const account=Number(new URLSearchParams(window.location.search).get('account'));if(account && canEdit && canSeeCustomers){pendingCustomer=await $wire.customer(account);returnToCustomer=true;setMode('add');if(pendingCustomer.place)map.setView(point(pendingCustomer.place),18);show('Set customer location', 'form');panel.append(node('p',`Tap the map to set ${pendingCustomer.name}'s location.`));panel.append(button('Cancel and return',()=>window.location.assign(pendingCustomer.return_url)));}});
})();
</script>
@endscript
