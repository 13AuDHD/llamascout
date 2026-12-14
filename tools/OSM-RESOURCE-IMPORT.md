# Map Data > Resources: local state import and refresh

The Admin page tracks all 50 states plus DC and retains all previously imported snapshots. The default shared-host mode processes the queue directly from the open Admin page. No cron, GitHub token, worker key, remote import endpoint, or Actions extraction is required for browser imports. GitHub remains source control, CI and existing deployment only.

## Current shared hosting: browser import

1. Run the existing Resource import migration if not already applied, then run `tools/migrations/20261127_osm_browser_import.sql` in the primary database. This only adds resume metadata to the existing jobs table.
2. Open Admin > Map Data > Resources. Select a state and click Import / refresh selected. The page starts processing automatically, including any previously queued states. To process existing queued jobs, click Resume queued imports.
3. Keep the page open. Each request reads a bounded HTTP byte range from the Geofabrik state PBF, decodes point features in PHP, stages at most 500 service records in a single prepared multi-row INSERT, and saves the exact byte and within-block row cursor. The browser scans up to 8 MiB per request, skips blocks without possible service tags, and waits 1.25 seconds before the next request. The server also rejects concurrent requests and writes within the same database timestamp second. No command-line tools, cron, full state-file storage, or external credentials are used.
4. Pause or close the page and resume later. The source file's version is verified on every range. If Geofabrik replaces the source between visits, restart the affected state; its old published records remain intact. Errors or incomplete scans cannot replace the old data. PHP needs cURL, zlib, mbstring and 64-bit integer support. The host must allow outbound HTTPS range requests. Real-state performance and host behavior must be verified on Colorado first.
5. The shared-host reader imports OSM nodes only (all supported camper-priority tags), not way/relation geometries. Existing mapped areas are kept, not refreshed, during a point-only import. A full future server import refreshes both points and areas. These are reference candidates, not verified public Scout Resources.

## Optional full server extraction after migration

The optional local PHP CLI job reads the same private/config.php and db() connection as the rest of Llama Scout. It runs independently of web requests. Existing queue/staging tables from 20261127_osm_resource_import.sql are reused. The browser cursor migration remains compatible with the local worker. If those tables were never created, run that existing migration first.

On the new Debian/Ubuntu DigitalOcean host, install the extraction dependencies once:

```sh
sudo apt-get update
sudo apt-get install -y osmium-tool python3-venv curl coreutils
```

As the site user, create a private Python virtual environment and install the two extraction libraries with its pip: `python3 -m venv /path/to/private/osm-venv`, then `/path/to/private/osm-venv/bin/pip install osmium shapely`. Set the optional `osm_resource_import.python` setting in private/config.php to `/path/to/private/osm-venv/bin/python`. Alternatively use distribution-installed Python libraries with the default python3. PHP CLI must support PDO MySQL, mbstring and proc_open. Run the worker as the same site user that owns the private directory/config, not root. Adjust the absolute site path and PHP executable to the actual deployment.

```sh
php /path/to/public_html/jobs/osm-resource-import.php --check
```

When that succeeds, schedule the same job without --check, for example once every five minutes:

```cron
*/5 * * * * /usr/bin/php /path/to/public_html/jobs/osm-resource-import.php >> /path/to/private/osm-resource-worker.log 2>&1
```

This is a server setup step, not an API credential. Each run processes at most one state; overlapping cron invocations exit without doing work. No need to leave the Admin page open. Job stages appear in Admin. The scheduled worker can process unstarted jobs and its own interrupted jobs; it does not take over a partially scanned browser job. Resume that job in the browser or restart the state before switching to the full extractor. Do not launch the full CLI PBF extraction on the current shared host without verifying CPU, storage quota, process permissions and hosting policy; use the bounded browser path instead.

Migrate the existing database, the private config, and site files; stop any old worker before starting the new one. If a state was interrupted during migration and its private snapshot was not copied, restart the selected state to supersede the old batch. Once cron is configured, start with Colorado alone and monitor the website/database before queuing all missing states. Existing Colorado/Oregon data stays readable during refresh. Old GitHub workflow credentials, if ever created, may be revoked; they are no longer referenced by the application.

## Safety

- Geofabrik state PBF downloads are performed locally, one state at a time. Source files and temporary files remain under the private directory. The worker checks free space before downloading, caps download size (default 4 GiB), limits download rate to 5 MiB/s, uses low CPU scheduling priority and hard subprocess timeouts. Free filesystem space may not reflect a shared-host account quota; this is not a guarantee of safety on Porkbun.
- The same validated extractor provides the ten camper-priority categories plus existing nearest-service reference types. The same MariaDB staging tables, 100-row chunks, 2.5-second CLI pause, server-side global write lock and cooldown protect database writes. A complete state replaces its old snapshot atomically only after validation; old data remains on failure. Default state row limit remains 50,000, with a configurable ceiling of 200,000. Raw extraction itself can be resource-intensive, particularly for large states; monitor memory and disk. Keep enough disk and use host-level memory/CPU limits where appropriate.
- Optional private config keys in osm_resource_import: python (executable), max_download_bytes (100 MiB to 8 GiB), max_state_rows (1 to 200,000). No secrets are required beyond the existing database configuration. Do not increase limits until a smaller state succeeds.
- Local state jobs use fixed Geofabrik URLs, batch IDs, a private working directory, explicit SQL validation, and authenticated Admin/CSRF controls. There is no remote write API. The retired endpoint returns HTTP 410 even if an older FTP deploy left its file behind.
- The public ODbL export continues to contain only the separate source reference layer. Resource candidate review, ownership/deduplication against Scout Resources and public publication remain a separate phase.


## Resource Publication pilot

Run `tools/migrations/20261127_osm_resource_publication.sql` in the primary database. Open Admin > Map Data > Resources > Resource Publication, select a state and service, preview candidates, and publish selected eligible records. A batch is limited to 25 source identities and there is no nationwide publication cap because the public map now loads a bounded viewport. No external calls, credentials, cron or new downloads. Publication groups supported priority services on one OSM feature and creates a native Resource and service rows in the same transaction as its source ledger entry. Standalone potable-water reference points are excluded from normal and held-recovery publication, including the potable-water filter. Drinking water attached to another eligible service is retained; it is never inferred to be a water-fill station. Existing Resources are untouched, and the source reference rows remain available for future classification. Native Resource hours, status, fees and verification start unknown; no Scout observation is created. Duplicate source identities across state extracts are excluded. Distinct OSM point identities and different services are not blocked by proximity. Exact source identity and very close overlapping services that may duplicate a native, archived, or alternate-geometry Resource are held for review. Nearby Places alone never block publication. For one feature with multiple explicitly mapped services, the primary name, Resource type, marker, and service order follow this priority: RV dump station, restroom, laundry, shower, propane, potable water, trash disposal. All documented services remain attached. Separate mapped fixtures remain separate; no drinking water is inferred. Choose Previously held · nationwide in Resource Publication and publish all matching candidates to recheck the retired proximity holds in batches of 25 using current imported snapshots. Already published or archived records are not overwritten; missing source records stay held.

Existing Resource names and URLs must remain unique under current validation, so repeated imported names get a state and source-identity suffix. The original OSM name and selected source facts are retained in the separate publication ledger. Later source refreshes do not overwrite the native Resource or ledger. Source attribution stays attached when existing native OSM Resources are edited. Source baselines can be downloaded from the existing Data licenses page. The ODbL export is separate from Scout-authored observations, but the eventual treatment of edits to OSM-derived fields and database classification still needs review before nationwide publication. Verification is never inferred from an import or ordinary approved edit; explicit verification date is displayed as recorded verification, not a claim of personal Scout visitation.

Future phase: viewport-bounded public map queries, review resolution, additional categories and scale-up. No public publication happens merely by merging the PR or running the migration.


## Public Resource viewport loading

The public map now requests only enabled services within the visible map bounds. Zoom below 7 returns no Resources; zoom 7–9 returns geographic count clusters; zoom 10+ returns at most 250 matching Resources ordered by proximity to viewport center. The API requires viewport bounds, zoom and selected service keys, rather than exposing an unbounded nationwide listing. Searches run before the result limit. Multi-service Resources count once; inactive Resources and Place-owned Facilities remain excluded. Individual detail pages retain the existing full Resource data path. Browser requests debounce and cancel obsolete responses. This is a map-only performance change, not a publication increase. Monitor live map behavior and query performance while increasing publication volume.


## Bulk Resource publication

The former 250-Resource nationwide publication limit is removed. Select a state and service in Resource Publication; changing a selector refreshes the preview. Publish selected candidates manually or use Publish all matching candidates to process the selected scope in 25-candidate transactions with a one-second browser pause. Keep the Admin page open. Pause, close, or restart the same selection to resume: prior source decisions are excluded. Existing source snapshots, Resources and Scout data remain unchanged. The public map's 250-marker per-viewport limit is independent of publication volume. Bulk publication currently covers the seven existing priority services; fuel, groceries and EV charging remain a later expansion. Review candidates remain held, not automatically merged. Monitor shared-host performance as the inventory grows.

## Water and waste classification
A source refresh emits water_fill for mapped water points and taps (without inferring potability for taps), bottle_refill for explicit bottle refill tags, and public_trash only for explicitly public/permissive waste facilities with mapped household/trash acceptance and no explicit household prohibition. Legacy trash and standalone potable_water remain reference-only. Publication maps public_trash to the native trash service. Water Fill and Bottle Refill are independent map filters. Existing source snapshots lack this evidence; refresh before cleanup. Existing published Resources are not changed by this release. Restart any in-progress source import before deploying changed extraction rules.

## Existing water and trash cleanup
Refresh the selected state with the current source classifier before running the Resource Publication cleanup. Use Preview cleanup, review the totals, then Apply cleanup. Both passes process at most 100 records per request with a one-second browser pause; apply revalidates each record and the completed source batch. Keep missing source identities, moved locations, linked Facilities, edited/verified listings, submissions, Scout reports, photos and manual service changes untouched. Only untouched standalone drinking-water or trash records with a matching current point source qualify. Reclassify confirmed fill and bottle refill on the same Resource ID; preserve potability only when the refreshed source supports it. Archive unqualified points without deleting services, and record the automatic reason in the existing publication ledger. Existing deliberate archives remain inactive. No new SQL migration; this tool expects the existing Resource submission and Scout report tables. Resume by previewing again; committed batches are retained. No inferred access, source lookup or external requests during cleanup.

The cleanup panel now includes a state-specific Refresh/Resume button. It reads the live selected state's job status, reports the actual refresh failure, scans only that state, and enables Preview only once the completed classified snapshot is ready. The usual import queue remains available separately.


## Campground boundary reference catalog (full local worker)

Apply `tools/migrations/20261213_osm_campground_boundaries.sql`. The full CLI worker now includes campground and caravan-site ways/relations in its existing Geofabrik filter and extracts a separate ODbL-1.0 polygon snapshot from the same download. The catalog holds the original assembled rings, names and OSM identities. A complete state replaces only its reference catalog atomically; incomplete or malformed snapshots preserve the old data. The Place importer and explicit map-editor button first search the catalog around Place and Site coordinates, and use Overpass when no local named outline is available. Complex polygons are retained in reference storage but cannot be published until the editor supports their geometry. Existing saved Place polygons are never changed. The current shared-host browser point importer does not extract polygons; use the full worker after server migration. An independent compact snapshot can also be imported on CLI with `php tools/import-osm-campground-boundaries.php /path/to/region.ndjson`. No separate state download is needed during a normal full worker run. Older interrupted resource-only snapshots do not contain campground data; refresh the state once after upgrading. Boundary extraction/import errors are written to the worker log without invalidating the Resource snapshot.

## Admin campground coverage and full-state queue

Apply `tools/migrations/20261213_osm_full_state_queue.sql` after the existing browser and campground catalog migrations. Admin > Map Data > Resources > Campground boundaries lists committed snapshot dates and source outline counts independently of point snapshots. Select Colorado and queue a full refresh. This reserves the same state job for the existing CLI worker (not the browser). The worker must be configured separately; the web page does not start extraction or require staying open. Active jobs are not superseded by the full queue controls. A full import refreshes Resources and campground polygons together; a failed boundary refresh retains the old catalog and is reported in the completed job message. State counts may include the same OSM identity in adjacent regional extracts. Existing Place geometry is never refreshed. The browser point-only controls remain available.

## Public campground reference export

The public Data licenses section links to `/api/osm-campground-boundaries.php`. Its JSON index lists committed regions, snapshot dates, counts and per-region NDJSON downloads. Downloads preserve source geometry and the ODbL notice, are reimportable, and do not require an account. An unimported region returns 404; a committed empty region exports a valid header and zero-count trailer. No Scout records or private membership data are queried. The export covers the state reference catalog only. Live Overpass-derived published boundaries, subsequent geometry edits, mixed-source canonical data, and attribution on map surfaces need separate review before claiming ODbL compliance.
