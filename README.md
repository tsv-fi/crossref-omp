### OMPCrossref Plugin

OMP 3.4

#### Introduction
This plugin registers DOIS for monographs and chapters for DOI provider [Crossref.org](https://crossref.org).

Current Schema version is [5.3.1](https://www.crossref.org/documentation/schema-library/metadata-deposit-schema-5-3-1/)


####  Installation
```bash
OMP=/path/to/OMP_INSTALLATION
cd $OMP/plugins/generic
git clone https://github.com/ajnyga/crossref-omp.git crossref

cd $OMP
php lib/pkp/tools/installPluginVersion.php plugins/generic/crossref/version.xml
```

####  Automatic deposit
The plugin can deposit DOIs automatically, as OJS does. Switch on "Automatic deposit" in the press's DOI settings (Distribution > DOIs, with Crossref as the registration agency).

Once a day at 18:00 a scheduled task finds the published books whose book or chapter DOIs are not registered, have an error, or have changed since the deposit, and queues one deposit per book. A book is always deposited with all its chapters. Failed deposits keep the error message on the DOI and are tried again the next day.

The task runs with the Acron plugin, or from the server, for example in cron or supervisor:
```bash
php tools/runScheduledTasks.php plugins/generic/crossref/scheduledTasks.xml
```
The deposits run as queued jobs, so a queue worker must be running (or jobs run at the end of requests, see `[queues]` in `config.inc.php`). A running worker reads the press's Crossref settings from the database for each deposit, so changes to them need no restart. After updating the plugin, restart the worker: it keeps the code it started with.

####  Schema validation
The XML is validated before every export and deposit against the plugin's own copy of the Crossref schema in `schema/`, not against the schema on crossref.org, so the validation does not depend on crossref.org or w3.org being reachable. See `schema/README.md` for updating it to a new schema version.

####  Credits
Based on OMP Datacite Plugin and OJS Crossref Plugin by
[Erik Hanson](https://github.com/ewhanson)
[Dulip Withanage](https://github.com/withanage)  
[Christian Marsilius](https://github.com/nongenti)

[![Plugin created by The Federation of Finnish Learned Societies](https://img.shields.io/badge/Plugin%20created%20by-The%20Federation%20of%20Finnish%20Learned%20Societies-5A2A82?style=for-the-badge&labelColor=4B196E&logoColor=white)](https://tsv.fi/en/)