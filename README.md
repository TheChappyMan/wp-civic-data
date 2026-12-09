# West Kelowna Civic Data

WordPress plugin for justinchapman.org. Civic dashboards built from City of West Kelowna public GIS data and Statistics Canada 2021 Census figures.

- Shortcodes: `[wk_neighbourhood_map]`, `[wk_building_permits]`, `[wk_ocp]`
- Status page: Tools > WK Civic Data
- Data refreshes daily from the City's map server.

## Releasing an update

1. Change `Version:` and `WKCD_VERSION` in `wk-civic-data.php` (for example 1.1.0 to 1.2.0).
2. Commit and push to `main`.
3. On GitHub, click **Releases > Draft a new release**, create tag `v1.2.0` (must match the version), and click **Publish release**.
4. The GitHub Action attaches `wk-civic-data.zip` to the release.
5. WordPress shows "Update available" within 12 hours, or right away if you click **Check for updates** on the Plugins page.

## Credits

- Leaflet 1.9.4 (BSD-2-Clause)
- Plugin Update Checker by Janis Elsts (MIT)
- PdfParser by Sebastien Malot (LGPL-3.0)
- Map tiles: OpenStreetMap contributors
