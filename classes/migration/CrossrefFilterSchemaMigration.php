<?php

/**
 * @file plugins/generic/crossref/classes/migration/CrossrefFilterSchemaMigration.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefFilterSchemaMigration
 *
 * @brief Point the installed Crossref export filter group at the schema version the plugin writes.
 *
 * Filter groups are installed from filter/filterConfig.xml only once, so an installation
 * that has the plugin from before the move to schema 5.3.1 still validates the XML against
 * the 4.3.7 schema. Every export would then fail validation and no deposit would be made.
 * Runs on every install and upgrade (Installer::postInstall); does nothing if up to date.
 */

namespace APP\plugins\generic\crossref\classes\migration;

use APP\plugins\generic\crossref\CrossrefExportDeployment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class CrossrefFilterSchemaMigration extends Migration
{
    public const FILTER_GROUP_SYMBOLIC = 'book=>crossref-xml';

    public function up(): void
    {
        DB::table('filter_groups')
            ->where('symbolic', self::FILTER_GROUP_SYMBOLIC)
            ->update(['output_type' => 'xml::schema(' . CrossrefExportDeployment::CROSSREF_XSI_SCHEMALOCATION . ')']);
    }

    public function down(): void
    {
        // Nothing to undo: the previous schema version is not known here
    }
}
