<section class="grid gap-4">
    <div>
        <x-ui.heading level="2">{{ __('Network map') }}</x-ui.heading>
        <x-ui.text muted>{{ __('The customer location on the fibre network. This does not change the account address.') }}</x-ui.text>
    </div>

    <x-ui.card>
        @if ($place)
            <x-ui.text>{{ __('Map location') }}: {{ $place->latitude }}, {{ $place->longitude }}</x-ui.text>
        @else
            <x-ui.text>{{ __('This customer has not been placed on the network map.') }}</x-ui.text>
        @endif

        <div class="mt-4">
            @can('edit-network-maps')
                <x-ui.link href="{{ route('network-maps.index', ['account' => $accountId]) }}">{{ $place ? __('Change location on map') : __('Set location on map') }}</x-ui.link>
            @else
                <x-ui.link href="{{ route('network-maps.index') }}">{{ __('Open network map') }}</x-ui.link>
            @endcan
        </div>
    </x-ui.card>
</section>
