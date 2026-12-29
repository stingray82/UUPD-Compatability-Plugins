=== Stackless EDD UUPD Bridge ===
Contributors: tdlab
Tags: easy digital downloads, stackless edd, uupd, software licensing, updater
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later

Connects Stackless EDD Software Licensing to UUPD updater clients and deploy.sh release publishing. Adds per-download bootloader generation, update artwork controls, metadata sections and order licence key copying.

== Description ==
Provides UUPD REST compatibility for Stackless EDD licence activation and update metadata; a deploy.sh-compatible authenticated release endpoint; native EDD product configuration and bootloader/inline code generation; WordPress Media Library and HTTPS URL artwork pickers; and copyable licence keys on order details.

Install on the EDD store with Stackless EDD Software Licensing enabled. See README.md for full setup details and storage security requirements.

== Changelog ==
= 1.0.3 =
Release uploads now replace the saved changelog with the submitted content without adding a version heading.

= 1.0.2 =
Release uploads now replace the saved changelog with the submitted content and a version heading.

= 1.0.0 =
Initial public release


Append-mode API release retention
---------------------------------
Settings > Stackless EDD releases sets the global Previous releases to retain limit. The default is all. The product UUPD tab overrides it: blank inherits the current global value, all explicitly keeps every release, and a non-negative integer keeps that many highest previous versions alongside the published version (0 keeps only the new release). Save settings before deploying.

Limits apply only after successful append-mode API ZIP publishes, including same-version retries; details-only requests and external URLs do not prune. API publishing defaults to append. Only ZIP releases tracked by this bridge from this update onward are eligible; existing untracked/manual downloads and physical ZIP files are preserved. Edited, shared, externally sourced or variation-referenced releases are protected. The authenticated response includes retention.previous_limit, pruned_versions, protected_versions and warnings. Protected releases may exceed the limit. Settings changes alone do not prune.
