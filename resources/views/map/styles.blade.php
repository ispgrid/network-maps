<style>
.nm{--nm-bg:#fff;--nm-soft:#f4f4f5;--nm-text:#141414;--nm-muted:#525252;--nm-line:#d9d9dc;--nm-field:#8b8b93;--nm-land:#e8eee8;--nm-green:#15803d;--nm-on-green:#fff;--nm-mint:#dcfce7;--nm-mint-text:#14532d;--nm-bad:#b91c1c;--nm-bad-soft:#fee2e2;--nm-warn:#854d0e;--nm-warn-soft:#fef3c7;--nm-shade:#0003;--nm-area:#22a055;color-scheme:light}
.dark .nm{--nm-bg:#1b1b1d;--nm-soft:#29292c;--nm-text:#f5f5f5;--nm-muted:#b8b8bd;--nm-line:#3b3b40;--nm-field:#85858e;--nm-land:#20251f;--nm-green:#22c55e;--nm-on-green:#0b2413;--nm-mint:#14532d;--nm-mint-text:#dcfce7;--nm-bad:#fca5a5;--nm-bad-soft:#4c1010;--nm-warn:#fcd34d;--nm-warn-soft:#40280a;--nm-shade:#0009;--nm-area:#4ade80;color-scheme:dark}
.nm{position:relative;display:flex;flex-direction:column;height:calc(100dvh - var(--nm-top,120px) - 2rem);min-height:520px;color:var(--nm-text);font:600 15px/1.4 Geist,system-ui,sans-serif;container:nm/inline-size}
.nm *,.nm-dialog{box-sizing:border-box}
.nm button{font:inherit;color:inherit;cursor:pointer}
.nm button:disabled{opacity:.45;cursor:not-allowed}
.nm [hidden]{display:none!important}
.nm :focus-visible{outline:3px solid #22c55e;outline-offset:2px}
.nm h2,.nm h3,.nm p{margin:0}
.nm small{font-size:13px}
.nm-busy,.nm-busy *{cursor:progress!important}
.nm-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
.nm-i{display:block;width:20px;height:20px;flex:none;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.nm-i.more{stroke-width:3.4}
.nm-quiet{color:var(--nm-muted)}
.nm .grow{flex:1;min-width:0}

.nm-header{position:relative;z-index:5;display:flex;align-items:center;gap:10px;margin-bottom:12px}
.nm-switch,.nm-square{display:flex;align-items:center;border:1px solid var(--nm-line);border-radius:11px;background:var(--nm-bg)}
.nm-switch{gap:12px;min-width:0;max-width:420px;min-height:48px;padding:4px 14px;text-align:left}
.nm-switch span{flex:1;min-width:0}
.nm-switch strong{display:block;overflow:hidden;font-size:18px;font-weight:800;line-height:1.2;text-overflow:ellipsis;white-space:nowrap}
.nm-switch small{display:block;color:var(--nm-muted);white-space:nowrap}
.nm-switch svg,.nm-square svg{width:20px;height:20px;flex:none}
.nm-square{justify-content:center;width:48px;height:48px;flex:none}
.nm-find{display:none}
.nm-search{position:relative;width:340px;margin-left:auto}
.nm-search input{width:100%;min-height:48px;padding:8px 14px;border:1px solid var(--nm-line);border-radius:11px;background:var(--nm-bg);color:var(--nm-text);font-size:16px}
.nm-search input::placeholder{color:var(--nm-muted);opacity:1}
.nm-menu{position:absolute;z-index:30;top:calc(100% + 6px);max-height:min(480px,62dvh);overflow:auto;padding:6px;border:1px solid var(--nm-line);border-radius:12px;background:var(--nm-bg);box-shadow:0 14px 40px var(--nm-shade)}
#nm-networks{left:0;width:320px;max-width:100%}
#nm-results{right:0;width:100%}
.nm-menu button{display:block;width:100%;min-height:46px;padding:6px 10px;border:0;border-radius:8px;background:none;text-align:left;overflow-wrap:anywhere}
.nm-menu button:hover,.nm-menu [aria-current=true]{background:var(--nm-soft)}
.nm-menu b{display:block;font-weight:700}
.nm-menu small{display:block;color:var(--nm-muted)}
.nm-menu p{padding:9px 10px 3px;color:var(--nm-muted);font-size:13px}
.nm-menu .nm-new{color:var(--nm-green);font-weight:700}
.nm-more{position:relative;flex:none}
.nm-more .nm-menu{right:0;width:270px}
.nm-more .nm-menu button{display:flex;align-items:center;gap:10px}
.nm-menu .red{color:var(--nm-bad)}

.nm-frame{position:relative;z-index:0;flex:1;min-height:0;overflow:hidden;border:1px solid var(--nm-line);border-radius:14px;background:var(--nm-land)}
#nm-map{position:absolute;inset:0;z-index:0}
.nm .leaflet-container{background:var(--nm-land);font:inherit}
.nm .leaflet-bar{border:1px solid var(--nm-line);border-radius:10px;overflow:hidden;box-shadow:none}
.nm .leaflet-bar a{width:42px;height:42px;border-color:var(--nm-line);background:var(--nm-bg);color:var(--nm-text);font-size:22px;line-height:42px}
.nm .leaflet-tooltip{border-color:var(--nm-line);background:var(--nm-bg);color:var(--nm-text);font-size:13px}
.nm .leaflet-tooltip-top::before{border-top-color:var(--nm-bg)}
.nm .leaflet-control-attribution{background:var(--nm-bg);color:var(--nm-text);font-size:13px;font-weight:400}
.nm .leaflet-control-attribution a{color:inherit;text-decoration:underline}
.nm-area{opacity:.17;fill:var(--nm-area);stroke:var(--nm-area)}
.nm-area.line{fill:none}
.nm-draft{stroke:var(--nm-text)}
.nm-marker.leaflet-marker-icon{display:grid;place-items:center}
.nm-pin{width:20px;height:20px;border:3px solid #fff;border-radius:50%;background:#16a34a;box-shadow:0 1px 5px #0008}
.nm-pin.pop,.nm-pin.closure,.nm-pin.splitter,.nm-pin.chamber,.nm-pin.building,.nm-pin.tower{display:grid;place-items:center;width:34px;height:34px;border-radius:9px;color:#fff;font-size:11px;font-weight:800}
.nm-pin.building{position:relative;background:#0e7490}.nm-pin.building.affected{background:#dc2626}.nm-pin .nm-i{width:20px;height:20px}
.nm-pin.building b{position:absolute;right:-13px;top:-13px;min-width:23px;padding:0 5px;border:2px solid #fff;border-radius:12px;background:#15803d;font-size:12px;line-height:19px;text-align:center}.nm-pin.building.affected b{background:#991b1b}
.nm-pin.tower{background:#18181b}.nm-radio{stroke:var(--nm-text)}.nm-radio.line{stroke:var(--nm-muted)}.nm-sector{fill:#0284c7;fill-opacity:.16;stroke:#0369a1;stroke-opacity:.6}.nm-sector.faded{opacity:.4}
.nm-pin.chamber{background:#57534e}.nm-under{stroke:#57534e}.dark .nm-under{stroke:#a8a29e}
.nm-pin.pop{background:#15803d}.nm-pin.closure{background:#334155}.nm-pin.splitter{background:#b45309}
.nm-pin.pole{width:15px;height:15px;background:#6b8571}
.nm-pin.end{width:16px;height:16px;border-color:#334155;background:#fff}
.nm-pin.inactive{background:#8b8b93}.nm-pin.affected{background:#dc2626}.nm-pin.unknown{background:#ca8a04}
.nm-pin.chosen{box-shadow:0 0 0 4px #22c55e,0 0 0 11px #22c55e55}
.nm-name{position:absolute;transform:translate(-50%,14px);color:var(--nm-text);font-size:13px;font-weight:700;line-height:1.2;white-space:nowrap;text-shadow:0 0 3px var(--nm-land),0 0 3px var(--nm-land),0 0 3px var(--nm-land),0 0 3px var(--nm-land)}
.nm-name.big{transform:translate(-50%,20px)}
.nm-name.cable{padding:1px 6px;border-radius:6px;background:var(--nm-bg);transform:translate(-50%,-50%);text-shadow:none}
.nm-plate{position:absolute;padding:5px 12px;border:1.5px solid var(--nm-text);border-radius:9px;background:var(--nm-bg);color:var(--nm-text);text-align:center;white-space:nowrap;transform:translateX(-50%);cursor:pointer}
.nm-plate b{display:block;max-width:220px;overflow:hidden;font-size:16px;font-weight:800;line-height:1.25;text-overflow:ellipsis}
.nm-plate small{display:block;color:var(--nm-muted);font-weight:600}

.nm-empty{position:absolute;inset:0;z-index:2;display:grid;place-content:center;justify-items:center;gap:6px;padding:20px 20px 90px;text-align:center;pointer-events:none}
.nm-empty strong{font-size:20px;font-weight:800}
.nm-empty>:not(button){padding:2px 10px;border-radius:8px;background:var(--nm-bg)}
.nm-empty button{pointer-events:auto}
.nm-say{position:absolute;z-index:3;left:50%;top:12px;display:flex;flex-wrap:wrap;align-items:center;gap:8px 10px;width:max-content;max-width:calc(100% - 140px);padding:8px 8px 8px 16px;border-radius:12px;background:var(--nm-warn-soft);color:var(--nm-warn);box-shadow:0 4px 16px var(--nm-shade);transform:translateX(-50%)}
.nm-say>span{flex:1 1 220px}
.nm-dock{position:absolute;z-index:3;left:50%;bottom:28px;display:flex;gap:6px;padding:6px;border-radius:15px;background:#18181b;box-shadow:0 6px 24px var(--nm-shade);transform:translateX(-50%)}
.nm-dock button{display:flex;align-items:center;gap:8px;min-height:46px;padding:0 16px;border:0;border-radius:10px;background:none;color:#fff;font-weight:700;white-space:nowrap}
.nm-dock svg{width:20px;height:20px}
.nm-dock .key{background:#22c55e;color:#0b2413}
.nm-dock .on,.nm-dock [aria-pressed=true]{background:#fff;color:#18181b}

/* Not fully solid: behind a solid card a browser can skip the map, and leaves a hole in the streets when the card gets smaller. */
.nm-card{position:absolute;z-index:4;right:14px;top:14px;width:370px;opacity:.999;max-height:calc(100% - 28px);overflow:auto;padding:16px;border:1px solid var(--nm-line);border-radius:16px;background:var(--nm-bg);box-shadow:0 10px 34px var(--nm-shade);overflow-wrap:anywhere}
.nm-title{display:flex;align-items:center;gap:10px}
.nm-title>div:not(.nm-more){flex:1;min-width:0}
.nm-title h2{font-size:20px;font-weight:800;line-height:1.2;overflow-wrap:anywhere}
.nm-title p{color:var(--nm-muted);font-size:14px}
.nm-badge{display:grid;place-items:center;width:38px;height:38px;flex:none;border-radius:10px;background:#334155;color:#fff;font-size:12px;font-weight:800}
.nm-badge.tower,.nm-badge.radio{background:#3f3f46}.nm-badge.building{background:#0e7490}.nm-badge.chamber{background:#57534e}.nm-badge.pop{background:#15803d}.nm-badge.splitter{background:#b45309}.nm-badge.customer{border-radius:50%;background:#15803d}.nm-badge.pole,.nm-badge.end{background:#526d58}.nm-badge.cable{background:#2563eb}.nm-badge.cut{background:#b91c1c}.nm-badge.off{background:#737373}
.nm-round{display:grid;place-items:center;width:42px;height:42px;flex:none;padding:0;border:0;border-radius:10px;background:none}
.nm .nm-round{color:var(--nm-muted)}
.nm .nm-round:hover{background:var(--nm-soft);color:var(--nm-text)}
.nm .nm-round.red{color:var(--nm-bad)}
.nm-facts{display:grid;gap:12px;margin:14px 0}
.nm-fibre strong{display:flex;justify-content:space-between;gap:10px;font-weight:700}
.nm-fibre strong span{color:var(--nm-muted);font-weight:600;white-space:nowrap}
.nm-dot{display:inline-block;width:17px;height:17px;flex:none;border:2px solid var(--ring);border-radius:50%;background:var(--c,transparent);vertical-align:-3px}
.nm-strip{display:flex;flex-wrap:wrap;gap:4px;margin-top:6px}
.nm-strip b{display:grid;place-items:center;width:30px;height:30px;border:2px dashed var(--nm-field);border-radius:7px;color:var(--nm-muted);font-size:13px}
.nm-strip .full{border:0;background:#15803d;color:#fff}
.nm-strip .off{background:#666}
.nm-row{display:flex;align-items:center;gap:9px}
.nm-row>span{min-width:0}.nm-row small{display:block}
.nm-big{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.nm-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 16px;border:1px solid var(--nm-line);border-radius:11px;background:var(--nm-bg);font-weight:700}
.nm-big .nm-btn{flex:1}
/* The buttons of a long card stay in view. */
.nm-card>.nm-big:last-child{position:sticky;bottom:-16px;z-index:2;margin:0 -16px -16px;padding:14px 16px 16px;background:var(--nm-bg)}
.nm .nm-btn{color:var(--nm-text)}
.nm .nm-btn.key{border-color:var(--nm-green);background:var(--nm-green);color:var(--nm-on-green)}
.nm .nm-btn.red{border-color:var(--nm-bad);color:var(--nm-bad)}
.nm-btn.small{min-height:40px;padding:0 12px}
.nm-btn.wide{width:100%;margin-top:16px}
.nm-tag{padding:2px 10px;border-radius:20px;background:var(--nm-soft);font-size:14px}
.nm-tag.good{background:var(--nm-mint);color:var(--nm-mint-text)}
.nm-alert{padding:10px 12px;border-radius:10px;background:var(--nm-warn-soft);color:var(--nm-warn)}
.nm-alert.bad{background:var(--nm-bad-soft);color:var(--nm-bad);font-size:17px;font-weight:800}
.nm-alert.good{background:var(--nm-mint);color:var(--nm-mint-text)}
form .nm-alert,.nm-tiles+.nm-alert{margin-top:12px}
.nm-who{display:flex;align-items:center;gap:9px;min-height:32px}
.nm-who>i,.nm-live{width:12px;height:12px;flex:none;border-radius:50%;background:#16a34a}
.nm-who .bad{background:#dc2626}.nm-who .warn{background:#ca8a04}.nm-live.off{background:#8b8b93}
.nm-facts h3{margin:8px 0 2px;font-size:15px;font-weight:800}
.nm-path{margin:14px 0;padding:0;list-style:none}
.nm-path li{position:relative;padding:0 0 4px 30px}
.nm-path li>b,.nm-path .nm-end,.nm-path .nm-quiet{display:block}
.nm-path .nm-end{font-weight:700}
.nm-path li::before{content:"";position:absolute;left:4px;top:4px;width:13px;height:13px;border:3px solid var(--nm-text);border-radius:50%;background:var(--nm-bg);z-index:1}
.nm-path li:not(:last-child)::after{content:"";position:absolute;left:8px;top:14px;bottom:-6px;width:5px;background:var(--c);box-shadow:0 0 0 1px var(--nm-field)}
.nm-leg{display:block;padding:7px 0 11px;color:var(--nm-muted);font-size:14px}
.nm-details{margin-top:12px}
.nm-details summary{min-height:40px;padding:8px 0;color:var(--nm-muted);cursor:pointer}
.nm-list{display:grid;gap:7px;margin-top:12px}
.nm-list .nm-btn{justify-content:flex-start;min-height:52px;padding:6px 12px;text-align:left}
.nm-list small{display:block;color:var(--nm-muted);font-weight:600}
.nm-step{display:flex;align-items:center;gap:6px;padding:4px 0;border-top:1px solid var(--nm-line)}
.nm-step span{flex:1;min-width:0}
.nm-step input{width:84px;min-height:42px;padding:4px 8px;border:1px solid var(--nm-field);border-radius:9px;background:var(--nm-bg);color:var(--nm-text);font-size:16px}

.nm-page{position:absolute;inset:0;z-index:10;display:flex;flex-direction:column;overflow:hidden;border:1px solid var(--nm-line);border-radius:14px;background:var(--nm-bg)}
.nm-page>.nm-title{padding:11px 14px;border-bottom:1px solid var(--nm-line)}
.nm-tabs{display:flex;gap:4px;padding:4px 10px 0;border-bottom:1px solid var(--nm-line)}
.nm .nm-tabs button{display:flex;align-items:center;gap:7px;min-height:42px;padding:0 12px;border:0;border-bottom:3px solid transparent;border-radius:0;background:none;color:var(--nm-muted);font-weight:700;white-space:nowrap}
.nm .nm-tabs [aria-selected=true]{border-color:var(--nm-green);color:var(--nm-text)}
.nm-has{width:8px;height:8px;border-radius:50%;background:var(--nm-green)}
.nm-note{display:flex;align-items:center;gap:9px;width:100%;min-height:44px;padding:9px 11px;border:0;border-radius:10px;background:var(--nm-soft);color:var(--nm-text);text-align:left}
.nm-note .nm-i{flex:none}
.nm-note>span{min-width:0}
.nm-note .text{display:-webkit-box;overflow:hidden;-webkit-box-orient:vertical;-webkit-line-clamp:2;font-weight:600;overflow-wrap:anywhere}
.nm-note small{display:block;color:var(--nm-muted);font-size:13px}
.nm-notes{display:grid;gap:14px;max-width:640px;margin:12px auto 0}
.nm-notes textarea{display:block;width:100%;min-height:130px;padding:10px 12px;border:1px solid var(--nm-field);border-radius:10px;background:var(--nm-bg);color:var(--nm-text);font:inherit;font-size:16px;resize:vertical}
.nm-notes .nm-alert{overflow-wrap:anywhere;white-space:pre-line}
.nm-shots{display:flex;flex-wrap:wrap;gap:10px}
.nm .nm-shots>*{position:relative;display:grid;place-items:center;align-content:center;gap:5px;width:120px;height:96px;overflow:hidden;padding:0;border:2px solid var(--nm-line);border-radius:12px;background:none;color:var(--nm-muted);font-weight:700;cursor:pointer}
.nm .nm-shots .add{border:2px dashed var(--nm-field)}
.nm-shots .add:focus-within{outline:3px solid var(--nm-green);outline-offset:2px}
.nm-shots .add input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}
.nm-shots img{width:100%;height:100%;object-fit:cover}
.nm-photo{display:block;max-width:100%;max-height:65dvh;margin:12px auto 0;border-radius:10px}
.nm-page [data-key=back]{color:var(--nm-text)}
.nm-scroll{flex:1;min-height:0;overflow:auto;padding:18px 16px 40px}
.nm-board{position:relative;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 110px;align-items:start;max-width:980px;margin:0 auto}
.nm-board.c3{grid-template-columns:minmax(0,1.35fr) minmax(0,.8fr) minmax(0,1fr)}
.nm-board.c4{grid-template-columns:minmax(0,1.15fr) minmax(0,.8fr) minmax(0,1fr) minmax(0,.9fr);gap:0 64px;max-width:1160px;padding-right:14px}
.nm-wires{position:absolute;inset:0;width:100%;height:100%;overflow:visible;pointer-events:none}
.nm-wires path{fill:none;stroke-linecap:round}
.nm-wires .edge{stroke:var(--nm-field);stroke-width:6.5}
.nm-wires .edge.on{stroke:var(--nm-green);stroke-width:11}
.nm-wires .core{stroke-width:4.5}
.nm-wires .hit{stroke:transparent;stroke-width:22;pointer-events:stroke;cursor:pointer}
.nm-col{display:grid;gap:22px;min-width:0}
.nm-group{min-width:0}
.nm-group>header{display:flex;align-items:center;gap:2px 8px;margin-bottom:7px}
.nm-group>header>div{flex:1;min-width:0}
.nm-group h3{font-size:16px;font-weight:800;line-height:1.25;overflow-wrap:anywhere}
.nm-group header p{color:var(--nm-muted);font-size:13.5px;overflow-wrap:anywhere}
.nm-group.wait h3{color:var(--nm-warn)}
.nm-sock{position:relative;z-index:1;display:flex;align-items:center;gap:9px;width:100%;min-height:40px;margin-bottom:4px;padding:4px 11px;border:1.5px solid var(--nm-line);border-radius:9px;background:var(--nm-bg);text-align:left}
.nm-sock span{min-width:0;overflow-wrap:anywhere;line-height:1.25}
.nm-sock small{display:block;color:var(--nm-muted);line-height:1.2}
.nm-n{display:grid;flex:none;white-space:nowrap;place-items:center;min-width:26px;height:26px;padding:0 5px;border-radius:6px;background:var(--nm-soft);font-size:13px;font-weight:800}
.nm .nm-sock.free{border-style:dashed;color:var(--nm-muted)}
.nm-sock:hover{border-color:var(--nm-field)}
.nm .wait .nm-sock{border:2px solid var(--nm-warn);background:var(--nm-warn-soft);color:var(--nm-text)}
.nm .nm-sock.sel{border:2px solid var(--nm-green);background:var(--nm-mint);color:var(--nm-mint-text)}
.nm-sock.sel small{color:inherit}
.nm-sock.sel .nm-n{color:var(--nm-text)}
.nm .nm-sock.can{border:2px solid var(--nm-green);color:var(--nm-text)}
.picking .nm-sock:not(.sel,.can){opacity:.38}
.nm-house{max-width:1100px;margin:0 auto}
.nm-floor{display:grid;grid-template-columns:74px 1fr;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid var(--nm-line);content-visibility:auto;contain-intrinsic-size:auto 70px}
.nm-floor h3{font-size:15px;font-weight:800}
.nm-flats{display:grid;grid-template-columns:repeat(auto-fill,minmax(205px,1fr));gap:7px}
.nm-flats .nm-sock{min-height:46px;margin:0;overflow-wrap:anywhere}
.nm-flats .nm-sock>span:last-child{min-width:0}
.nm-flats .nm-badge{width:36px;height:32px}
.nm-ports{padding-left:12px;border-left:4px solid var(--nm-field)}
.nm .nm-more-rows{position:relative;z-index:1;min-height:40px;padding:0 8px;border:0;background:var(--nm-bg);color:var(--nm-green);font-weight:700;text-align:left}
.nm-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px 10px;min-height:66px;padding:9px 16px;border-top:1px solid var(--nm-line);background:var(--nm-soft)}
.nm-bar>div{flex:1 1 170px;min-width:0;overflow-wrap:anywhere}
.nm-bar small{display:block;color:var(--nm-muted)}
.nm-bar.on{background:var(--nm-mint);color:var(--nm-mint-text)}
.nm-bar.on .nm-quiet{color:inherit}
.nm-bar.bad{background:var(--nm-bad-soft);color:var(--nm-bad)}
.nm-empty-page{display:grid;justify-items:center;gap:10px;max-width:520px;margin:30px auto;text-align:center;color:var(--nm-muted)}
.nm-empty-page h3{color:var(--nm-text);font-size:18px;font-weight:800}

.nm-dialog{width:440px;max-width:calc(100vw - 24px);max-height:calc(100dvh - 24px);margin:auto;overflow:auto;padding:18px;border:0;border-radius:18px;background:var(--nm-bg);color:var(--nm-text);box-shadow:0 20px 60px #0008}
.nm-dialog::backdrop{background:#0009}
.nm-dialog h2{font-size:20px;font-weight:800;line-height:1.25;overflow-wrap:anywhere}
.nm-dialog p{margin-top:8px}
.nm-tiles{display:grid;grid-template-columns:repeat(3,1fr);gap:9px;margin-top:14px}
.nm-tiles button{display:grid;justify-items:center;align-content:center;gap:5px;min-height:82px;padding:8px;border:1.5px solid var(--nm-line);border-radius:13px;background:none;font-size:17px;font-weight:800}
.nm-tiles.two{grid-template-columns:repeat(2,1fr)}
.nm-cores{display:grid;gap:5px;margin-top:6px;color:var(--nm-text)}
.nm-dialog .nm-sock{min-height:46px;margin:0}
.nm-spot{display:grid;place-items:center;width:30px;height:30px;flex:none;border:3px solid #fff;border-radius:50%;background:#dc2626;color:#fff;font-size:14px;font-weight:800;box-shadow:0 1px 4px #0008}
.nm-spot .nm-i{width:16px;height:16px;stroke-width:3.4}
.nm-tiles small{color:var(--nm-muted);font-weight:600;line-height:1.2}
.nm-tiles button:hover,.nm-tiles [aria-pressed=true]{border-color:var(--nm-green);background:var(--nm-mint);color:var(--nm-mint-text)}
.nm-tiles button:hover small,.nm-tiles [aria-pressed=true] small{color:inherit}
.nm-field{display:block;margin-top:13px;color:var(--nm-muted)}
.nm-field input,.nm-field select{display:block;width:100%;min-height:46px;margin-top:5px;padding:9px 11px;border:1px solid var(--nm-field);border-radius:10px;background:var(--nm-bg);color:var(--nm-text);font:inherit;font-size:16px}
.nm-tick{display:flex;align-items:center;gap:10px;min-height:44px;margin-top:10px;font-weight:700;cursor:pointer}
.nm-tick input{width:22px;height:22px;accent-color:var(--nm-green)}
.nm-chips{display:flex;flex-wrap:wrap;gap:7px;margin-top:5px}
.nm .nm-chips button{flex:1 0 auto;min-width:52px;min-height:44px;padding:0 10px;border:1.5px solid var(--nm-line);border-radius:10px;background:none;color:var(--nm-text);font-weight:700}
.nm-chips.four button{flex:1 0 22%}
.nm .nm-chips [aria-pressed=true]{border-color:var(--nm-green);background:var(--nm-mint);color:var(--nm-mint-text)}
.nm-toast{position:absolute;z-index:50;left:50%;bottom:92px;display:flex;align-items:center;gap:12px;width:max-content;max-width:calc(100% - 28px);padding:11px 16px;border-radius:12px;background:#18181b;color:#fafafa;box-shadow:0 8px 30px #0007;transform:translateX(-50%)}
.dark .nm-toast{background:#fafafa;color:#18181b}
.nm .nm-toast button{flex:none;min-width:44px;min-height:40px;margin:-6px -8px -6px 0;padding:0 8px;border:0;background:none;color:#4ade80;font-weight:800}
.dark .nm .nm-toast button{color:#15803d}
.nm-toast.bad,.dark .nm-toast.bad{background:var(--nm-bad-soft);color:var(--nm-bad);border:1px solid var(--nm-bad)}
.nm .nm-toast.bad button,.dark .nm .nm-toast.bad button{color:var(--nm-bad)}

@media(max-width:760px){.nm{height:calc(100dvh - var(--nm-top,56px));min-height:440px;margin:-1.5rem}}
@container nm (max-width:760px){
.nm-header{gap:8px;margin:0;padding:10px}
.nm-switch{flex:1;max-width:none}
.nm-switch strong{font-size:17px}
.nm-find{display:flex}
.nm-search{display:none;width:auto;margin:0}
.nm-header:has(.nm-search.open)>:not(.nm-search){display:none}
.nm-search.open{display:block;flex:1}
#nm-networks{left:10px;top:calc(100% - 4px);width:calc(100% - 20px);max-width:none}
.nm-frame{border-width:1px 0 0;border-radius:0}
.nm-say{left:10px;right:10px;width:auto;max-width:none;transform:none}
.nm-dock{bottom:36px}
.nm-frame:has(.nm-card:not([hidden])) .nm-dock{display:none}
.nm-card{top:auto;left:8px;right:8px;bottom:8px;width:auto;max-height:62%}
.nm-card.low{max-height:44%}
.nm-page{border:0;border-radius:0}
.nm-page>.nm-title{gap:6px;padding:9px 6px}
.nm-page .nm-title .nm-badge{display:none}
.nm-page .nm-title h2{font-size:18px}
.nm-scroll{padding:12px 10px 30px}
.nm-board{gap:0 42px}
.nm-board.tower{grid-template-columns:138px minmax(0,1fr);gap:0 24px}
.nm-board.splitter{grid-template-columns:136px minmax(0,1fr);gap:0 24px}
.nm-board.c3{gap:0 24px;padding-right:14px}
.nm-sock{min-height:44px;padding:4px 8px;gap:7px}
.nm-floor{grid-template-columns:1fr;gap:5px;contain-intrinsic-size:auto 160px}
.nm-flats{grid-template-columns:1fr 1fr}
.c3 .nm-sock{padding:4px 6px;gap:5px;font-size:14px}
.nm-group>header:has(.nm-btn){flex-wrap:wrap}
.nm-group>header .nm-btn{width:100%}
.c3 .nm-group>header{display:block;position:relative}
.c3 .nm-group>header:has(.nm-round) h3{padding-right:32px}
.c3 .nm-group>header .nm-round{position:absolute;top:-10px;right:0;width:40px;height:40px}
.c3 .nm-more-rows{padding:0 2px}
.nm-bar{padding:9px 10px}
.nm-bar .nm-btn{padding:0 12px}
.nm-toast{bottom:98px}
.nm:not(.nm-paged):has(.nm-card:not([hidden])) .nm-toast{bottom:calc(var(--nm-card,0px) + 18px)}
}
</style>
