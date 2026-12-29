<section class="nm" wire:ignore>
    <h1 class="nm-sr">{{ __('Network Maps') }}</h1>
    <div class="nm-header">
        <button type="button" id="nm-switch" class="nm-switch" aria-haspopup="true" aria-expanded="false" aria-controls="nm-networks">
            <span><strong id="nm-network">{{ __('Full network') }}</strong><small id="nm-counts">&nbsp;</small></span>
            <x-ui.icon name="chevron-down" />
        </button>
        @can('edit-network-maps')
            <button type="button" id="nm-network-edit" class="nm-square" aria-label="{{ __('Edit this network') }}" hidden><x-ui.icon name="cog-6-tooth" /></button>
        @endcan
        <button type="button" id="nm-find" class="nm-square nm-find" aria-label="{{ __('Search the map') }}" data-icon="find"></button>
        <div id="nm-networks" class="nm-menu" hidden></div>
        <div class="nm-search"><input id="nm-search" type="search" autocomplete="off" placeholder="{{ $canSeeCustomers ? __('Find a customer, pole or cable') : __('Find a pole or cable') }}" aria-label="{{ __('Search the map') }}"><div id="nm-results" class="nm-menu" hidden></div></div>
    </div>
    <div class="nm-frame">
        <div id="nm-map" aria-label="{{ __('Fibre network map') }}"></div>
        <div id="nm-empty" class="nm-empty" hidden></div>
        <div id="nm-say" class="nm-say" role="status" hidden></div>
        <aside id="nm-card" class="nm-card" aria-label="{{ __('Map details') }}" hidden></aside>
        <nav class="nm-dock" aria-label="{{ __('Map tools') }}">
            @can('edit-network-maps')
                <button type="button" id="nm-add" class="key" data-icon="plus">{{ __('Add') }}</button>
            @endcan
            @if ($canSeeCustomers)
                <button type="button" id="nm-breaks" data-icon="cut">{{ __('Breaks') }}</button>
            @endif
            <button type="button" id="nm-names" aria-pressed="true">{{ __('Names') }}</button>
        </nav>
    </div>
    <section id="nm-page" class="nm-page" hidden></section>
    <div id="nm-toast" class="nm-toast" role="status" hidden></div>
    <dialog id="nm-dialog" class="nm-dialog"></dialog>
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
(() => {
const settings = @js($settings);
{!! $script !!}
})();
</script>
@endscript
