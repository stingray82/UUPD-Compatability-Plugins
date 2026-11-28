=== Stackless FluentCart UUPD Bridge ===
Contributors: tdlab
Tags: fluentcart, software licensing, uupd, updater
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 1.0.0-dev-5
License: GPLv2 or later

Connects Stackless FluentCart Software Licensing to the UUPD license and update protocol, and accepts authenticated release uploads from the shared deploy.sh script.

== Installation ==
Install this plugin on the FluentCart store and enable Stackless Software Licensing. Configure the FluentCart product's licensing software slug to match FLUENT_SOFTWARE_SLUG in deploy.cfg. The release API can locate an enabled draft product for authenticated uploads; publish the product before issuing customer licenses or serving public update metadata. Use WordPress Application Password credentials with product editing permissions.

Open Settings > Stackless UUPD Bridge to choose accepted key transports for update metadata requests and the default used by the code generator. Open the FluentCart product's admin menu and choose UUPD code generator to build the client plugin constants, include/registration code, and inline license-box call. The generator requires a saved software slug and uses the product's configured version as its suggested starting version. The generator lets you choose request parameter or Authorization Bearer header for updater metadata checks.

UUPD routes: POST /wp-json/uupd/v1/license/activate, /deactivate and /check; GET /wp-json/uupd/v1/metadata. Release publishing uses POST /wp-json/uupd/v1/products/{slug}/release with the deploy.sh multipart fields.

Uploaded archives are stored in the WordPress uploads directory with web-server deny rules and served through an opaque token URL after the native FluentCart license download check. Confirm your web server honors .htaccess deny rules when using Apache.

== Changelog ==
= 1.0.0 =
Initial FluentCart UUPD compatibility and deploy.sh release adapter.
