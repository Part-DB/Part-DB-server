# Security Policy

## Supported Versions

Only the most recent release of Part-DB is supported.

(Unreleased) development versions are not supported and might contain security vulnerabilities, which might not be 
fixed before the next release. However, if you find a security vulnerability in a development version, please report it

## Reporting a Vulnerability

If you find a security vulnerability, report a vulnerability in the [security section of GitHub](https://github.com/Part-DB/Part-DB-server/security/advisories) or contact the maintainer directly (Email: security@part-db.de)

## Known non-issues

The following behaviors have been reported multiple times, but are intended and are **not** considered security
vulnerabilities. Reports about them will be closed without further action:

* **Bulk info provider import job overview (`/tools/bulk_info_provider_import/manage`) lists the jobs of all users**
  (`BulkInfoProviderImportController::manageBulkJobs()` uses `findBy([])`, see GHSA-76j6-3wg9-p4g2).
  This page is intentionally a shared overview for all users with the `@info_providers.create_parts` permission
  (it shows a "created by" column for this reason). Jobs only contain part names and info provider search results,
  which are not sensitive for users who are allowed to create parts. All actions on a single job (viewing/working on
  it, applying, stopping, deleting) are restricted to the user who created it. The automatic cleanup on this page only
  removes stale jobs without any search results, so no user data is lost.
