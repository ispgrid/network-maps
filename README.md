# Network Maps for ISPGrid

Network Maps is an ISPGrid add-on for documenting fibre networks. The first release is planned to cover network equipment and cable routes, tracing customer fibre paths, and simulating cable cuts.

## Status

The map and topology services are under development. Host integration, mobile workflows and release checks are not complete. There is no installable release yet.

## Development

Use an [ISPGrid checkout](https://github.com/ispgrid/ispgrid) with its development dependencies installed. See [Contributing](CONTRIBUTING.md) for the local install and test commands.

The package stores its network records in the host database. Include the `network_map_` tables in backups alongside ISPGrid accounts. The map uses a network basemap and requires access to its configured provider. `NETWORK_MAPS_BASEMAP_STYLE` selects a MapLibre style URL; `NETWORK_MAPS_BASEMAP_ATTRIBUTION` supplies the provider's required attribution. Confirm that the provider permits the intended use before deployment. Map viewing and editing use separate `view-network-maps` and `edit-network-maps` permissions; customer details also require `view-customers`.

## License

[MIT](LICENSE).
