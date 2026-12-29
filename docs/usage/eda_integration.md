---
layout: default
title: EDA / KiCad integration
parent: Usage
---

# EDA / KiCad integration

Part-DB can function as a central database for [EDA](https://en.wikipedia.org/wiki/Electronic_design_automation) or ECAD software used to design electronic schematics and PCBs.
You can connect your EDA software and can view your available parts, with the data saved from Part-DB directly in your EDA software.
Part-DB allows to configure additional metadata for the EDA, to associate symbols and footprints for use inside the EDA software, so the part becomes
directly usable inside the EDA software.
This also allows to configure available and usable parts and their properties in a central place, which is especially useful in teams, where multiple persons design PCBs.

**Currently only KiCad is supported!**

## KiCad Setup

{: .important }
> Part-DB uses the HTTP library feature of KiCad, which was experimental in earlier versions. If you want to use this feature, you need to install KiCad 8 or newer.

Part-DB should be accessible from the PCs with KiCad. The URL should be stable (so no dynamically changing IP).
You require a user account in Part-DB, which has permission to access the Part-DB API and create API tokens. Every user can have their own account, or you set up a shared read-only account.

{: .warning }
> **HTTPS with Self-Signed Certificates**
> 
> KiCad does not trust self-signed SSL/TLS certificates. If your Part-DB instance uses HTTPS with a self-signed certificate, KiCad will fail to connect and show an error like: `API responded with error code: 0: Unknown`.
> 
> To resolve this issue, you have the following options:
> - Use HTTP instead of HTTPS for the `root_url` (only recommended for local networks)
> - Use a certificate from a trusted Certificate Authority (CA) like [Let's Encrypt](https://letsencrypt.org/)
> - Add your self-signed certificate to the system's trusted certificate store on the computer running KiCad (the exact steps depend on your operating system)

To connect KiCad with Part-DB do the following steps:

1. Create an API token on the user settings page for the KiCad application and copy/save it when it is shown. Currently, KiCad can only read the Part-DB database, so a token with a read-only scope is enough.
2. Add some EDA metadata to parts, categories, or footprints. Only parts with usable info will show up in KiCad. See below for more info.
3. Create a file `partd.kicad_httplib` (or similar, only the extension is important) with the following content:
```
{
    "meta": {
        "version": 1.0
    },
    "name": "Part-DB library",
    "description": "This KiCAD library fetches information externally from ",
    "source": {
        "type": "REST_API",
        "api_version": "v1",
        "root_url": "http://kicad-instance.invalid/kicad-api/",
        "token": "THE_GENERATED_API_TOKEN",
        "timeout_parts_seconds": 60,
        "timeout_categories_seconds": 600
    }
}    
```
4. Replace the `root_url` with the URL of your Part-DB instance plus `/kicad-api/`. You can find the right value for this in the Part-DB user settings page under "API endpoints" in the "API tokens" panel.
5. Replace the `token` field value with the token you have generated in step 1.
6. Open KiCad and add this created file as a HTTP library in the KiCad symbol table under (Preferences --> Manage Symbol Libraries)

{: .note }
> Before Part-DB 3.0, the URL contained a language code (`/en/kicad-api/`). This URL still works, so existing library files do not have to be changed immediately. It is deprecated however and will be removed in a future major version.
>
> The KiCad API can only be used with a valid token, even if the `anonymous` user is allowed to read parts. The user of the token needs the permission to access the API (`API -> Access API`). Part-DB 2.22.4 and older did not enforce this, so check both if KiCad can not connect anymore after an update.

If you then place a new part, the library dialog opens, and you should be able to see the categories and parts from Part-DB.

The `timeout_parts_seconds` and `timeout_categories_seconds` values define how long KiCad will cache the parts and categories from Part-DB.
If you change parts in Part-DB, you need to wait this times until KiCad notices. If you want to see the changes quicker, you can set these values to a lower value (like 5 seconds), 
but this will increase the load on your Part-DB server, and make KiCad feel slower, as it has to fetch the data more often.
The `timeout_parts_seconds` is required until detail changes to a single part is seen, the `timeout_categories_seconds` is required until changes to the categories (like new parts, or new categories) are seen.

### How to associate footprints and symbols with parts

Part-DB doesn't save any concrete footprints or symbols for the part. Instead, Part-DB just contains a reference string in the part metadata, which points to a symbol/footprint in KiCad's local library.

You can define this on a per-part basis using the KiCad symbol and KiCad footprint field in the EDA tab of the part editor. Or you can define it at a category (symbol) or footprint level, to assign this value to all parts with this category and footprint.

For example, to configure the values for a BC547 transistor you would put `Transistor_BJT:BC547` in the part's KiCad symbol field to give it the right schematic symbol in Eeschema and `Package_TO_SOT_THT:TO-92` to give it the right footprint in Pcbnew.

If you type in a character, you will get an autocomplete list of all symbols and footprints available in the KiCad standard library. You can also input your own value.
If you want to keep custom suggestions across updates, open the server settings page and use the "Autocomplete settings" page. There you can edit `public/kicad/footprints_custom.txt` and `public/kicad/symbols_custom.txt` and enable the "Use custom autocomplete lists" option to use those files instead of the autogenerated defaults.

### Parts and category visibility

Only parts and their categories on which there is any kind of EDA metadata defined show up in KiCad. So if you want to see parts in KiCad,
you need to define at least a symbol, footprint, reference prefix, or value on a part, category or footprint.

You can use the "Force visibility" checkbox on a part or category to override this behavior and force parts to be visible or hidden in KiCad.

*Please note that KiCad caches the library categories. So if you change something that would change the visible categories in KiCad, you have to reload Eeschema to see the changes.*

### Parts with the same name

KiCad identifies the parts of a library only by their name. If multiple parts visible in KiCad have the same name (e.g.
`10k` resistors of different sizes), the oldest one keeps its name and the ID is appended to the names of the others, e.g.
`10k (#123)`. The value shown in the schematic does not contain the ID.

If the oldest part is deleted, renamed or hidden, the next oldest one is shown without ID. Symbols which were already placed
in a schematic then have to be updated.

### Category depth in KiCad

For performance reasons, only the most top-level categories of Part-DB are shown as categories in KiCad. All parts in the subcategories are shown in the top-level category.

You can configure the depth of the categories shown in KiCad, via the `EDA_KICAD_CATEGORY_DEPTH` env option. The default value is 0, which means only the top-level categories are shown.
To show more levels of categories, you can set this value to a higher number.

If you set this value to -1, all parts are shown inside a single category in KiCad, without any subcategories.

You can view the "real" category path of a part in the part details dialog in KiCad.

### Exported symbol fields

Besides the fields KiCad needs (symbol, footprint, reference, value, datasheet, description) Part-DB exports additional
information as symbol fields: manufacturer and MPN, the Part-DB ID and URL, stock and storage locations, supplier part
numbers, KiCost compatible fields (`manf`, `manf#`, `<supplier>#`), part info (category, manufacturing status, mass, IPN, ...)
and the tags as symbol keywords.

KiCad compares the fields of a placed symbol with the library. Every difference is reported as a "library symbol mismatch"
by the ERC. If you use the stock or supplier fields, every stock booking or supplier edit in Part-DB therefore triggers
ERC warnings in all schematics that use the part.

To avoid this, you can disable groups of fields that you do not need in your schematics in the server settings under
"KiCAD integration", or via the following env options (a value of `0` disables the group):

| Option                                | Fields                                                                                           |
|---------------------------------------|--------------------------------------------------------------------------------------------------|
| `EDA_KICAD_EXPORT_STOCK_FIELDS`       | `Stock`, `Storage Location`                                                                      |
| `EDA_KICAD_EXPORT_SUPPLIER_FIELDS`    | `<Supplier> SPN` fields                                                                          |
| `EDA_KICAD_EXPORT_KICOST_FIELDS`      | `manf`, `manf#`, `<supplier>#`                                                                   |
| `EDA_KICAD_EXPORT_PART_INFO_FIELDS`   | `Category`, `Manufacturing Status`, `Mass`, `Part-DB IPN`, `Part-DB Footprint`, `Part-DB Unit`, `Part-DB Custom state`, `Part-DB Needs Review` (only if set) |
| `EDA_KICAD_EXPORT_TAGS_AS_KEYWORDS`   | symbol keywords (from the part tags)                                                             |

All groups are enabled by default, so existing installations keep exporting the same fields as before.

### Kicad:populate command

Part-DB also provides a command that attempts to automatically populate the KiCad symbol and footprint fields based on the part's category and footprint names.
This is especially useful if you have a large database and want to quickly assign symbols and footprints to parts without doing it manually.

For this run `bin/console partdb:kicad:populate --dry-run` in the terminal, it will show you a list of suggestions for mappings for your existing categories and footprints.
It uses names and alternative names, when the primary name doesn't match, to find the right mapping.
If you are happy with the suggestions, you can run the command without the `--dry-run` option to apply the changes to your database. By default, only empty values are updated, but you can use the `--force` option to overwrite existing values as well.

It uses the mapping under `assets/commands/kicad_populate_default_mappings.json` by default, but you can extend/override it by providing your own mapping file
with the `--mapping-file` option. 
The mapping file is a JSON file with the following structure, where the key is the name of the footprint or category, and the value is the corresponding KiCad library path:
```json
{
    "footprints": {
        "MyCustomPackage": "MyLibrary:MyFootprint",
        "0805": "Capacitor_SMD:C_0805_2012Metric"
    },
    "categories": {
        "Sensor": "Sensor:Sensor_Temperature",
        "MCU": "MCU_Microchip:PIC16F877A"
    }
}
```
Its okay if the file contains just one of the `footprints` or `categories` keys, so you can choose to only provide mappings for one of them if you want.

It is recommended to take a backup of your database before running this command. 
