# Network Maps for ISPGrid

An add-on for [ISPGrid](https://github.com/ispgrid/ispgrid) that records your fibre and radio network on a map, on a phone in the field or at a desk. It answers three questions: which way a customer is connected, who loses service when a cable is cut, and where to look when an OTDR shows a break.

> [!WARNING]
> **Preview: not ready for production yet.** Like ISPGrid itself, it can bring breaking changes until v1.0.0. Read the release notes before you upgrade.

![Three networks on one map, with a POP, closures, splitter boxes, a building and a tower](art/map.png)

## What it does

- **The whole network on a map:** POPs, poles, underground chambers, closures, splitter boxes, apartment buildings, towers, customers, and the cables and radio links between them.
- **Every core and joint:** core colours, splitters, LIUs, OLTs with their PONs and VLANs, and switches. Tap a core, then tap what it connects to.
- **Trace a customer** from the drop to the PON, with the length of each part and an estimate of the signal.
- **Test a cut** and see who would lose service. Nothing is saved.
- **Find a break** from an OTDR reading: the map marks the spot and how far around it to look.
- **Many networks,** each on its own or all together, with cables that run between them.
- **Notes and photos** on every place and cable.
- **Permissions** on the Roles screen, none given to a role on install: **View network maps** and **Edit network maps**. Names and places of customers also need the permission to view customers.

Not yet: other languages (the map is in English only), and checks on real phones outdoors and with real OTDR readings.

## Pictures

The networks and people in the pictures are made up.

**Trace a customer to the POP**

![The path of a customer from the drop to the PON](art/trace.png)

**Test a cut**

![A cable cut as a test, with the customers who lose service](art/test-cut.png)

**Find a break from an OTDR reading**

![The likely spot of a break, 200 m from the POP](art/break.png)

**On a phone, in light and dark**

<p>
<img src="art/phone-trace.png" width="32%" alt="A trace on a phone">
<img src="art/phone-break.png" width="32%" alt="A break on a phone">
<img src="art/phone-dark.png" width="32%" alt="A test cut on a phone in dark mode">
</p>

**Inside a POP**

![A POP with fibre, LIU, OLT and switch, and the joints between them](art/pop.png)

**Inside a splitter box**

![A splitter box with its customers](art/splitter-box.png)

**A tower**

![A tower with sectors, radio customers and a radio link](art/tower.png)

## Install

It needs ISPGrid v0.1.39 or newer. Older versions are not tested, and ISPGrid v0.1.40 closes a critical security hole, so upgrade ISPGrid first.

```bash
sudo ispgrid addon add ispgrid/network-maps
```

The panel is in maintenance for a minute or two; customers stay online. Then:

1. Open **System, Roles** and tick **View network maps** or **Edit network maps** for your staff.
2. Open **Add-ons, Network Maps**. The map starts with one empty network.
3. Tap **Add**, choose POP and tap the map where it stands. Add poles, closures and splitter boxes the same way, draw the cables between them, then open a closure, box or POP to join the cores.

The panel's own server sends the map code. Only the background map comes from outside: the browsers of your staff load it from [OpenFreeMap](https://openfreemap.org), which sees the area they look at and the web address of your panel, and keeps that address in its logs for 7 days ([privacy policy](https://openfreemap.org/privacy/)). It does not get your network, cables or customers. It is a free service without a guarantee and [can stop without notice](https://openfreemap.org/tos/); your network then still shows, without the streets behind it. To use another provider, see the settings under [Development](#development).

### Update, back up and remove

```sh
sudo ispgrid addon update                                      # the newest version
sudo ispgrid addon remove ispgrid/network-maps                 # keeps the map for when you install it again
sudo ispgrid addon remove ispgrid/network-maps --delete-data   # deletes the map, its notes and its photos
```

The map has its own database, `ispgrid_network_maps`, and its photos are files in the `network-maps` folder of ISPGrid's private add-on storage. ISPGrid's nightly backup holds both (`ispgrid_network_maps-*.sql.gz` and `files-network-maps-*.tgz`), and restoring them is part of ISPGrid's own restore steps. Restore them from the same night as ISPGrid's database: the map only keeps the number of a customer, so with an older customer list a number can belong to someone else.

To empty the map and keep the add-on, run this. It asks first, and backups keep the old map until ISPGrid deletes them:

```sh
sudo runuser -u ispgrid -- php /opt/ispgrid/artisan network-maps:erase
```

`network-maps:clean-photos`, run the same way, deletes photo files that no longer belong to anything on the map, for example after the server stopped halfway through a change. It asks first too.

### From v0.1 to v0.2

Up to v0.1.1 the map was in ISPGrid's own database. The update copies it to the new one, compares every row, and only then uses it. The old map is not changed.

If the copy fails, for example because the disk is full, the update stops and ISPGrid's panel stays in maintenance. Customers stay online. Solve the cause and run `sudo ispgrid addon update` again, or go back to the old version with its map:

```sh
sudo ispgrid addon add ispgrid/network-maps@v0.1.1 --allow-unlisted
```

The old tables are left as a backup, and **`--delete-data` does not delete that old copy**. When you have seen that your map is complete, delete it with:

```sh
sudo runuser -u ispgrid -- php /opt/ispgrid/artisan network-maps:delete-old-copy
```

Do not go back to v0.1 after an update that worked: it would show the old copy, without your later changes.

### What it stores and logs

- **In its own database:** places, cables, joints, equipment, notes, and which customer (by number) is at which place.
- **In ISPGrid's database:** its two permission boxes, a mark that an old map has moved, and entries in the Activity log.
- **In the Activity log:** every photo that the page shows, small or large, with who saw it. A photo of a customer or their drop is on that customer's page too.
- **Sent to others:** nothing but the background map and Directions, as described above and [below](#using-the-map).

## Development

Use an [ISPGrid checkout](https://github.com/ispgrid/ispgrid) with its development dependencies installed. See [Contributing](CONTRIBUTING.md) for the local install and test commands.

`NETWORK_MAPS_DATABASE` gives the map's database another name, which is only for development: ISPGrid's installer backs up and removes `ispgrid_network_maps`. The tests use a database in memory. The map uses a network basemap and requires access to its configured provider. `NETWORK_MAPS_BASEMAP_STYLE` selects a MapLibre style URL and `NETWORK_MAPS_BASEMAP_STYLE_DARK` the one for dark mode; `NETWORK_MAPS_BASEMAP_ATTRIBUTION` supplies the provider's required attribution. Confirm that the provider permits the intended use before deployment. Map viewing and editing use separate `view-network-maps` and `edit-network-maps` permissions; customer details also require `view-customers`.

## Using the map

Tap a pin or a cable to open its card. The bar at the bottom adds equipment and cables, tests a cut, and shows or hides names. Closures, splitter boxes, POPs and buildings have a page of their own, where one tap on a core and one on what it connects to makes a joint. The last change can be undone for ten seconds.

A POP holds OLTs, LIUs and switches, each with a rack label. A core goes to an LIU port and on to a PON, or straight to a PON. Switch ports go to the inputs of an OLT, and each input can carry its VLAN numbers. A customer's trace follows the recorded joints from the drop to the PON; where a joint is missing, it says where the path stops.

With a reading from an OTDR, Breaks shows where to look: choose the place, the core and the metres, and the map marks the spot and the stretch around it. Readings are taken to be 3 to 8% off. Directions open Google Maps with the coordinates of the spot; nothing else is sent.

Every place and cable can have a note and up to ten photos. The browser makes a photo smaller before it is sent, and leaves out the location that a phone hides in it. The server saves only the picture itself, so the location cannot come along another way. Photos open only for staff who may see the map, and photos of a customer or their drop only for staff who may see customers.

Underground chambers work like poles: cables pass through them, closures and splitter boxes sit in them, and spare cable can be recorded at both. A cable can be marked as underground.

An apartment building is one pin. Its page shows the floors and flats, the splitter boxes in the building, and which customer is in which flat. Adding a customer to a flat also adds the drop, on the first free splitter port in the building, with an estimated length of 6 m plus 4 m for each floor in between.

A tower holds sectors, each with the way it faces, its width and its band, and the customers it serves. Radio links join two sites, such as a POP and a tower: at the POP a link goes to a switch port, at a tower it feeds sectors or the next link. A customer on radio is traced over the links to the POP, and a link can be tested as if it were down. Power estimates and break finding are for fibre only.

## Networks

Equipment belongs to a named network. Open one network to work in it, or Full network to see every network together. A cable can run between networks and is shown in both; its networks follow from the equipment at its ends. Equipment mounted on a pole follows the pole. Tracing and cut simulation always use every network. Anyone with `edit-network-maps` can create, rename and delete networks and move equipment; a network must be empty to be deleted, and one is always kept.

## Built with

Network Maps stands on the work of these projects. Thank you to everyone who builds and maintains them.

**The background map**
- [OpenStreetMap](https://www.openstreetmap.org/copyright) and its contributors: the map data (ODbL)
- [OpenFreeMap](https://openfreemap.org): sends the map, free of charge. If it saves you money, please [sponsor it](https://github.com/sponsors/hyperknot)
- [OpenMapTiles](https://www.openmaptiles.org/): how the map data is arranged, and the light (Positron) and dark (Dark Matter) looks (BSD 3-Clause, design CC BY 4.0)
- [CARTO](https://github.com/CartoDB/CartoDB-basemaps): both looks come from its basemaps, designed by Stamen and Paul Norman (CC BY 3.0)
- [Noto Sans](https://fonts.google.com/noto): the letters on the map (SIL Open Font License)

**The map page**
- [Leaflet](https://leafletjs.com): the map you move, with its pins and cables (BSD 2-Clause)
- [MapLibre GL JS](https://maplibre.org): draws the background map (BSD 3-Clause)
- [MapLibre GL Leaflet](https://github.com/maplibre/maplibre-gl-leaflet): joins the two (ISC)
- [Heroicons](https://heroicons.com) and [Feather](https://feathericons.com): icons (MIT)

**Underneath**
- [ISPGrid](https://github.com/ispgrid/ispgrid), with [Laravel](https://laravel.com) and [Livewire](https://livewire.laravel.com)
- [Pest](https://pestphp.com) and [Laravel Pint](https://github.com/laravel/pint): tests and code style

"Directions" opens [Google Maps](https://www.google.com/maps) in a new page; the map itself uses nothing from Google.

Each keeps its own licence. Network Maps is not affiliated with or endorsed by any of these projects.

## License

Network Maps is open source under the [MIT License](LICENSE). The licences of the map libraries and icons it carries are in [`resources/lib`](resources/lib).
