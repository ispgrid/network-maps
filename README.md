# Network Maps for ISPGrid

Network Maps is an ISPGrid add-on for documenting fibre networks. The first release is planned to cover network equipment and cable routes, tracing customer fibre paths, and simulating cable cuts.

## Status

The map and topology services are under development. Host integration, mobile workflows and release checks are not complete. There is no installable release yet.

## Development

Use an [ISPGrid checkout](https://github.com/ispgrid/ispgrid) with its development dependencies installed. See [Contributing](CONTRIBUTING.md) for the local install and test commands.

The package stores its network records in the host database. Include the `network_map_` tables in backups alongside ISPGrid accounts. The map uses a network basemap and requires access to its configured provider. `NETWORK_MAPS_BASEMAP_STYLE` selects a MapLibre style URL and `NETWORK_MAPS_BASEMAP_STYLE_DARK` the one for dark mode; `NETWORK_MAPS_BASEMAP_ATTRIBUTION` supplies the provider's required attribution. Confirm that the provider permits the intended use before deployment. Map viewing and editing use separate `view-network-maps` and `edit-network-maps` permissions; customer details also require `view-customers`.

## Networks

Equipment belongs to a named network. Open one network to work in it, or Full network to see every network together. A cable can run between networks and is shown in both; its networks follow from the equipment at its ends. Equipment mounted on a pole follows the pole. Tracing and cut simulation always use every network. Anyone with `edit-network-maps` can create, rename and delete networks and move equipment; a network must be empty to be deleted, and one is always kept.

## License

[MIT](LICENSE).
