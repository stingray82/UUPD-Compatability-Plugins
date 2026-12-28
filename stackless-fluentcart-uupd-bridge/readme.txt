=== Stackless FluentCart UUPD Bridge ===
Contributors: tdlab
Tags: fluentcart, software licensing, uupd, updater
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 1.1.3
License: GPLv2 or later

Connects Stackless FluentCart Software Licensing to the UUPD license and update protocol, and accepts authenticated release uploads from the shared deploy.sh script.

== Installation ==
Install this plugin on the FluentCart store and enable Stackless Software Licensing. Configure the FluentCart product's licensing software slug to match FLUENT_SOFTWARE_SLUG in deploy.cfg. The release API can locate an enabled draft product for authenticated uploads; publish the product before issuing customer licenses or serving public update metadata. Use WordPress Application Password credentials with product editing permissions.

Open Settings > Stackless UUPD Bridge to choose accepted key transports for update metadata requests and the default used by the code generator. Open the FluentCart product's admin menu and choose UUPD code generator to build the client plugin constants, include/registration code, and inline license-box call. The generator requires a saved software slug and uses the product's configured version as its suggested starting version. The generator lets you choose request parameter or Authorization Bearer header for updater metadata checks.

Global code generator defaults in Settings > Stackless UUPD Bridge include Vendor (fluentcart), Updater namespace (UUPD\V2), Updater class name (UUPD_Updater_V2), License UI namespace (UUPD\UI\License\V1), and License UI class name (UUPD_License_UI). To use a rescoped updater such as RUP\Updater\Updater_V2, set the namespace to RUP\Updater and the class name to Updater_V2. Match the actual declarations in the client include files; the bridge generates matching references but does not rewrite client files.

Each product's UUPD code tab has an independent override for every identity field. Leave a field blank and save to inherit the latest global value. Enter a value to override it; existing saved vendor values remain overrides, including fluentcart on older products. Clear them to opt into global vendor changes. All generated blocks use the resolved identity, and the preview updates before saving. Clearing a global identity field restores its built-in default. Changing vendor on an already distributed client can change the local license identity; retain its vendor if existing license settings need to be preserved.

UUPD routes: POST /wp-json/uupd/v1/license/activate, /deactivate and /check; GET /wp-json/uupd/v1/metadata. Release publishing uses the original POST /wp-json/uupd/v1/products/{slug}/release with the existing universal deploy.sh multipart fields. The provider-specific /wp-json/uupd/v1/fluent/products/{slug}/release remains an optional alias for clients using it. Do not activate another bridge that claims the same generic release route unless the bridges coordinate their routing. Existing legacy package links remain supported where their route is available. Enable FluentCart Local storage before publishing. ZIPs are uploaded using FluentCart's FileManager and registered as local product assets. GT Extensions External downloads is not needed for new releases. Use append mode. Uploading the same version updates its bridge-owned row. Existing manual downloads are not removed. Previous bridge-managed releases are retained by default; optional limits are described below.

New uploads and downloads are managed by FluentCart native Local storage, with its generated protected file paths and signed download links. The bridge retains the old token-package route only for older releases, without deleting those files. Confirm your web server blocks direct access to protected download directories, including on Nginx.

== Append-mode release retention ==

Open Settings > Stackless UUPD Bridge > Append-mode release retention to set the global Previous releases to retain value. The default, all, preserves existing behaviour. A product can override this on its UUPD code tab: leave the field blank to inherit the current global value, enter all to keep every release even when the global limit is numeric, or enter a non-negative whole number to set its own limit. Save the product settings before deploying.

The number counts previous versions in addition to the newly uploaded version. For example, a limit of 3 keeps the new release and the three highest previous bridge-managed versions (ordered using PHP version_compare); 0 keeps the newly uploaded release only. Republishing the same version does not consume an extra slot. Changing a setting alone does not prune releases; the limit is applied after a successful append-mode ZIP publish, including a same-version ZIP retry. Details-only release requests do not prune.

Retention removes qualifying bridge-owned FluentCart download records, their version mappings, file-version tags and release-history entries. Manually managed downloads, externally sourced release records, modified or shared mappings, and versions explicitly referenced by variation overrides are protected and may remain outside the limit. Unmapped historical releases are not removed. Stored ZIP files, legacy registry/token links and historical Last Updated timestamps are preserved; this is not permanent storage cleanup. Older releases retired from the product may no longer be available to customers, including customers eligible only for older releases. Setting all again prevents future pruning but does not recreate retired records. Back up the product and test on staging before enabling numeric limits.

The authenticated ZIP publish response includes a retention object with previous_limit, pruned_versions, protected_versions and warnings. If retirement cannot finish after publication, the release itself remains saved; inspect warnings and retry the same ZIP publish after resolving the issue.

== Last Updated ==

Each successful release stores its UTC timestamp in product post meta (_gtfc_uupd_release_updated_at), keyed by version. UUPD metadata returns the date for the version being offered in the same GMT format as WordPress.org. Republishing an existing version or accepting a details-only release refreshes that timestamp without changing the original release-history date. Earlier releases use the matching bridge-owned download's UTC updated_at, or their recorded release date when no matching timestamp exists. If no historical release information is available, Stackless's original product modification date is retained for its info response. Product edits do not change a stored release timestamp.

== Changelog ==
= 1.1.3 =
Add global and per-product append-mode previous-release retention with unlimited defaults, explicit unlimited overrides, validation and guarded retirement of older bridge-owned downloads. Preserve manual assets and physical ZIP files.
= 1.1.2 =
Add global vendor, updater and license UI namespace/class defaults with independent per-product overrides, live generated references, validation, and namespace-safe metadata persistence.
= 1.1.1 =
Persist and serve verified per-version Last Updated timestamps for release uploads and metadata-only releases. Use matching FluentCart download timestamps or release history for older releases, without modifying Stackless or FluentCart.
= 1.0.6 =
Add a custom parent admin menu option with a saved slug field; fix predefined parent menu selection.
= 1.0.5 =
Restore the original universal deployment route while retaining native FluentCart storage and the optional provider-specific alias.
= 1.0.4 =
Use FluentCart native Local upload storage and native downloadable asset records for all new ZIP releases. Preserve display filenames and earlier download links; no External URL provider needed for new uploads.
= 1.0.3 =
Register deployed ZIPs as native FluentCart download assets with clean versioned filenames; select the native update package, persist explicit versioned release records, and add provider-specific release and package routes.
= 1.0.2 =
Show code generator validation errors for failed AJAX requests, including missing existing-page return paths. Prevent copying stale previews after settings changes.

= 1.0.0 =
Initial FluentCart UUPD compatibility and deploy.sh release adapter.
