# Crossref schema 5.3.1

A local copy of the Crossref deposit schema 5.3.1 and every file it includes or imports. The plugin validates its XML against `crossref5.3.1.xsd` before an export or deposit (`CrossrefExportDeployment::getSchemaFile()`), so nothing is fetched from crossref.org or w3.org. A slow or throttled fetch (w3.org throttles repeated schema fetches) would fail the validation of a valid deposit.

Source: https://www.crossref.org/schemas/ (and the W3C MathML 3 schema). The files are unchanged, except that imports from w3.org point to the local copies:

- `crossref5.3.1.xsd` and `common5.3.1.xsd`: MathML 3 (`http://www.w3.org/Math/XMLSchema/mathml3/mathml3.xsd`) points to `w3/mathml3/mathml3.xsd`.

When the plugin moves to a new schema version, replace this folder with the new version's files (the same changes, and no `http` left in any `schemaLocation`), and change `CROSSREF_XSI_SCHEMAVERSION` and the related constants in `CrossrefExportDeployment.php`.
