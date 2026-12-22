=== Stackless FluentCart UUPD Bridge ===
Contributors: tdlab
Tags: fluentcart, software licensing, uupd, updater
Requires at least: 6.5
Requires PHP: 8.1
Stable tag: 1.1.2
License: GPLv2 or later

Connects Stackless FluentCart Software Licensing to the UUPD license and update protocol, and accepts authenticated release uploads from the shared deploy.sh script.

== Installation ==
Install this plugin on the FluentCart store and enable Stackless Software Licensing. Configure the FluentCart product's licensing software slug to match FLUENT_SOFTWARE_SLUG in deploy.cfg. The release API can locate an enabled draft product for authenticated uploads; publish the product before issuing customer licenses or serving public update metadata. Use WordPress Application Password credentials with product editing permissions.

Open Settings > Stackless UUPD Bridge to choose accepted key transports for update metadata requests and the default used by the code generator. Open the FluentCart product's admin menu and choose UUPD code generator to build the client plugin constants, include/registration code, and inline license-box call. The generator requires a saved software slug and uses the product's configured version as its suggested starting version. The generator lets you choose request parameter or Authorization Bearer header for updater metadata checks.

Global code generator defaults in Settings > Stackless UUPD Bridge include Vendor (fluentcart), Updater namespace (UUPD\V2), Updater class name (UUPD_Updater_V2), License UI namespace (UUPD\UI\License\V1), and License UI class name (UUPD_License_UI). To use a rescoped updater such as RUP\Updater\Updater_V2, set the namespace to RUP\Updater and the class name to Updater_V2. Match the actual declarations in the client include files; the bridge generates matching references but does not rewrite client files.

Each product's UUPD code tab has an independent override for every identity field. Leave a field blank and save to inherit the latest global value. Enter a value to override it; existing saved vendor values remain overrides, including fluentcart on older products. Clear them to opt into global vendor changes. All generated blocks use the resolved identity, and the preview updates before saving. Clearing a global identity field restores its built-in default. Changing vendor on an already distributed client can change the local license identity; retain its vendor if existing license settings need to be preserved.

UUPD routes: POST /wp-json/uupd/v1/license/activate, /deactivate and /check; GET /wp-json/uupd/v1/metadata. Release publishing uses the original POST /wp-json/uupd/v1/products/{slug}/release with the existing universal deploy.sh multipart fields. The provider-specific /wp-json/uupd/v1/fluent/products/{slug}/release remains an optional alias for clients using it. Do not activate another bridge that claims the same generic release route unless the bridges coordinate their routing. Existing legacy package links remain supported where their route is available. Enable FluentCart Local storage before publishing. ZIPs are uploaded using FluentCart's FileManager and registered as local product assets. GT Extensions External downloads is not needed for new releases. Use append mode. Uploading the same version updates its bridge-owned row. Existing manual downloads are not removed.

New uploads and downloads are managed by FluentCart native Local storage, with its generated protected file paths and signed download links. The bridge retains the old token-package route only for older releases, without deleting those files. Confirm your web server blocks direct access to protected download directories, including on Nginx.

== Last Updated ==

Each successful release stores its UTC timestamp in product post meta (_gtfc_uupd_release_updated_at), keyed by version. UUPD metadata returns the date for the version being offered in the same GMT format as WordPress.org. Republishing an existing version or accepting a details-only release refreshes that timestamp without changing the original release-history date. Earlier releases use the matching bridge-owned download's UTC updated_at, or their recorded release date when no matching timestamp exists. If no historical release information is available, Stackless's original product modification date is retained for its info response. Product edits do not change a stored release timestamp.

== Changelog ==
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
