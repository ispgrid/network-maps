<section class="nm-workspace" wire:ignore>
    <div class="nm-header">
        <div><h1>{{ __('Network Maps') }}</h1><p>{{ __('Document and trace the fibre network.') }}</p></div>
        <input id="nm-search" type="search" placeholder="{{ __('Search the map') }}" aria-label="{{ __('Search the map') }}">
    </div>
    <div class="nm-frame">
        <div id="nm-map" aria-label="{{ __('Fibre network map') }}"></div>
        <div id="nm-message" class="nm-message" role="status" hidden></div>
        <aside id="nm-panel" class="nm-panel" aria-label="{{ __('Map details') }}" hidden></aside>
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
<style>
.nm-workspace{font-family:Geist,system-ui,sans-serif;color:#141414;font-weight:600}.nm-header{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.nm-header h1{font-size:24px;font-weight:800;margin:0}.nm-header p{margin:0;color:#525252}.nm-header input{max-width:320px;width:100%;min-height:44px;border:1px solid #d4d4d4;border-radius:9px;padding:8px 12px}.nm-frame{position:relative;height:min(78vh,900px);min-height:500px;overflow:hidden;border:1px solid #d4d4d4;border-radius:15px;background:#e5eee6}.nm-frame #nm-map{position:absolute;inset:0}.nm-panel{position:absolute;z-index:650;right:14px;top:14px;bottom:14px;width:340px;max-width:calc(100% - 28px);overflow:auto;background:white;border:1px solid #ddd;border-radius:14px;padding:18px;box-shadow:0 8px 30px #0002}.nm-panel h2{font-size:20px;font-weight:800;margin:0 35px 8px 0}.nm-panel h3{font-size:15px;font-weight:800;margin:18px 0 8px}.nm-panel p{margin:8px 0}.nm-panel label{display:block;margin:10px 0;color:#404040}.nm-panel input,.nm-panel select{display:block;width:100%;min-height:44px;border:1px solid #bbb;border-radius:8px;padding:8px;background:#fff;color:#141414}.nm-panel button,.nm-dock button{min-height:44px;border-radius:9px;padding:8px 12px;font-weight:700;cursor:pointer}.nm-panel button{border:1px solid #d4d4d4;background:#fff;color:#141414;margin:4px 4px 4px 0}.nm-panel .primary{background:#15803d;color:#fff;border-color:#15803d}.nm-panel .close{float:right;min-width:44px}.nm-panel .notice{background:#fff7ed;color:#7c2d12;padding:10px;border-radius:8px}.nm-dock{position:absolute;z-index:700;bottom:16px;left:50%;transform:translateX(-50%);display:flex;gap:4px;background:#141b17;padding:6px;border-radius:14px;max-width:calc(100% - 24px)}.nm-dock button{border:0;background:transparent;color:white;white-space:nowrap}.nm-dock button.active{background:#22c55e;color:#102b19}.nm-message{position:absolute;z-index:750;left:15px;top:15px;max-width:80%;padding:10px 12px;border-radius:9px;background:#fff7ed;color:#7c2d12;box-shadow:0 4px 14px #0002}.nm-pin{border-radius:50%;background:#15803d;border:3px solid white;box-shadow:0 1px 5px #0008;width:22px;height:22px}.nm-pin.pop,.nm-pin.closure,.nm-pin.splitter{border-radius:6px;width:30px;height:30px;text-align:center;color:white;font-size:10px;line-height:24px}.nm-pin.closure{background:#334155}.nm-pin.splitter{background:#b45309}.nm-pin.pole{width:17px;height:17px;background:#526d58}.nm-pin.inactive{background:#737373}.nm-pin.affected{background:#b91c1c}.nm-pin.unknown{background:#a16207}.nm-fibre-label{background:#fff;border:1px solid #9ca3af;border-radius:5px;color:#17241a;padding:2px 5px;font-weight:800;font-size:12px;white-space:nowrap}.nm-result{display:block;width:100%;text-align:left}.nm-toolbar{display:flex;gap:5px;flex-wrap:wrap}.nm-panel ul{padding-left:20px}.nm-panel li{margin:6px 0}@media(max-width:760px){.nm-header{align-items:stretch;flex-direction:column}.nm-frame{height:75dvh;min-height:460px}.nm-panel{top:auto;left:0;right:0;bottom:0;width:100%;max-width:none;max-height:55%;border-radius:20px 20px 0 0;padding:18px 16px 85px}.nm-dock{bottom:calc(10px + env(safe-area-inset-bottom));width:calc(100% - 20px);justify-content:space-around}.nm-dock button{font-size:12px;padding:7px}.nm-header h1{font-size:20px}}
</style>
<style>.nm-reopen{position:absolute;z-index:690;right:14px;bottom:84px;min-height:44px;padding:8px 12px;background:white;border:1px solid #bbf7d0;border-radius:9px;color:#166534;font-weight:700}.nm-reopen[hidden]{display:none}
.nm-marker.leaflet-marker-icon{display:flex;align-items:center;justify-content:center}
.nm-pin.end{width:16px;height:16px;background:#fff;border-color:#334155}
.nm-panel button:disabled{opacity:.45;cursor:not-allowed}
.nm-panel.compact{bottom:auto}
@media(max-width:760px){.nm-dock{bottom:calc(40px + env(safe-area-inset-bottom))}.nm-panel{padding-bottom:112px}.nm-reopen{bottom:108px}.nm-panel.compact{bottom:0;padding:12px 16px 106px}.nm-panel.compact h2{font-size:17px;margin-bottom:2px}.nm-panel.compact p{margin:2px 0 6px}.nm-header p{display:none}.nm-header input{max-width:none}.nm-frame{height:calc(100dvh - 195px);min-height:380px}}
</style>
@endassets

@script
<script>
(() => {
    const root = document.querySelector('.nm-workspace');
    const panel = root.querySelector('#nm-panel');
    const message = root.querySelector('#nm-message');
    const reopen = root.querySelector('#nm-reopen');
    const search = root.querySelector('#nm-search');
    const labelToggle = root.querySelector('#nm-label-toggle');
    const canEdit = @js(auth()->user()->can('edit-network-maps'));
    const canSeeCustomers = @js(auth()->user()->can('view-customers'));
    const basemapStyle = @js(config('network-maps.basemap_style'));
    const basemapAttribution = @js(config('network-maps.basemap_attribution'));
    let mode = 'select', graph = null, map = null, drawing = null, cutIds = [], simulation = null, trace = null, pendingCustomer = null, returnToCustomer = false;
    const notify = text => { message.textContent = text; message.hidden = false; };
    const node = (tag, text, className) => { const item = document.createElement(tag); if (text != null) item.textContent = text; if (className) item.className = className; return item; };
    const button = (text, fn, className) => { const b = node('button', text, className); b.type = 'button'; b.addEventListener('click', fn); return b; };
    const field = (label, value, type = 'text') => { const l = node('label', label); const input = document.createElement('input'); input.type = type; input.value = value ?? ''; l.append(input); panel.append(l); return input; };
    const choose = (label, entries) => { const l = node('label', label), select = document.createElement('select'); entries.forEach(([value, text]) => { const option = node('option', text); option.value = value; select.append(option); }); l.append(select); panel.append(l); return select; };
    const coreChoices = cable => { const colours=['Blue','Orange','Green','Brown','Slate','White','Red','Black','Yellow','Violet','Rose','Aqua']; return Array.from({length:Number(cable.cores)},(_,i)=>[i+1,`${i+1} ${colours[i%12]}${cable.cores>12?`, tube ${Math.floor(i/12)+1}`:''}`]); };
    const replaceChoices = (select, entries) => { select.replaceChildren(...entries.map(([value,text])=>{const option=node('option',text);option.value=value;return option;})); };
    const show = title => { panel.replaceChildren(); panel.classList.remove('compact'); panel.hidden = false; reopen.hidden=true; panel.append(button('×', () => { panel.hidden = true; reopen.hidden=false; }, 'close')); panel.append(node('h2', title)); };
    reopen.addEventListener('click',()=>{panel.hidden=false;reopen.hidden=true;});
    const send = async (method, ...values) => { const answer = await $wire[method](...values); if (answer?.error) throw Object.assign(new Error(answer.error), {refused: true, stale: answer.stale}); return answer?.result; };
    const handle = async fn => {
        try { message.hidden = true; await fn(); } catch (error) {
            if (error.stale) { try { await reload(); } catch (failed) {} notify('Someone else changed this while you had it open. Your change was not saved, and what you typed is still here. Open the item again to see the latest version, then make your change.'); }
            else if (error.refused) notify(`Not saved. ${error.message}`);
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
    const layers = {places: null, cables: null, labels: null, draft: null};
    labelToggle.addEventListener('click',()=>{if(!map)return;const visible=map.hasLayer(layers.labels);if(visible)map.removeLayer(layers.labels);else layers.labels.addTo(map);labelToggle.setAttribute('aria-pressed',String(!visible));});
    function render() {
        Object.values(layers).forEach(layer => layer.clearLayers());
        graph.cables.forEach(cable => {
            const points = cablePoints(cable); if (points.length < 2) return;
            const selected = cutIds.includes(Number(cable.id));
            const traced = trace?.trace?.hops?.some(h => Number(h.cable_id) === Number(cable.id));
            const line = L.polyline(points, {color:selected?'#b91c1c':traced?'#7c3aed':cable.kind==='feeder'?'#2563eb':cable.kind==='drop'?'#0d9488':'#ea850c',weight:traced?7:cable.kind==='drop'?3:5,dashArray:selected?'4 7':cable.kind==='drop'?'4 5':null});
            line.on('click', event => { L.DomEvent.stopPropagation(event); if (mode === 'add') return addOnFibre(cable, points, event.latlng); if (mode === 'draw' || mode === 'edit-route') return tapMap(event.latlng); if (mode === 'cut') { const id=Number(cable.id); cutIds=cutIds.includes(id)?cutIds.filter(x=>x!==id):[...cutIds,id]; return runSimulation(); } cablePanel(cable); });
            line.addTo(layers.cables);
            if (cable.name) { const mid=points[Math.floor((points.length-1)/2)], labelMarker=L.marker(mid,{interactive:false,icon:L.divIcon({className:'',html:'<span class="nm-fibre-label"></span>',iconSize:null})}); labelMarker.on('add', function(){ const label=this.getElement()?.querySelector('.nm-fibre-label'); if(label) label.textContent=cable.name; }); labelMarker.addTo(layers.labels); }
        });
        graph.places.forEach(place => {
            const kind=place.kind, id=Number(place.id), flag=simulation?.affected?.includes(id)?' affected':simulation?.unknown?.includes(id)?' unknown':kind==='customer'&&(!place.account||Number(place.account.status_id)!==1)?' inactive':'';
            const icon=L.divIcon({className:'nm-marker',html:`<div class="nm-pin ${kind}${flag}">${kind==='pop'?'POP':kind==='closure'?'JC':kind==='splitter'?'FDB':''}</div>`,iconSize:[30,30],iconAnchor:[15,15]});
            const marker=L.marker(point(place),{icon}).bindTooltip(String(place.name),{direction:'bottom'});
            marker.on('click', event => { L.DomEvent.stopPropagation(event); chooseNearby(place); });
            marker.addTo(layers.places);
        });
        drawDraft();
    }
    function drawDraft() {
        layers.draft?.clearLayers();
        if (!drawing) return;
        const start = drawing.cable ? byId(graph.places, drawing.cable.from_place_id) : drawing.from, end = drawing.cable && byId(graph.places, drawing.cable.to_place_id);
        const points = [start, ...drawing.waypoints.map(w => w.pole_id ? byId(graph.places, w.pole_id) : w), end].filter(Boolean).map(point);
        L.polyline(points, {className:'nm-draft', color:'#141414', weight:4, dashArray:'2 8', interactive:false}).addTo(layers.draft);
        L.circleMarker(points[end ? points.length - 2 : points.length - 1], {className:'nm-draft', radius:7, color:'#141414', fillColor:'#fff', fillOpacity:1, interactive:false}).addTo(layers.draft);
    }
    async function reload() { graph = await $wire.snapshot(); render(); }
    function chooseNearby(place){
        if(mode==='add'&&pendingCustomer){const customer=pendingCustomer;pendingCustomer=null;return addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'customer',customer);}
        const center=map.latLngToContainerPoint(point(place));
        const nearby=graph.places.filter(p=>{const other=map.latLngToContainerPoint(point(p));return Math.hypot(center.x-other.x,center.y-other.y)<=24;});
        const activate=p=>{if(mode==='draw')drawPoint(p);else if(mode==='edit-route'&&p.kind==='pole'){drawing.waypoints.push({pole_id:Number(p.id),loop_metres:0});routeEditor();}else placePanel(p);};
        if(nearby.length<2)return activate(place);
        show('Choose equipment here');nearby.forEach(p=>panel.append(button(`${p.name} (${p.kind})`,()=>activate(p),'nm-result')));
    }
    function setMode(next) { mode=next; drawing=null; trace=null; root.querySelectorAll('[data-mode]').forEach(b=>b.classList.toggle('active',b.dataset.mode===next)); drawDraft(); }
    function nearestOnRoute(points, latlng) {
        const cos=Math.cos(latlng.lat*Math.PI/180);let best=null;
        points.slice(1).forEach((b,i)=>{const a=points[i],dx=(b[1]-a[1])*cos,dy=b[0]-a[0],t=Math.max(0,Math.min(1,((latlng.lng-a[1])*cos*dx+(latlng.lat-a[0])*dy)/(dx*dx+dy*dy||1))),lat=a[0]+t*dy,lng=a[1]+t*(b[1]-a[1]),gap=Math.hypot((latlng.lng-lng)*cos,latlng.lat-lat);if(!best||gap<best.gap)best={gap,lat,lng};});
        return {lat:Number(best.lat.toFixed(7)),lng:Number(best.lng.toFixed(7))};
    }
    function addOnFibre(cable, points, latlng) { return pendingCustomer ? tapMap(latlng) : addForm(nearestOnRoute(points, latlng), cable.kind==='drop'?'pole':'closure'); }
    function tapMap(latlng) {
        if(mode==='add'){addForm(latlng,'pole',pendingCustomer);pendingCustomer=null;}
        else if(mode==='draw'&&!drawing)notify('Tap the equipment where the cable starts.');
        else if(mode==='draw'){drawing.waypoints.push({latitude:latlng.lat,longitude:latlng.lng,loop_metres:0});drawSheet();}
        else if(mode==='edit-route'&&drawing){drawing.waypoints.push({latitude:latlng.lat,longitude:latlng.lng,loop_metres:0});routeEditor();}
    }
    function addForm(latlng, chosenKind='pole', account=null, mountedPole=null) {
        show(account ? 'Set customer location' : 'Add equipment');
        const kind=choose('Type',account?[['customer','Customer']]:[['pole','Pole'],['pop','POP'],['closure','Joint closure'],['splitter','Splitter box']]); kind.value=account?'customer':chosenKind;
        const name=field('Name',account?.name || ''), latitude=field('Latitude',latlng.lat,'number'), longitude=field('Longitude',latlng.lng,'number');
        latitude.step=longitude.step='0.0000001';
        if(mountedPole)panel.append(node('p',`Mounted on ${mountedPole.name}`));
        panel.append(button('Save location',()=>handle(async()=>{ const existing=account?.place; const saved=await send('savePlace',{kind:kind.value,name:name.value,latitude:latitude.value,longitude:longitude.value,account_id:account?.id ?? null,mounted_on_id:mountedPole && ['closure','splitter'].includes(kind.value) ? Number(mountedPole.id) : null},existing?.id ?? null,existing?.revision ?? null); if(account && returnToCustomer){window.location.assign(account.return_url);return;} await reload(); setMode('select'); if(['closure','splitter'].includes(saved.kind))placePanel(byId(graph.places,saved.id));else panel.hidden=true; notify('Location saved.'); }), 'primary'));
        panel.append(button('Cancel',()=>{if(account && returnToCustomer){window.location.assign(account.return_url);return;}setMode('select');panel.hidden=true;}));
    }
    function placePanel(place) {
        show(place.name); panel.append(node('p',place.kind));
        if(place.kind==='customer' && place.account) {const labels={1:'Active',2:'Inactive',3:'Suspended',4:'Terminated'};panel.append(node('p',`Account: ${place.account.username}, ${labels[place.account.status_id] || 'unknown'}`));if(place.account.expiry)panel.append(node('p',`Expiry: ${place.account.expiry}`));}
        panel.append(node('p',`${Number(place.latitude).toFixed(7)}, ${Number(place.longitude).toFixed(7)}`));
        if(place.kind==='customer' && canSeeCustomers) panel.append(button('Trace to POP',()=>handle(async()=>{trace=await $wire.traceCustomer(Number(place.id));render();showTrace(place,trace);}),'primary'));
        if(canEdit) panel.append(button('Edit details',()=>editPlace(place)));
        if(canEdit && place.kind==='pole') {
            panel.append(button('Mount joint closure',()=>addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'closure',null,place)));
            panel.append(button('Mount splitter box',()=>addForm({lat:Number(place.latitude),lng:Number(place.longitude)},'splitter',null,place)));
        }
        if(canEdit)panel.append(button('Delete equipment',()=>{if(confirm('Delete this equipment? Connected fibre ends will be kept where possible.'))handle(async()=>{await send('deletePlace',Number(place.id),Number(place.revision));await reload();panel.hidden=true;notify('Equipment deleted.');});}));
        if(place.kind==='closure' && canEdit) {cutInPanel(place);splicePanel(place);}
        if((place.kind==='closure'||place.kind==='splitter') && canEdit) splitterPanel(place);
    }
    function editPlace(place) {
        show('Edit equipment'); const name=field('Name',place.name), lat=field('Latitude',place.latitude,'number'), lng=field('Longitude',place.longitude,'number');lat.step=lng.step='0.0000001';
        panel.append(button('Save changes',()=>handle(async()=>{await send('savePlace',{kind:place.kind,name:name.value,latitude:lat.value,longitude:lng.value,account_id:place.account_id,mounted_on_id:place.mounted_on_id,notes:place.notes},Number(place.id),Number(place.revision));await reload();panel.hidden=true;notify('Changes saved.');}),'primary'));
        panel.append(button('Cancel',()=>placePanel(place)));
    }
    function cablePanel(cable) {
        show(cable.name || 'Fibre'); panel.append(node('p',`${cable.kind} · ${cable.cores} cores`)); panel.append(node('p',`${byId(graph.places,cable.from_place_id)?.name || 'Unknown'} to ${byId(graph.places,cable.to_place_id)?.name || 'Unknown'}`));
        if(canEdit)panel.append(button('Delete fibre',()=>{if(confirm('Delete this fibre and its connections? Other fibres will be kept.'))handle(async()=>{await send('deleteCable',Number(cable.id),Number(cable.revision));await reload();panel.hidden=true;notify('Fibre deleted.');});}));
        if(canEdit)panel.append(button('Edit fibre',()=>editCable(cable)));
        if(canEdit)panel.append(button('Edit route and pole loops',()=>{setMode('edit-route');drawing={cable,waypoints:graph.waypoints.filter(w=>Number(w.cable_id)===Number(cable.id)).sort((a,b)=>a.position-b.position).map(w=>({pole_id:w.pole_id?Number(w.pole_id):null,latitude:w.latitude,longitude:w.longitude,loop_metres:Number(w.loop_metres)}))};routeEditor();}));
        const atPop=[cable.from_place_id,cable.to_place_id].some(id=>byId(graph.places,id)?.kind==='pop');
        if(canEdit && atPop){
            panel.append(node('h3','POP PON assignments'));let assignments={};try{assignments=JSON.parse(cable.pon_cores||'{}');}catch(error){panel.append(node('p','PON assignments could not be read.','notice'));return;}
            Object.entries(assignments).forEach(([port,core])=>{const row=node('p',`PON ${port}: core ${core}`);row.append(button('Remove',()=>handle(async()=>{delete assignments[port];await send('savePons',Number(cable.id),assignments,Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));})));panel.append(row);});
            const pon=field('PON number',1,'number'),core=choose('Fibre core',coreChoices(cable));pon.min=1;pon.max=256;
            panel.append(button('Assign PON',()=>handle(async()=>{assignments[Number(pon.value)]=Number(core.value);await send('savePons',Number(cable.id),assignments,Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));}),'primary'));
        }
        if(mode==='cut') panel.append(button('Simulate cut',()=>{cutIds=[...new Set([...cutIds,Number(cable.id)])];runSimulation();}));
    }
    function editCable(cable){
        show('Edit fibre');const name=field('Fibre name',cable.name),cores=field('Number of cores',cable.cores,'number'),slack=field('Extra slack (metres)',cable.slack_metres,'number'),fromLoop=field('Start loop (metres)',cable.loop_from_metres,'number'),toLoop=field('End loop (metres)',cable.loop_to_metres,'number');
        cores.min=1;cores.max=288;[slack,fromLoop,toLoop].forEach(input=>{input.min=0;input.step='0.01';});
        panel.append(button('Save fibre',()=>handle(async()=>{await send('saveCable',{name:name.value,kind:cable.kind,from_place_id:Number(cable.from_place_id),to_place_id:Number(cable.to_place_id),cores:Number(cores.value),slack_metres:slack.value,loop_from_metres:fromLoop.value,loop_to_metres:toLoop.value},Number(cable.id),Number(cable.revision));await reload();cablePanel(byId(graph.cables,cable.id));notify('Fibre saved.');}),'primary'));
        panel.append(button('Cancel',()=>cablePanel(cable)));
    }
    function routeEditor(){
        if(!drawing||!drawing.cable)return;drawDraft();const draft=drawing,cable=draft.cable;show('Edit fibre route');panel.append(node('p','Tap a pole or the map to add a point. Changes are saved only when you press Save route.'));
        draft.waypoints.forEach((waypoint,index)=>{const row=node('div');row.append(node('p',`${index+1}. ${waypoint.pole_id?byId(graph.places,waypoint.pole_id)?.name||'Pole':'Map bend'}`));const input=document.createElement('input');input.type='number';input.min=0;input.step='0.01';input.value=waypoint.loop_metres;input.setAttribute('aria-label',`Loop at point ${index+1}, metres`);input.onchange=()=>waypoint.loop_metres=input.value;row.append(input);row.append(button('Remove',()=>{draft.waypoints.splice(index,1);routeEditor();}));if(index>0)row.append(button('Move up',()=>{[draft.waypoints[index-1],draft.waypoints[index]]=[draft.waypoints[index],draft.waypoints[index-1]];routeEditor();}));panel.append(row);});
        panel.append(button('Save route',()=>handle(async()=>{await send('saveCable',{name:cable.name,kind:cable.kind,from_place_id:Number(cable.from_place_id),to_place_id:Number(cable.to_place_id),cores:Number(cable.cores),waypoints:draft.waypoints},Number(cable.id),Number(cable.revision));await reload();setMode('select');cablePanel(byId(graph.cables,cable.id));notify('Route saved.');}),'primary'));
        panel.append(button('Cancel',()=>{setMode('select');cablePanel(cable);}));
    }
    function splicePanel(place) {
        panel.append(node('h3','Splices'));
        const attached=graph.cables.filter(c=>Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id));
        graph.connections.filter(c=>Number(c.place_id)===Number(place.id)&&c.kind==='splice').forEach(connection=>{
            const ends=graph.core_ends.filter(e=>Number(e.connection_id)===Number(connection.id));
            const row=node('p',ends.map(e=>`${byId(graph.cables,e.cable_id)?.name || 'Fibre'} core ${e.core_number}`).join(' to '));
            row.append(button('Remove',()=>handle(async()=>{await send('removeSplice',Number(place.id),Number(connection.id),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}))); panel.append(row);
        });
        if(attached.length<2){panel.append(node('p','Two fibres need to end at this closure.'));return;}
        const a=choose('First fibre',attached.map(c=>[c.id,c.name || `Fibre ${c.id}`]));
        const ac=choose('First core',coreChoices(attached[0]));
        const b=choose('Second fibre',attached.map(c=>[c.id,c.name || `Fibre ${c.id}`]));b.value=String(attached[1].id);
        const bc=choose('Second core',coreChoices(attached[1]));
        const update=(c,s)=>replaceChoices(s,coreChoices(byId(attached,c.value)));a.onchange=()=>update(a,ac);b.onchange=()=>update(b,bc);
        panel.append(button('Add splice',()=>handle(async()=>{await send('splice',Number(place.id),Number(a.value),Number(ac.value),Number(b.value),Number(bc.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}),'primary'));
        panel.append(button('Splice matching cores',()=>handle(async()=>{const result=await send('spliceMatching',Number(place.id),Number(a.value),Number(b.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify(`${result.added} added, ${result.skipped} occupied cores skipped.`);}))); 
    }
    function cutInPanel(place){
        const nearSegment=(p,a,b)=>{const scale=111320,cos=Math.cos(p[0]*Math.PI/180),x=(p[1]-a[1])*cos*scale,y=(p[0]-a[0])*scale,dx=(b[1]-a[1])*cos*scale,dy=(b[0]-a[0])*scale,t=Math.max(0,Math.min(1,(x*dx+y*dy)/(dx*dx+dy*dy||1)));return Math.hypot(x-t*dx,y-t*dy)<=3;};
        const passing=graph.cables.filter(c=>{if(c.kind==='drop'||Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id))return false;if(place.mounted_on_id)return graph.waypoints.some(w=>Number(w.cable_id)===Number(c.id)&&Number(w.pole_id)===Number(place.mounted_on_id));const points=cablePoints(c);return points.slice(1).some((p,i)=>nearSegment(point(place),points[i],p));});
        if(!passing.length)return;
        panel.append(node('h3','Passing fibres'));
        passing.forEach(cable=>panel.append(button(`Cut in ${cable.name || 'fibre'}`,()=>cutInForm(place,cable))));
    }
    function cutInForm(place,cable){
        show('Name the two fibres');panel.append(node('p','Keep the suggested names or change them before cutting in.'));
        const first=field('First fibre',cable.name?`${cable.name} (1)`:''),second=field('Second fibre',cable.name?`${cable.name} (2)`:'');
        panel.append(button('Cut in and splice',()=>handle(async()=>{const result=await send('cutIn',Number(cable.id),Number(place.id),first.value,second.value,Number(cable.revision),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify(`Fibre cut in. ${result.spliced} used cores spliced through.`);}),'primary'));
        panel.append(button('Cancel',()=>placePanel(place)));
    }
    function splitterPanel(place) {
        panel.append(node('h3',place.kind==='closure'?'Splitters inside':'Splitter connections'));
        const splitters=graph.connections.filter(c=>Number(c.place_id)===Number(place.id)&&c.kind==='splitter');
        const attached=graph.cables.filter(c=>Number(c.from_place_id)===Number(place.id)||Number(c.to_place_id)===Number(place.id));
        splitters.forEach((splitter,index)=>{
            panel.append(node('p',`Splitter ${index+1}, 1:${splitter.ratio}`));
            graph.core_ends.filter(e=>Number(e.connection_id)===Number(splitter.id)).forEach(end=>{
                const row=node('p',`${end.role}${end.port_number?' '+end.port_number:''}: ${byId(graph.cables,end.cable_id)?.name||'Fibre'} core ${end.core_number}`);
                row.append(button('Remove',()=>handle(async()=>{await send('removeSplitterAssignment',Number(place.id),Number(splitter.id),Number(end.id),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));})));panel.append(row);
            });
            const outputs=graph.core_ends.filter(e=>Number(e.connection_id)===Number(splitter.id)&&e.role==='output'&&e.port_number);
            if(place.kind==='splitter'&&outputs.length>=2){
                const options=outputs.map(end=>[end.cable_id,`Port ${end.port_number}: ${byId(graph.cables,end.cable_id)?.name||'Customer drop'}`]);
                const first=choose('Swap first customer',options),second=choose('Swap second customer',options);second.value=String(options[1][0]);
                panel.append(button('Swap ports',()=>handle(async()=>{await send('swapSplitterPorts',Number(place.id),Number(splitter.id),Number(first.value),Number(second.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));notify('Customer ports swapped.');})));
            }
            if(attached.length){
                const role=choose('Connection',[['input','Input'],['output','Output']]),port=field('Output port',1,'number'),cable=choose('Fibre',attached.map(c=>[c.id,c.name||`Fibre ${c.id}`])),core=choose('Core',coreChoices(attached[0]));port.min=1;port.max=splitter.ratio;cable.onchange=()=>replaceChoices(core,coreChoices(byId(attached,cable.value)));
                panel.append(button('Connect core',()=>handle(async()=>{await send('assignSplitter',Number(place.id),Number(splitter.id),role.value,role.value==='output'?Number(port.value):null,Number(cable.value),Number(core.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));}),'primary'));
            }
        });
        if(place.kind==='closure'||splitters.length===0){const ratio=choose('Splitter ratio',[2,4,8,16,32,64].map(n=>[n,`1:${n}`]));ratio.value='8';panel.append(button('Add splitter',()=>handle(async()=>{await send('createSplitter',Number(place.id),Number(ratio.value),Number(place.revision));await reload();placePanel(byId(graph.places,place.id));})));}
    }
    function findCustomerPanel(){show('Find customer');const query=field('Name or username','');const results=node('div');panel.append(button('Search',()=>handle(async()=>{const matches=await $wire.findCustomers(query.value);results.replaceChildren();if(!matches.length)results.append(node('p','No matching customer.'));matches.forEach(customer=>results.append(button(`${customer.name} (${customer.username})`,()=>handle(async()=>{pendingCustomer=await $wire.customer(Number(customer.id));panel.hidden=true;notify(`Tap the map to place ${customer.name}.`);}), 'nm-result')));})));panel.append(results);}
    function drawSheet() {
        const count=drawing.waypoints.length;show('Draw cable');panel.classList.add('compact');
        panel.append(node('p',`${count} route ${count===1?'point':'points'} from ${drawing.from.name}. Tap a pole, a bend or the end.`));
        const undo=button('Undo point',()=>{drawing.waypoints.pop();drawSheet();});undo.disabled=!count;panel.append(undo);
        panel.append(button('Cancel drawing',()=>{setMode('select');panel.hidden=true;}));drawDraft();
        const last=drawing.waypoints.at(-1),place=last?(last.pole_id?byId(graph.places,last.pole_id):last):drawing.from;
        if(window.innerWidth<=760)map.panInside(point(place),{paddingTopLeft:[50,70],paddingBottomRight:[50,panel.offsetHeight+30]});
    }
    function drawPoint(place) {
        if(!drawing){message.hidden=true;drawing={from:place,waypoints:[]};drawSheet();return;}
        if(Number(place.id)===Number(drawing.from.id))return notify('The cable starts here. Tap the next pole, a bend or the end.');
        if(place.kind==='pole'){
            if(drawing.waypoints.some(w=>Number(w.pole_id)===Number(place.id)))return notify(`${place.name} is already on this route.`);
            show(place.name);panel.classList.add('compact');panel.append(node('p','Continue the route through this pole or finish the fibre here.'));
            panel.append(button('Add as route point',()=>{drawing.waypoints.push({pole_id:Number(place.id),loop_metres:0});drawSheet();},'primary'));panel.append(button('Finish at this pole',()=>finishCable(place)));panel.append(button('Back',drawSheet));return;
        }
        finishCable(place);
    }
    function finishCable(end) {
        const draft=drawing;show('Save cable');panel.append(button('Back to drawing',drawSheet));panel.append(node('p',`${draft.from.name} to ${end.name}`));const name=field('Fibre name',''), kind=choose('Type',[['feeder','Feeder'],['distribution','Distribution'],['drop','Drop']]), cores=field('Number of cores',12,'number');cores.min=1;cores.max=288;
        panel.append(button('Save cable',()=>handle(async()=>{await send('saveCableWithPoleEnds',{name:name.value,kind:kind.value,from_place_id:Number(draft.from.id),to_place_id:Number(end.id),cores:Number(cores.value),waypoints:draft.waypoints});await reload();setMode('select');panel.hidden=true;notify('Cable saved.');}),'primary'));
        panel.append(button('Cancel',()=>{setMode('select');panel.hidden=true;}));
    }
    function showTrace(place,result){show(`Trace ${place.name}`);const t=result.trace;panel.append(node('p',t.status==='complete'?`Complete path to PON ${t.pon}`:t.reason || 'The path is incomplete.',t.status==='complete'?'':'notice')); if(result.power){const p=result.power;panel.append(node('p',`Estimated receive power: ${Number(p.estimatedReceiveDbm).toFixed(1)} dBm`));panel.append(node('p',`Estimate only: ${Number(p.lengthMetres).toFixed(0)} m of fibre, OLT ${Number(p.oltTransmitDbm).toFixed(1)} dBm, fibre ${Number(p.fibreLossDb).toFixed(2)} dB, splitters ${Number(p.splitterLossDb).toFixed(2)} dB, splices ${Number(p.spliceLossDb).toFixed(2)} dB, connectors ${Number(p.connectorLossDb).toFixed(2)} dB.`));}const list=node('ul');t.hops.forEach(h=>list.append(node('li',`${byId(graph.cables,h.cable_id)?.name || 'Fibre'} core ${h.core}`)));panel.append(list);panel.append(button('Clear trace',()=>{trace=null;render();panel.hidden=true;}));}
    function runSimulation(){return handle(async()=>{simulation=await $wire.simulateCuts(cutIds);render();show('Cut simulation');if(cutIds.length){panel.append(node('h3','Simulated cuts'));cutIds.forEach(id=>{const row=node('p',byId(graph.cables,id)?.name||'Fibre');row.append(button('Restore',()=>{cutIds=cutIds.filter(cableId=>cableId!==id);runSimulation();}));panel.append(row);});}panel.append(node('p',`${simulation.affected.length} confirmed affected, ${simulation.unknown.length} incomplete records.`));for(const [title,ids] of [['Affected',simulation.affected],['Needs a complete trace',simulation.unknown]]){if(ids.length){panel.append(node('h3',title));const list=node('ul');ids.forEach(id=>list.append(node('li',byId(graph.places,id)?.name || 'Customer unavailable')));panel.append(list);}}panel.append(node('p','This is a simulation. Saved fibre records are unchanged.','notice'));panel.append(button('Clear cuts',()=>{cutIds=[];simulation=null;render();panel.hidden=true;}));});}
    root.querySelectorAll('[data-mode]').forEach(b=>b.addEventListener('click',()=>{setMode(b.dataset.mode);pendingCustomer=null;if(mode==='add'){show('Add equipment');panel.append(node('p','Tap the map to place a pole, POP, closure or splitter box.'));if(canSeeCustomers)panel.append(button('Find a customer',findCustomerPanel));}if(mode==='draw')notify('Tap the cable start.');if(mode==='cut')notify('Tap a cable to simulate a cut.');}));
    search.addEventListener('input',()=>{if(!graph)return;const q=search.value.trim().toLowerCase();if(!q)return;const places=graph.places.filter(p=>String(p.name).toLowerCase().includes(q)),cables=graph.cables.filter(c=>String(c.name).toLowerCase().includes(q));show('Search results');if(!places.length&&!cables.length)panel.append(node('p','No matching equipment.'));places.slice(0,10).forEach(p=>panel.append(button(`${p.name} (${p.kind})`,()=>{map.setView(point(p),18);placePanel(p);},'nm-result')));cables.slice(0,10).forEach(c=>panel.append(button(c.name,()=>{const pts=cablePoints(c);if(pts.length)map.fitBounds(pts,{padding:[40,40],maxZoom:18});cablePanel(c);},'nm-result')));});
    if(typeof L==='undefined'){notify('The map library could not load. Check your connection and reload.');return;}
    map=L.map(root.querySelector('#nm-map')).setView([20.5937,78.9629],5);layers.places=L.layerGroup().addTo(map);layers.cables=L.layerGroup().addTo(map);layers.labels=L.layerGroup().addTo(map);layers.draft=L.layerGroup().addTo(map);
    const basemapUnavailable=()=>notify('The background map could not load. Network records remain available. Check your connection or map provider.');
    if(typeof L.maplibreGL==='function'){try{const base=L.maplibreGL({style:basemapStyle,attribution:basemapAttribution}).addTo(map);const gl=base.getMaplibreMap?.();if(gl){gl.on('error',basemapUnavailable);gl.on('load',()=>{if(message.textContent.startsWith('The background map'))message.hidden=true;});}else basemapUnavailable();}catch(error){basemapUnavailable();}}else basemapUnavailable();
    map.on('click',event=>tapMap(event.latlng));
    handle(async()=>{await reload();const visible=graph.places.map(point);if(visible.length)map.fitBounds(visible,{padding:[40,40],maxZoom:18});const account=Number(new URLSearchParams(window.location.search).get('account'));if(account && canEdit && canSeeCustomers){pendingCustomer=await $wire.customer(account);returnToCustomer=true;setMode('add');if(pendingCustomer.place)map.setView(point(pendingCustomer.place),18);show('Set customer location');panel.append(node('p',`Tap the map to set ${pendingCustomer.name}'s location.`));panel.append(button('Cancel and return',()=>window.location.assign(pendingCustomer.return_url)));}});
})();
</script>
@endscript
