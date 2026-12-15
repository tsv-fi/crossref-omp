# Crossref schema 5.4.0

A local copy of the Crossref deposit schema 5.4.0 and every file it includes or imports. The plugin validates its XML against `crossref5.4.0.xsd` before an export or deposit (`CrossrefExportDeployment::getSchemaFile()`), so nothing is fetched from crossref.org or w3.org. A slow or throttled fetch (w3.org throttles repeated schema fetches) would fail the validation of a valid deposit.

Source: https://www.crossref.org/schemas/ (and the W3C MathML 3 schema). The files are unchanged, except that imports from w3.org point to the local copies:

- `crossref5.4.0.xsd` and `common5.4.0.xsd`: MathML 3 (`http://www.w3.org/Math/XMLSchema/mathml3/mathml3.xsd`) points to `w3/mathml3/mathml3.xsd`.
- `crossref5.4.0.xsd`: the `xml.xsd` import (`http://www.w3.org/2009/01/xml.xsd`) points to `standard-modules/xml.xsd`.

When the plugin moves to a new schema version, replace this folder with the new version's files (the same changes, and no `http` left in any `schemaLocation`), and change `CROSSREF_XSI_SCHEMAVERSION` and the related constants in `CrossrefExportDeployment.php`.
