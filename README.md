# Network Maps for ISPGrid

Network Maps is an ISPGrid add-on for recording fibre and radio networks on a map, on a phone in the field or at a desk. It answers three questions: which way a customer is connected, who loses service when a cable is cut, and where to look when an OTDR shows a break.

![A POP with fibre, LIU, OLT and switch, and the joints between them](art/pop.png)

![A splitter box with its customers](art/splitter-box.png)

![A tower with sectors, radio customers and a radio link](art/tower.png)

The networks and people in the pictures are made up.

## Status

The map and its pages work and are tested, also with 2,000 customers. Checks on real phones and with real OTDR readings are still to be done. There is no installable release yet.

## Development

Use an [ISPGrid checkout](https://github.com/ispgrid/ispgrid) with its development dependencies installed. See [Contributing](CONTRIBUTING.md) for the local install and test commands.

The package stores its network records in the host database. Include the `network_map_` tables in backups alongside ISPGrid accounts. Photos are files in the `network-maps` folder of ISPGrid's private add-on storage, which its nightly backup covers. The map uses a network basemap and requires access to its configured provider. `NETWORK_MAPS_BASEMAP_STYLE` selects a MapLibre style URL and `NETWORK_MAPS_BASEMAP_STYLE_DARK` the one for dark mode; `NETWORK_MAPS_BASEMAP_ATTRIBUTION` supplies the provider's required attribution. Confirm that the provider permits the intended use before deployment. Map viewing and editing use separate `view-network-maps` and `edit-network-maps` permissions; customer details also require `view-customers`.

## Using the map

Tap a pin or a cable to open its card. The bar at the bottom adds equipment and cables, tests a cut, and shows or hides names. Closures, splitter boxes, POPs and buildings have a page of their own, where one tap on a core and one on what it connects to makes a joint. The last change can be undone for ten seconds.

A POP holds OLTs, LIUs and switches, each with a rack label. A core goes to an LIU port and on to a PON, or straight to a PON. Switch ports go to the inputs of an OLT, and each input can carry its VLAN numbers. A customer's trace follows the recorded joints from the drop to the PON; where a joint is missing, it says where the path stops.

With a reading from an OTDR, Breaks shows where to look: choose the place, the core and the metres, and the map marks the spot and the stretch around it. Readings are taken to be 3 to 8% off. Directions open Google Maps with the coordinates of the spot; nothing else is sent.

Every place and cable can have a note and up to ten photos. The browser makes a photo smaller before it is sent, and leaves out the location that a phone hides in it. Photos open only for staff who may see the map, and photos of a customer or their drop only for staff who may see customers.

Underground chambers work like poles: cables pass through them, closures and splitter boxes sit in them, and spare cable can be recorded at both. A cable can be marked as underground.

An apartment building is one pin. Its page shows the floors and flats, the splitter boxes in the building, and which customer is in which flat. Adding a customer to a flat also adds the drop, on the first free splitter port in the building, with an estimated length of 6 m plus 4 m for each floor in between.

A tower holds sectors, each with the way it faces, its width and its band, and the customers it serves. Radio links join two sites, such as a POP and a tower: at the POP a link goes to a switch port, at a tower it feeds sectors or the next link. A customer on radio is traced over the links to the POP, and a link can be tested as if it were down. Power estimates and break finding are for fibre only.

## Networks

Equipment belongs to a named network. Open one network to work in it, or Full network to see every network together. A cable can run between networks and is shown in both; its networks follow from the equipment at its ends. Equipment mounted on a pole follows the pole. Tracing and cut simulation always use every network. Anyone with `edit-network-maps` can create, rename and delete networks and move equipment; a network must be empty to be deleted, and one is always kept.

## License

[MIT](LICENSE).
