<style>
.nm-workspace{--nm-text:#141414;--nm-muted:#525252;--nm-line:#d4d4d4;--nm-field-line:#a3a3a3;--nm-surface:#fff;--nm-field:#fff;--nm-hover:#f5f5f5;--nm-land:#e5eee6;--nm-accent:#15803d;--nm-on-accent:#fff;--nm-tint:#dcfce7;--nm-tint-text:#14532d;--nm-notice:#fff7ed;--nm-notice-text:#7c2d12;--nm-bad:#b91c1c;--nm-bad-tint:#fee2e2;--nm-bad-text:#7f1d1d;--nm-warn:#854d0e;--nm-warn-tint:#fef3c7;--nm-warn-text:#713f12;--nm-area:#24573a;--nm-pin-edge:#fff;font-family:Geist,system-ui,sans-serif;color:var(--nm-text);font-weight:600}
.dark .nm-workspace{--nm-text:#f5f5f5;--nm-muted:#b5b5b5;--nm-line:#404040;--nm-field-line:#737373;--nm-surface:#1f1f1f;--nm-field:#262626;--nm-hover:#333;--nm-land:#20251f;--nm-accent:#22c55e;--nm-on-accent:#0b2413;--nm-tint:#14532d;--nm-tint-text:#dcfce7;--nm-notice:#431407;--nm-notice-text:#fed7aa;--nm-bad:#fca5a5;--nm-bad-tint:#4c1010;--nm-bad-text:#fecaca;--nm-warn:#fcd34d;--nm-warn-tint:#40280a;--nm-warn-text:#fde68a;--nm-area:#a7e3bb;--nm-pin-edge:#f5f5f5;color-scheme:dark}
.nm-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
.nm-workspace [hidden]{display:none!important}
.nm-workspace :focus-visible{outline:3px solid #22c55e;outline-offset:2px}

.nm-header{position:relative;z-index:1;display:flex;align-items:center;gap:10px;margin-bottom:12px}
.nm-switch,.nm-icon-button{display:flex;align-items:center;border:1px solid var(--nm-field-line);border-radius:10px;background:var(--nm-field);color:var(--nm-text);cursor:pointer}
.nm-switch{gap:12px;min-width:0;max-width:420px;min-height:48px;padding:4px 12px;text-align:left}
.nm-switch span{flex:1;min-width:0}
.nm-switch strong{display:block;overflow:hidden;font-size:19px;font-weight:800;line-height:1.2;text-overflow:ellipsis;white-space:nowrap}
.nm-switch small{display:block;color:var(--nm-muted);font-size:13px;font-weight:600;white-space:nowrap}
.nm-switch svg,.nm-icon-button svg{width:20px;height:20px;flex:none}
.nm-icon-button{justify-content:center;width:48px;height:48px;flex:none}
.nm-search{position:relative;width:320px;margin-left:auto}
.nm-search input{width:100%;min-height:48px;border:1px solid var(--nm-field-line);border-radius:10px;padding:8px 12px;background:var(--nm-field);color:var(--nm-text)}
.nm-search input::placeholder{color:var(--nm-muted);opacity:1}
.nm-menu{position:absolute;z-index:800;top:calc(100% + 6px);max-height:min(480px,62dvh);overflow:auto;padding:6px;border:1px solid var(--nm-field-line);border-radius:12px;background:var(--nm-surface);box-shadow:0 14px 40px #0004}
#nm-networks{left:0;width:340px;max-width:100%}
#nm-results{right:0;width:100%}
.nm-menu button{display:block;width:100%;min-height:50px;padding:7px 10px;border:0;border-radius:8px;background:none;color:inherit;text-align:left;overflow-wrap:anywhere;cursor:pointer}
.nm-menu button:hover{background:var(--nm-hover)}
.nm-menu button b{display:block;font-weight:700}
.nm-menu button small{display:block;color:var(--nm-muted);font-size:13px;font-weight:600}
.nm-menu button[aria-current=true]{background:var(--nm-tint);color:var(--nm-tint-text)}
.nm-menu button[aria-current=true] small{color:inherit}
.nm-menu .nm-new{margin-top:4px;border-top:1px solid var(--nm-line);border-radius:0 0 8px 8px;color:var(--nm-accent);font-weight:700}
.nm-menu p{margin:0;padding:9px 10px 3px;color:var(--nm-muted);font-size:13px}

.nm-frame{position:relative;z-index:0;height:min(78vh,900px);min-height:500px;overflow:hidden;border:1px solid var(--nm-line);border-radius:15px;background:var(--nm-land)}
.nm-frame #nm-map{position:absolute;z-index:0;inset:0}
.nm-empty{position:absolute;z-index:640;inset:0;display:grid;place-content:center;justify-items:center;gap:4px;padding:20px 20px 90px;text-align:center;pointer-events:none}
.nm-empty strong{font-size:20px;font-weight:800}
.nm-empty>*{padding:2px 10px;border-radius:8px;background:var(--nm-surface)}
.nm-empty button{pointer-events:auto;min-height:44px;margin-top:8px;padding:8px 14px;border:0;background:var(--nm-accent);color:var(--nm-on-accent);font-weight:700;cursor:pointer}

.nm-panel{position:absolute;z-index:650;right:14px;top:14px;width:var(--nm-sheet,400px);max-width:calc(100% - 28px);max-height:calc(100% - 28px);overflow:auto;padding:18px;border:1px solid var(--nm-line);border-radius:14px;background:var(--nm-surface);box-shadow:0 8px 30px #0002;overflow-wrap:anywhere}
.nm-grip{position:absolute;z-index:660;top:14px;right:calc(7px + var(--nm-sheet,400px));width:14px;border-radius:7px;cursor:col-resize;touch-action:none}
.nm-grip::after{content:"";position:absolute;top:calc(50% - 24px);left:4px;width:6px;height:48px;border-radius:3px;background:var(--nm-field-line)}
.nm-grip:hover::after,.nm-grip.moving::after,.nm-grip:focus-visible::after{background:var(--nm-accent)}
.nm-panel[hidden]+.nm-grip{display:none}
.nm-panel h2{display:flex;align-items:center;min-height:44px;margin:0 8px 6px 0;font-size:21px;font-weight:800;line-height:1.2}
.nm-panel h3{margin:18px 0 6px;padding-top:14px;border-top:1px solid var(--nm-line);color:var(--nm-accent);font-size:17px;font-weight:800}
.nm-panel h3.bad{color:var(--nm-bad)}
.nm-panel h3.warn{color:var(--nm-warn)}
.nm-panel h4{margin:12px 0 4px;color:var(--nm-muted);font-size:14px;font-weight:700}
.nm-panel p{margin:8px 0;color:var(--nm-muted)}
.nm-panel h3+p{margin-top:0}
.nm-panel dl{display:grid;grid-template-columns:max-content 1fr;gap:7px 16px;margin:4px 0 12px}
.nm-panel dt{color:var(--nm-muted)}
.nm-panel dd{min-width:0;margin:0;font-weight:700}
.nm-tag{display:inline-block;padding:1px 10px;border-radius:20px;background:var(--nm-hover)}
.nm-tag.good,.nm-panel .nm-good{background:var(--nm-tint);color:var(--nm-tint-text)}
.nm-panel .nm-good{padding:10px;border-radius:8px;font-weight:700}
.nm-line{display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:44px;padding:7px 0}
.nm-line+.nm-line{border-top:1px solid var(--nm-line)}
.nm-line>div{min-width:0}
.nm-panel .nm-line button{flex:none;margin:0}
.nm-line b,.nm-end{display:block}
.nm-line b:has(+.quiet){display:inline}
.nm-end+.nm-end{margin-top:3px}
.nm-totals{display:flex;gap:8px;margin:10px 0 4px}
.nm-panel .nm-totals p{flex:1;margin:0;padding:8px 12px;border-radius:9px;background:var(--nm-hover)}
.nm-panel .nm-totals .bad{background:var(--nm-bad-tint);color:var(--nm-bad-text)}
.nm-panel .nm-totals .warn{background:var(--nm-warn-tint);color:var(--nm-warn-text)}
.nm-totals b{font-size:22px;font-weight:800}
.nm-count{margin-left:4px;padding:1px 8px;border-radius:20px;background:var(--nm-hover);color:var(--nm-text)}
.nm-panel .nm-customers{margin:0;padding:0;list-style:none}
.nm-customers li{display:flex;align-items:center;gap:9px}
.nm-dot{width:14px;height:14px;flex:none;border:2px solid var(--nm-pin-edge);border-radius:50%;box-shadow:0 0 0 1px #0005}
.nm-dot.affected{background:#b91c1c}
.nm-dot.unknown{background:#a16207}
.nm-cut-mark{display:inline-block;width:24px;margin-right:9px;border-top:5px dotted var(--nm-bad);vertical-align:4px}
.nm-panel label{display:block;margin:10px 0;color:var(--nm-muted)}
.nm-panel input,.nm-panel select{display:block;width:100%;min-height:44px;padding:8px;border:1px solid var(--nm-field-line);border-radius:8px;background:var(--nm-field);color:var(--nm-text)}
.nm-panel button,.nm-dock button{min-height:44px;padding:8px 12px;border-radius:9px;font-weight:700;cursor:pointer}
.nm-panel button{margin:4px 4px 4px 0;border:1px solid var(--nm-line);background:var(--nm-surface);color:var(--nm-text)}
.nm-panel .primary{border-color:var(--nm-accent);background:var(--nm-accent);color:var(--nm-on-accent)}
.nm-panel .danger{border-color:var(--nm-bad);color:var(--nm-bad)}
.nm-panel button:disabled{opacity:.45;cursor:not-allowed}
.nm-panel .close{float:right;min-width:44px;margin:0;padding:0;font-size:24px;line-height:1}
.nm-panel .notice{padding:10px;border-radius:8px;background:var(--nm-notice);color:var(--nm-notice-text)}
.nm-panel .quiet{color:var(--nm-muted)}
.nm-core{white-space:nowrap}
.nm-core i{display:inline-block;width:16px;height:16px;margin:0 5px 0 2px;border:2px solid var(--nm-text);border-radius:50%;vertical-align:-3px}
.nm-core-field{margin:10px 0;color:var(--nm-muted)}
.nm-core-field>button{display:flex;align-items:center;justify-content:space-between;width:100%;margin:0;border-color:var(--nm-field-line);border-radius:8px;background:var(--nm-field);font-weight:600;text-align:left}
.nm-core-field>button::after{content:"";width:8px;height:8px;margin:-4px 4px 0 8px;border:solid;border-width:0 2px 2px 0;transform:rotate(45deg)}
.nm-core-list{max-height:290px;margin-top:4px;overflow:auto;padding:4px;border:1px solid var(--nm-field-line);border-radius:8px;background:var(--nm-field)}
.nm-panel .nm-core-list button{display:block;width:100%;margin:0;border:0;background:none;text-align:left}
.nm-panel .nm-core-list button:hover{background:var(--nm-hover)}
.nm-panel .nm-core-list button[aria-selected=true]{background:var(--nm-tint);color:var(--nm-tint-text)}
.nm-core-list button:focus-visible{outline-offset:-3px}
.nm-panel ul{padding-left:20px}
.nm-panel li{margin:6px 0}
.nm-result{display:block;width:100%;text-align:left}
.nm-reopen{position:absolute;z-index:690;right:14px;bottom:84px;min-height:44px;padding:8px 12px;border:1px solid var(--nm-field-line);border-radius:9px;background:var(--nm-surface);color:var(--nm-accent);font-weight:700}
.nm-message{position:absolute;z-index:750;left:15px;top:15px;max-width:80%;padding:10px 12px;border-radius:9px;background:var(--nm-notice);color:var(--nm-notice-text);box-shadow:0 4px 14px #0002}

.nm-dock{position:absolute;z-index:700;bottom:16px;left:50%;display:flex;gap:4px;max-width:calc(100% - 24px);padding:6px;border:1px solid #46544b;border-radius:14px;background:#141b17;transform:translateX(-50%)}
@media(min-width:761px){
.nm-panel:not([hidden])~.nm-dock{left:calc((100% - var(--nm-sheet,400px) - 14px) / 2)}
.nm-tight .nm-panel:not([hidden])~.nm-dock{left:50%}
.nm-tight .nm-panel{max-height:calc(100% - 100px)}
}
.nm-dock button{border:0;background:transparent;color:#fff;white-space:nowrap}
.nm-dock button.active{background:#22c55e;color:#102b19}

.nm-marker.leaflet-marker-icon{display:flex;align-items:center;justify-content:center}
.nm-pin{width:22px;height:22px;border:3px solid var(--nm-pin-edge);border-radius:50%;background:#15803d;box-shadow:0 1px 5px #0008}
.nm-pin.pop,.nm-pin.closure,.nm-pin.splitter{width:30px;height:30px;border-radius:6px;color:#fff;font-size:10px;line-height:24px;text-align:center}
.nm-pin.closure{background:#334155}
.nm-pin.splitter{background:#b45309}
.nm-pin.pole{width:17px;height:17px;background:#526d58}
.nm-pin.end{width:16px;height:16px;border-color:#334155;background:#fff}
.nm-pin.inactive{background:#737373}
.nm-pin.affected{background:#b91c1c}
.nm-pin.unknown{background:#a16207}
.nm-fibre-label{padding:2px 5px;border:1px solid var(--nm-field-line);border-radius:5px;background:var(--nm-surface);color:var(--nm-text);font-size:12px;font-weight:800;white-space:nowrap}
.nm-draft{stroke:var(--nm-text)}
.nm-workspace .leaflet-container{background:var(--nm-land);font-family:inherit}
.nm-workspace .leaflet-bar a,.nm-workspace .leaflet-tooltip{border-color:var(--nm-line);background:var(--nm-surface);color:var(--nm-text)}
.nm-workspace .leaflet-bar a.leaflet-disabled{color:var(--nm-muted)}
.nm-workspace .leaflet-tooltip-bottom::before{border-bottom-color:var(--nm-surface)}
.nm-workspace .leaflet-control-attribution{background:var(--nm-surface);color:var(--nm-text)}
.nm-workspace .leaflet-control-attribution a{color:inherit;text-decoration:underline}
.nm-area{opacity:.2;fill:var(--nm-area);stroke:var(--nm-area)}
polyline.nm-area,.nm-area.line{fill:none}
.nm-plate{position:absolute;transform:translate(-50%,-100%);padding:5px 12px;border:1.5px solid var(--nm-text);border-radius:9px;background:var(--nm-surface);color:var(--nm-text);font-family:Geist,system-ui,sans-serif;text-align:center;white-space:nowrap;cursor:pointer}
.nm-plate.below{transform:translate(-50%,0)}
.nm-plate b{display:block;max-width:220px;overflow:hidden;font-size:16px;font-weight:800;line-height:1.25;text-overflow:ellipsis}
.nm-plate small{display:block;color:var(--nm-muted);font-size:12.5px;font-weight:600}
.nm-frame:has(.nm-panel[data-kind=add]:not([hidden])) .nm-plate{display:none}

@media(max-width:760px){
.nm-header{flex-wrap:wrap;gap:8px}
.nm-switch{flex:1;max-width:none}
.nm-search{width:100%;margin:0}
#nm-networks{width:100%;top:54px}
.nm-frame{height:calc(100dvh - 215px);min-height:380px}
.nm-grip{display:none}
.nm-panel{top:auto;left:8px;right:8px;bottom:calc(98px + env(safe-area-inset-bottom));width:auto;max-width:none;max-height:44%;padding:12px 14px}
.nm-panel h2{font-size:18px}
.nm-panel.compact h2{min-height:0;margin-bottom:2px;font-size:17px}
.nm-panel.compact p{margin:2px 0 6px}
.nm-dock{bottom:calc(36px + env(safe-area-inset-bottom));width:calc(100% - 16px);max-width:none;justify-content:space-between}
.nm-dock button{flex:1;padding:7px 5px;font-size:13px}
.nm-reopen{bottom:108px}
}
</style>
